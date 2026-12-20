# Building HybridCore Extensions

<p>
  <img src="https://img.shields.io/badge/Extension%20SDK-v2-0ea5e9" alt="Extension SDK v2" />
  <img src="https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white" alt="Laravel 13" />
  <img src="https://img.shields.io/badge/Vue-3%20%2B%20Inertia-4FC08D?logo=vuedotjs&logoColor=white" alt="Vue 3 + Inertia" />
</p>

> A complete guide to creating production-ready extensions.
> Bundled reference implementation: [`extensions/hybridcore/demo/`](hybridcore/demo/README.md) · Scaffold new extensions with `php artisan hybridcore:make-extension vendor/name`.

**Trust model.** An extension is first-party-style PHP that runs with the
same privileges as the rest of the application the moment an admin enables
it — a `ServiceProvider`, migrations, and routes all execute as trusted core
code, not inside a sandbox. There is no code review, static analysis, or
capability restriction applied at install or enable time; importing a ZIP
only checks its manifest, version, and archive safety (no zip-slip), never
what the PHP inside actually does. Only install extensions from an author
you trust, the same way you'd vet any other dependency added to the
codebase.

---

## Table of Contents

1. [Directory Structure](#directory-structure)
2. [extension.json Manifest](#extensionjson-manifest)
3. [ServiceProvider — the entry point](#serviceprovider--the-entry-point)
4. [Permissions](#permissions)
5. [API Token Abilities](#api-token-abilities)
6. [Webhooks](#webhooks)
7. [Admin Navigation](#admin-navigation)
8. [Admin Dashboard Widgets](#admin-dashboard-widgets)
9. [Page Builder Blocks](#page-builder-blocks)
   - [Images your extension uses](#images-your-extension-uses)
10. [Extension Settings Page](#extension-settings-page)
11. [Page Slots — injecting into core pages](#page-slots--injecting-into-core-pages)
12. [Frontend & UX Registries](#frontend--ux-registries)
13. [Routes](#routes)
14. [Database Migrations](#database-migrations)
15. [Translations](#translations)
16. [Vue Pages (Inertia)](#vue-pages-inertia)
17. [Slot Vue Components](#slot-vue-components)
18. [Available Slot Names](#available-slot-names)
19. [Naming Conventions](#naming-conventions)
20. [Installation Checklist](#installation-checklist)

---

## Directory Structure

```
extensions/
  {vendor}/
    {name}/
      extension.json                   ← manifest (required)
      database/
        migrations/                    ← standard Laravel migrations
      resources/
        js/
          components/                  ← slot Vue components (auto-registered globally)
          pages/
            Admin/                     ← admin pages rendered with Inertia
            Web/                       ← public pages (optional)
        lang/
          en/messages.php
          bg/messages.php
      routes/
        admin.php                      ← auto-wrapped with web+auth+admin middleware + /admin prefix
        web.php                        ← auto-wrapped with web middleware
      src/
        {Name}ServiceProvider.php      ← main entry point (required)
        Http/
          Controllers/
            Admin/
            Web/
          Requests/
        Models/
        Services/
```

`{vendor}` and `{name}` are **lowercase** (e.g. `hybridcore/announcements`).
The `src/` namespace is PascalCase: `Hybridcore\Announcements\...`

---

## extension.json Manifest

```json
{
    "id":          "hybridcore/announcements",
    "name":        "Announcements",
    "version":     "1.0.0",
    "description": "Site-wide announcement banners.",
    "author":      "HybridCore",
    "type":        "official",
    "provider":    "Hybridcore\\Announcements\\AnnouncementsServiceProvider",
    "routes": {
        "web":   "routes/web.php",
        "admin": "routes/admin.php"
    },
    "migrations":     "database/migrations",
    "seeder":         "Hybridcore\\Announcements\\Database\\Seeders\\DefaultSeeder",
    "schedule":       "routes/schedule.php",
    "lang":           "resources/lang",
    "lang_namespace": "announcements",
    "update_url":     "https://api.github.com/repos/hybridcore/announcements/releases/latest",
    "requires": {
        "core": ">=0.1.0",
        "php":  ">=8.3"
    }
}
```

| Field             | Required | Notes |
|-------------------|----------|-------|
| `id`              | ✓        | Unique — `{vendor}/{name}` |
| `name`            | ✓        | Display name |
| `version`         | ✓        | SemVer |
| `provider`        | ✓        | Fully-qualified class name |
| `type`            |          | `official` \| `community` \| `custom` |
| `routes.web`      |          | Loaded with `web` middleware |
| `routes.admin`    |          | Loaded with `web + auth + admin` middleware, prefix `/admin` |
| `migrations`      |          | Directory path relative to extension root |
| `lang`            |          | Language files directory |
| `lang_namespace`  |          | Prefix used in `trans('slug::key')` |
| `seeder`          |          | Seeder FQCN, run on every enable — keep it idempotent |
| `schedule`        |          | PHP file with `Schedule::` calls, loaded in console only |
| `requires.core`   |          | Core version constraint (`>=0.1.0`, `^1.0`) — checked on import and enable |
| `requires.php`    |          | PHP version constraint |
| `requires.extensions` |      | Map of extension slug → version constraint; each must be installed **and enabled** |
| `routes.api`      |          | Stateless JSON routes, loaded with `api` middleware under `/api` — pick auth per route (`auth:sanctum`, custom token, or public) |
| `config`          |          | Config file merged as `config('ext.{namespace}.*')` |
| `views`           |          | Blade views dir (default `resources/views`) → `view('{namespace}::mail.receipt')` — mainly for mail templates |
| `commands`        |          | Array of Artisan command FQCNs, registered in console |
| `assets`          |          | Static files dir, published to `public/extensions/{vendor-name}/` on enable, removed on uninstall |
| `update_url`      |          | HTTPS release feed — see *Publishing updates* below |
| `requires_license`|          | `true` for a paid extension, so the panel asks for a key instead of silently finding no update |

---

## Publishing updates

An extension is checked for new releases only if it declares an `update_url`.
Nightly (`hybridcore:extensions:check-updates`) and on demand from the admin
panel; an available release becomes an Update button that runs the ordinary
import pipeline — same manifest validation, zip-slip check and downgrade guard
as an archive uploaded by hand.

**GitHub Releases** is the expected home, and needs no feed of your own:

```json
"update_url": "https://api.github.com/repos/{vendor}/{repo}/releases/latest"
```

Attach the packaged extension as a **`.zip` release asset** — GitHub's automatic
source zipball is a snapshot of the repository, not a built extension, and is
ignored. The tag is read as the version (`v1.2.0` and `1.2.0` are equivalent),
the release body becomes the changelog shown in the panel.

The official extensions carry a `.github/workflows/release.yml` that does this
on every push to `main`: it reads the commit subjects since the last tag
(Conventional Commits — `feat:` minor, `feat!:`/`BREAKING CHANGE` major,
anything else patch), writes the new version into `extension.json`, tags it, and
publishes a `git archive` of the tracked files as the release asset. Nobody
edits the version by hand, so the tag and the manifest cannot disagree. Copy it
into a new extension's repository to get the same behaviour; `.gitattributes`
decides what stays out of the archive.

Or serve your own JSON, for anyone running their own licensing server:

```json
{ "version": "1.2.0",
  "download_url": "https://…/my-ext-1.2.0.zip",
  "notes": "optional changelog",
  "url": "optional human-readable release page" }
```

### Paid extensions

Set `"requires_license": true` and publish from a **private** repository. The
buyer pastes the key they received into the extension's page in the admin panel,
where it is stored encrypted and never sent back to the browser. It then travels
as `Authorization: Bearer <key>` on both the release lookup and the download —
which is what a private GitHub repo expects of a personal access token, and what
your own endpoint can validate as a purchase before answering.

Free extensions send no credential, so nothing changes for them.

A site owner with several private extensions of the core's own organisation can
save one GitHub token under **Admin → Extensions → Access to private
extensions** instead of a key per extension. It is only sent to that
organisation's repositories. Never give that token to customers: it opens the
source of every repository it covers.

> Every URL must be HTTPS. The download becomes executable code on the site, and
> a license key must never travel in the clear.

---

## Lifecycle

| Action        | What happens |
|---------------|--------------|
| **Import**    | ZIP is validated (manifest, zip-slip, `requires`) and extracted to `extensions/`. If the same extension is already installed, the import becomes an **update**: files are replaced, new migrations run (downgrades are rejected). |
| **Enable**    | `requires` re-checked → migrations run → `seeder` runs → assets rebuild → `Hooks::EXTENSION_ENABLED`. |
| **Disable**   | Routes/provider stop loading on next request. Data stays. `Hooks::EXTENSION_DISABLED`. |
| **Uninstall** | `Hooks::EXTENSION_UNINSTALLED` → migrations rolled back (tables dropped, unless "keep data" chosen) → settings + files deleted → record removed. |

## Seeders

Declare a seeder class in the manifest (`"seeder"`), place it in `src/Database/Seeders/`.
It runs on **every** enable, so guard inserts with `firstOrCreate()` / `updateOrCreate()`.

## Scheduled Tasks

Declare `"schedule": "routes/schedule.php"` and use the facade inside the file:

```php
<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('announcements:expire')->hourly()->name('announcements-expire');
```

The file is loaded only for enabled extensions, and only in console context.

## Filters — transforming core data

Hooks notify; **filters transform**. Core sends a value through a named filter
chain and uses whatever comes back:

```php
use App\Support\Filters;

$registry->filters()->add(Filters::SERVER_SHOW_PROPS, function (array $props, $server) {
    $props['vote_count'] = Votes::forServer($server->id);
    return $props;
});
```

Core filter points: `Filters::INERTIA_SHARED` (shared props on every page,
gets the Request), `Filters::SERVER_SHOW_PROPS` (public server page, gets the
Server), `Filters::PROFILE_SHOW_PROPS` (public profile, gets the User).
Extensions may define their own filter names (prefix with your slug) to open
integration points for other extensions.

## Core hooks

See `App\Support\Hooks` for the authoritative list. Currently fired:
`user.registered`, `user.login`, `user.banned`, `user.followed`,
`comment.created`, `review.created`, `article.published`, `message.sent`,
`server.queried`, `server.offline`, `server.online`,
`extension.enabled/disabled/updated/uninstalled`.

## Frontend translations

The `messages.php` group of every **enabled** extension is shared to the
frontend automatically under the `ext.{namespace}` key:

```ts
const { t } = useLocale();
t('ext.store.product_added');   // resources/lang/{locale}/messages.php → 'product_added'
```

## Game-Server Bridge

Extensions deliver in-game actions (vote rewards, store purchases, bans)
through the command bridge. Queue a console command for a server:

```php
use App\Services\Bridge\BridgeService;

app(BridgeService::class)->queue(
    $server,                       // App\Models\Server
    "hc_give_vip {$steamId} 30d",  // console command, max 500 chars, no newlines
    'hybridcore/store',            // your extension id (for auditing)
    ttlMinutes: 60,                // undelivered commands expire
);
```

Delivery contract (implemented by the in-game plugin):
- The admin generates a per-server bearer token (Admin → Servers → plug icon).
- The plugin polls `POST /api/bridge/poll` with `Authorization: Bearer hcb_…`
  and receives `{commands: [{id, command}]}` (max 25 per poll).
- After executing, it confirms with `POST /api/bridge/ack {ids: [...]}`.
- Unacked deliveries are retried up to 5 times; expired commands are never
  delivered. Tokens are stored hashed and can be rotated/revoked at any time.

## Testing

Put PHPUnit tests in `tests/` and run them with:

```bash
php artisan hybridcore:extensions:test vendor/name
```

---

## ServiceProvider — the entry point

The core loads your provider via the `provider` field in `extension.json`.
It receives `ExtensionRegistry $registry` in `boot()`.

```php
<?php

namespace Hybridcore\Announcements;

use App\Services\Extensions\Registries\ExtensionRegistry;
use App\Support\Slots;
use Hybridcore\Announcements\Services\AnnouncementService;
use Illuminate\Support\ServiceProvider;

class AnnouncementsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Register your own services/singletons here.
        $this->app->singleton(AnnouncementService::class);
    }

    public function boot(ExtensionRegistry $registry): void
    {
        // Register permissions, navigation, widgets, settings, slots here.
        // See sections below for each.
    }
}
```

> `register()` runs before the framework boots. `boot()` runs after.
> Only use `register()` for binding things into the container.

---

## Permissions

```php
$registry->permissions()->register(
    slug:        'announcements.view',     // unique slug
    label:       'View Announcements',     // shown in admin role editor
    group:       'announcements',          // groups related permissions together
);
```

Once registered, use permissions in:
- **Middleware**: `Route::middleware('perm:announcements.view')`
- **PHP gate**: `$user->can('announcements.view')`
- **Vue**: `page.props.auth.user.permissions` (array of granted slugs)

---

## API Token Abilities

Admins issue API tokens from **Admin → API Tokens** to a lightweight
`ServiceAccount` identity (not tied to a real admin user), scoped to a
checklist of **abilities**. Core only ships `notifications:read` /
`notifications:write` — everything else is opt-in per extension, so adding
one never means changing core.

```php
$registry->abilities()->register(
    key:   'store:read',        // unique — {ext}:{action} by convention
    label: 'Read Store Data',   // shown as a checkbox when issuing a token
    group: 'store',             // groups related abilities together
);
```

Once registered, the key shows up automatically in the admin token-issuing UI
and is accepted by the `abilities` validation. Gate your own `routes/api.php`
endpoints with it:

```php
Route::middleware(['auth:sanctum', 'abilities:store:read', 'throttle:api-token'])
    ->get('/store/products', [ProductController::class, 'index']);
```

A token missing the ability gets a `403`; a request with no token at all gets
a `401` (same as any `auth:sanctum` route). Require several abilities at once
with `abilities:store:read,store:write` — every one listed must be present on
the token (Sanctum's own `CheckAbilities` middleware, already aliased to
`abilities` for you).

`throttle:api-token` is a shared rate limiter (60 requests/minute per token
by default, `API_TOKEN_RATE_LIMIT` in `.env`) — add it alongside `abilities:`
on every token-gated route so one misbehaving integration can't starve
another that happens to share an IP.

`routes.api` must be declared in `extension.json` (see the manifest table
above) for `routes/api.php` to load at all.

---

## Webhooks

Admins configure outbound webhook endpoints from **Admin → Webhooks** — a
URL, a signing secret (shown once, like an API token), and which events to
receive. Core's own lifecycle events (see `App\Support\Hooks`) are always
selectable. Your extension can add its own:

```php
$registry->webhookEvents()->register(
    key:   'store:order.paid',        // unique — {ext}:{event} by convention
    label: 'Store: Order Paid',       // shown as a checkbox in Admin > Webhooks
    group: 'store',
);
```

Firing it is the same `HookRegistry` you'd use for any other hook — no
separate dispatch call needed. Every endpoint subscribed to the key gets a
signed delivery automatically:

```php
$hooks->fire('store:order.paid', $order);
```

The payload core sends for an extension-declared event is generic (a mapper
per event only exists for the fixed core `Hooks::` set): each argument
becomes either its `->id` (for a model) or its raw scalar value, keyed
`arg0`, `arg1`, etc. If a receiver needs the full order, look it up by id —
same reasoning as core's own webhook payloads: a webhook receiver is an
external system, not a trusted extension.

Delivery is HMAC-SHA256 signed over the exact JSON body sent
(`X-HybridCore-Signature` header, `X-HybridCore-Event` for the event name) —
verify it the same way you'd verify a GitHub or Stripe webhook. Every attempt
(success or failure, including connection errors) is logged to the delivery
history shown under each endpoint in Admin → Webhooks.

---

## Admin Navigation

```php
$registry->navigation()->register(
    label:      'Announcements',
    route:      'admin.announcements.index',  // must exist in routes/admin.php
    icon:       'Megaphone',                  // any Lucide icon name
    section:    'Content',                    // sidebar section header
    permission: 'announcements.view',         // null = visible to all admins
    sort:       50,                           // lower = higher in the list
);
```

**Section names** in the default admin sidebar: `Dashboard`, `Content`, `Servers`, `Users`, `Extensions`, `Settings`.
You can create a new section by using a new string — it will appear automatically.

---

## Admin Dashboard Widgets

```php
$registry->widgets()->register(
    id:         'announcements.active_count',
    title:      'Active Announcements',
    component:  'stat',              // 'stat' is the built-in card type
    data:       fn () => [
        'value'  => Announcement::visible()->count(),
        'icon'   => 'Megaphone',
        'label'  => 'active now',
        'accent' => 'blue',          // blue | green | amber | red | purple
    ],
    permission: 'announcements.view',
    sort:       10,
);
```

The `data` closure is **lazy** — it runs only when the admin dashboard is rendered.
Heavy queries here are fine; they do not affect other pages.

---

## Page Builder Blocks

Admins build pages from blocks (**Admin → Pages**, editor set to *Blocks*). An extension
adds its own block type with a field list, an optional resolver for live data and a Vue
component that renders it:

```php
use Hybridcore\Shop\Models\Product;

$registry->pageBlocks()->register(
    type:        'hybridcore-shop.products',      // vendor-prefixed, never changes once used
    label:       'Shop products',
    component:   'HybridcoreShopProductsBlock',   // resources/js/components/HybridcoreShopProductsBlock.vue
    fields:      [
        ['key' => 'title', 'type' => 'text',   'label' => 'Title', 'max' => 120],
        ['key' => 'limit', 'type' => 'number', 'label' => 'How many', 'min' => 1, 'max' => 12, 'default' => 4],
        ['key' => 'only_featured', 'type' => 'toggle', 'label' => 'Featured only'],
    ],
    resolve:     fn (array $data) => [
        'products' => Product::visible()->limit($data['limit'])->get(['id', 'name', 'price'])->toArray(),
    ],
    icon:        'Package',
    category:    'community',                     // layout | content | media | community
    description: 'Products from your shop with a buy button.',
);
```

**Field types** — the editor builds the form from them, and every save is reduced to exactly
these keys, so a block never stores anything it did not declare:

| Type | Stored as | Options |
|---|---|---|
| `text`, `textarea` | string | `max` (255 / 2000) |
| `markdown` | string — render it in the resolver with `App\Support\SafeMarkdown::toHtml()` | `max` |
| `url`, `image` | `http(s)://…` or `/relative` — anything else (`javascript:`, `//host`) is emptied | — |
| `number` | integer, clamped | `min`, `max` |
| `select` | one of the option keys | `options` (`value => label`) |
| `toggle` | boolean | — |
| `game` | game id or `null` (all games) | — |
| `list` | array of rows | `fields`, `max_items` (24) |

Every field may carry a `default`.

**The component** receives `data` (the saved fields) and `props` (what `resolve` returned):

```vue
<script setup lang="ts">
defineProps<{ data: { title: string; limit: number }; props: { products: { id: number; name: string }[] } }>();
</script>
```

Things to know:

- `resolve` runs on every public view of the page. Keep it to one or two indexed queries and
  return plain arrays.
- If `resolve` throws, the error is reported and **only that block** is left out — the page still renders.
- When your extension is disabled its blocks disappear from pages and the editor marks them as
  unavailable; they come back untouched when it is enabled again.
- Never render user-entered fields with `v-html`. Markdown goes through `SafeMarkdown` in `resolve`.

### Images your extension uses

The media library shows where each image is used and asks twice before deleting one that
is. Tell it about every column of yours that can hold an image (a storage path, a full URL,
or Markdown/HTML/JSON that contains one):

```php
// Guarded so the extension still boots on cores older than the media library.
if (method_exists($registry, 'mediaUsages')) {
    $registry->mediaUsages()->register(
        label:   'Shop package',
        model:   ShopPackage::class,
        columns: ['image_path'],
        title:   fn (ShopPackage $p) => $p->name,
        url:     fn (ShopPackage $p) => route('admin.shop.packages.edit', $p),   // optional
    );
}
```

If your table does not exist yet (extension not migrated), the lookup skips it instead of failing.

---

## Extension Settings Page

**Convention** — the settings URL is always:
```
/admin/settings/extensions/{slug}
```
and the named route is:
```
admin.settings.extensions.{slug}
```

**Step 1** — register in the ServiceProvider:
```php
$registry->settings()->register(
    slug:       'announcements',
    label:      'Announcements',       // shown in the settings sidebar
    permission: 'announcements.manage',
);
```

**Step 2** — define the route in `routes/admin.php` using the exact name:
```php
Route::get('/settings/extensions/announcements', [SettingsController::class, 'show'])
    ->name('admin.settings.extensions.announcements');

Route::patch('/settings/extensions/announcements', [SettingsController::class, 'update'])
    ->name('admin.settings.extensions.announcements.update');
```

**Step 3** — use `SettingsService` to persist key-value settings:
```php
// Read (second arg is the default):
$max = (int) $this->settings->get('announcements.max_shown', 3);

// Write:
$this->settings->set('announcements.max_shown', 5);
```

Use the extension slug as prefix (`announcements.*`) to avoid conflicts.

---

## Page Slots — injecting into core pages

Slots let you inject a Vue component into a pre-defined position in any core page
**without touching core code**.

```php
use App\Support\Slots;

$registry->slots()->register(
    slot:      Slots::HOME_RIGHT_TOP,          // where to inject
    component: 'HybridcoreAnnouncementsWidget', // Vue component name (global)
    data:      fn () => [                       // props passed to the component
        'announcements' => $this->getActive(),
    ],
    permission: null,                           // null = visible to everyone
    priority:   10,                             // lower renders first
);
```

**Returning `null` from `data` skips the slot** — useful for conditional display:
```php
data: fn () => $showWidget ? ['items' => $items] : null,
```

The component file must be in:
```
extensions/{vendor}/{name}/resources/js/components/{ComponentName}.vue
```

Vite discovers it automatically via `import.meta.glob` in `app.ts` and registers it globally
by filename. No manual import needed.

---

## Frontend & UX Registries

Beyond admin navigation and slots, the SDK exposes registries that let you plug
into the **public site** and **user-facing** surfaces. All follow the same
pattern: call `register(...)` from your provider's `boot()`, and core shares the
result to the frontend with **per-user permission filtering** — a `permission`
argument (where present) hides the item from users who lack it; `null` = everyone.
Items whose named `route` does not exist are silently skipped, so a half-installed
extension never crashes a page.

### Public navigation (site header)

```php
$registry->publicNavigation()->register(
    label: 'vote::messages.nav',   // translation key
    route: 'vote.index',
    icon:  'ThumbsUp',             // Lucide icon
    sort:  60,
    permission: null,
);
```

### User dropdown menu

```php
$registry->userMenu()->register(
    label: 'vote::messages.nav', route: 'vote.index', icon: 'Gift', sort: 60,
);
```

### Footer links

```php
$registry->footerLinks()->register(
    label: 'vote::messages.nav', route: 'vote.index', sort: 60,
);
```

### Account-panel tab

A tab in the authenticated user's account area (`/account`). It navigates to a
route you own (guard it with `auth`), rendered inside your own page using
`AccountPage`.

```php
$registry->accountTabs()->register(
    key:   'votes',
    label: 'vote::messages.account_tab',
    route: 'account.vote.index',   // your own auth-guarded web route
    icon:  'ThumbsUp',
    sort:  60,
);
```

### Public profile panel

A panel on the public profile (`/u/{username}`), rendered by a global slot
component fed props from your `data` closure (given the profile `User`).

```php
$registry->profileTabs()->register(
    key:       'votes',
    label:     'vote::messages.top_voters',
    component: 'HybridcoreVoteProfilePanel',  // global slot component
    data:      fn ($user) => ['points' => app(VoteService::class)->userPoints($user)],
    icon:      'Trophy',
    sort:      50,
);
```

### Global search provider

Contribute a grouped result set to the site-wide search (`/` shortcut). The
resolver must be fast (indexed).

```php
$registry->search()->register(
    key:      'vote_sites',
    label:    'vote::messages.nav',
    icon:     'ThumbsUp',
    resolver: fn (string $term, int $limit) => VoteSite::where('is_active', true)
        ->where('name', 'like', "%{$term}%")->limit($limit)->get()
        ->map(fn ($s) => ['title' => $s->name, 'url' => route('vote.index'), 'meta' => "{$s->reward_points} pts"])
        ->all(),
    permission: null,
);
```

### Admin search quick actions (Ctrl/Cmd+K)

```php
$registry->quickActions()->register(
    label:      'vote::messages.settings',
    route:      'admin.vote.settings',
    icon:       'ThumbsUp',
    permission: 'vote.manage',
    keywords:   ['vote', 'voting', 'rewards'],  // extra search terms
);
```

### Notification types

Style your notifications with a consistent icon + accent. The notification's own
stored `data` still supplies `message`, `action_url` and `action_label`.

```php
$registry->notificationTypes()->register(
    type:   'vote.confirmed',       // matches data.type of your Notification
    icon:   'ThumbsUp',
    accent: 'emerald',              // blue | emerald | amber | red | violet | zinc
);
```

Pair it with a standard Laravel database notification:

```php
public function toDatabase(object $notifiable): array
{
    return [
        'type'         => 'vote.confirmed',
        'message'      => trans('vote::messages.notif_confirmed', ['points' => $this->vote->points_awarded]),
        'action_url'   => route('vote.index'),
        'action_label' => trans('vote::messages.nav'),
    ];
}
```

Trigger it from a hook listener, e.g.:

```php
$registry->hooks()->listen('vote.confirmed', fn ($vote) => $vote->user?->notify(new VoteConfirmedNotification($vote)));
```

### Community activity feed

Contribute rows to the home-sidebar activity feed. Each row carries a
**pre-localized** `text`; `at` must be a `Carbon` instance (used for sorting).

```php
$registry->activityFeed()->register(
    type:     'vote.confirmed',
    resolver: fn (int $limit) => Vote::with('user')->latest()->limit($limit)->get()
        ->map(fn ($v) => [
            'username' => $v->user?->username,
            'avatar'   => $v->user?->avatar,
            'text'     => trans('vote::messages.feed_voted'),
            'url'      => route('vote.index'),
            'at'       => $v->created_at,
        ])->all(),
);
```

To show what **one user** did on the Activity tab of the admin user page, add a
per-user provider. Payments need none: core lists them from its own ledger.

```php
if (method_exists($registry->activityFeed(), 'forUser')) { // older cores lack it
    $registry->activityFeed()->forUser('vote.cast', fn (User $user, int $limit) =>
        Vote::where('user_id', $user->id)->latest()->limit($limit)->get()
            ->map(fn ($v) => ['text' => 'Voted', 'url' => null, 'at' => $v->created_at])->all());
}
```

### Onboarding step

Add a slide to the post-registration wizard. The step is a self-contained global
slot component (persist any data through your own routes, not the core payload).
The optional `when` guard skips the step when it returns false.

```php
$registry->onboardingSteps()->register(
    key:       'vote_intro',
    component: 'HybridcoreVoteOnboarding',   // global slot component
    title:     'vote::messages.onboarding_title',
    icon:      'ThumbsUp',
    sort:      80,
    when:      fn () => VoteSite::where('is_active', true)->exists(),
);
```

### Weekly digest row

Contribute rows to the weekly community email digest. Return **pre-localized**
`text` (+ optional `url`); the digest command escapes it — never return raw HTML.

```php
$registry->scheduledReports()->register(fn () => [
    ['text' => trans('vote::messages.digest_top', ['name' => $top]), 'url' => route('vote.index')],
]);
```

---

## Routes

### Admin routes (`routes/admin.php`)

Automatically loaded with:
- `web` + `auth` + `admin` middleware
- `/admin` URL prefix

```php
use Hybridcore\Announcements\Http\Controllers\Admin\AnnouncementController;
use Illuminate\Support\Facades\Route;

Route::middleware('perm:announcements.manage')->group(function (): void {
    Route::resource('announcements', AnnouncementController::class)
        ->except(['show'])
        ->names([
            'index'   => 'admin.announcements.index',
            'create'  => 'admin.announcements.create',
            'store'   => 'admin.announcements.store',
            'edit'    => 'admin.announcements.edit',
            'update'  => 'admin.announcements.update',
            'destroy' => 'admin.announcements.destroy',
        ]);
});
```

### Web routes (`routes/web.php`)

Automatically loaded with `web` middleware, no prefix.

```php
use Hybridcore\Announcements\Http\Controllers\Web\AnnouncementController;
use Illuminate\Support\Facades\Route;

Route::get('/announcements', [AnnouncementController::class, 'index'])
    ->name('announcements.index');
```

---

## Database Migrations

Place standard Laravel migration files in `database/migrations/`.
The core runs them automatically when the extension is enabled.

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('body');
            $table->enum('type', ['info', 'success', 'warning', 'danger'])->default('info');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
    }
};
```

> **Tip** — prefix table names with your extension slug to avoid conflicts:
> `announcements_tags`, not `tags`.

---

## Translations

Files go in `resources/lang/{locale}/messages.php`.
The namespace is set by `lang_namespace` in `extension.json`.

```php
// resources/lang/en/messages.php
return [
    'created' => 'Announcement created.',
    'deleted' => 'Announcement deleted.',
];
```

Use translations in PHP:
```php
trans('announcements::messages.created')
// or
__('announcements::messages.created')
```

In Vue pages (translations are not automatically shared to the frontend).
Pass them as Inertia props from the controller:
```php
return Inertia::render('Extensions/hybridcore/announcements/Admin/Index', [
    'announcements' => ...,
    'labels' => [
        'created' => trans('announcements::messages.created'),
    ],
]);
```

---

## Vue Pages (Inertia)

Extension pages live in:
```
resources/js/pages/Admin/Index.vue
resources/js/pages/Admin/Form.vue
resources/js/pages/Web/PublicPage.vue
```

Rendered from a controller using the `Extensions/{vendor}/{name}/` prefix:
```php
return Inertia::render('Extensions/hybridcore/announcements/Admin/Index', [
    'announcements' => Announcement::all(),
]);
```

**Use core layouts and components** — they are globally available:
```vue
<script setup lang="ts">
import AdminLayout from '@/layouts/AdminLayout.vue';
import PageHeader  from '@/components/UI/PageHeader.vue';
import PublicLayout from '@/layouts/PublicLayout.vue';
</script>
```

**Dark mode** — always use the `useTheme` composable, not Tailwind's `dark:` class:
```ts
import { useTheme } from '@/composables/useTheme';
const { theme } = useTheme();
const dark = computed(() => theme.value === 'dark');
```

Then bind classes conditionally:
```vue
:class="dark ? 'bg-zinc-900 text-zinc-200' : 'bg-white text-zinc-800'"
```

---

## Slot Vue Components

A slot component is a plain `.vue` file placed in `resources/js/components/`.
It receives the `data` object from the ServiceProvider as props.

```vue
<!-- HybridcoreAnnouncementsWidget.vue -->
<script setup lang="ts">
import { computed } from 'vue';
import { useTheme } from '@/composables/useTheme';

interface Announcement { id: number; title: string; body: string; type: string }
defineProps<{ announcements: Announcement[] }>();

const { theme } = useTheme();
const dark = computed(() => theme.value === 'dark');
</script>

<template>
    <div v-for="item in announcements" :key="item.id">
        {{ item.title }}
    </div>
</template>
```

**Naming** — prefix with `{PascalVendor}{PascalName}` to avoid collisions:
- `HybridcoreAnnouncementsWidget.vue` → registered as `HybridcoreAnnouncementsWidget`
- `HybridcoreStoreFeaturedProducts.vue` → `HybridcoreStoreFeaturedProducts`

The filename (without `.vue`) is used as the component name in `SlotRegistry::register()`.

---

## Available Slot Names

Use the `App\Support\Slots` constants in PHP:

| Constant                      | String value               | Location |
|-------------------------------|----------------------------|----------|
| `Slots::HOME_RIGHT_TOP`       | `home.right.top`           | Home page right column — top |
| `Slots::HOME_RIGHT_BOTTOM`    | `home.right.bottom`        | Home page right column — bottom |
| `Slots::HOME_MIDDLE_TOP`      | `home.middle.top`          | Home page middle column — top |
| `Slots::HOME_MIDDLE_BOTTOM`   | `home.middle.bottom`       | Home page middle column — bottom |
| `Slots::HOME_LEFT_BOTTOM`     | `home.left.bottom`         | Home page left sidebar — bottom |
| `Slots::SERVER_SHOW_SIDEBAR`  | `server.show.sidebar`      | Server detail page sidebar |
| `Slots::SERVER_SHOW_TABS`     | `server.show.tabs`         | Server detail extra content |
| `Slots::SERVER_LIST_SIDEBAR`  | `server.list.sidebar`      | Server list page sidebar |
| `Slots::PROFILE_SIDEBAR`      | `profile.sidebar`          | Profile page sidebar |
| `Slots::PROFILE_TABS`         | `profile.tabs`             | Profile extra tabs |
| `Slots::NEWS_SHOW_SIDEBAR`    | `news.show.sidebar`        | News article sidebar |
| `Slots::NEWS_SHOW_BOTTOM`     | `news.show.bottom`         | News article below content |
| `Slots::NEWS_LIST_SIDEBAR`    | `news.list.sidebar`        | News list page sidebar |
| `Slots::ADMIN_DASHBOARD_TOP`  | `admin.dashboard.top`      | Admin dashboard — top |
| `Slots::ADMIN_DASHBOARD_BOTTOM`| `admin.dashboard.bottom`  | Admin dashboard — bottom |

---

## Naming Conventions

| Thing | Convention | Example |
|-------|-----------|---------|
| Extension folder | lowercase | `hybridcore/announcements` |
| PHP namespace | PascalCase | `Hybridcore\Announcements` |
| ServiceProvider | `{Name}ServiceProvider` | `AnnouncementsServiceProvider` |
| Permission slugs | `{ext}.{action}` | `announcements.manage` |
| Route names (admin) | `admin.{ext}.*` | `admin.announcements.index` |
| Route names (web) | `{ext}.*` | `announcements.index` |
| Settings keys | `{ext}.*` | `announcements.max_shown` |
| Lang namespace | extension slug | `announcements::messages.created` |
| Slot components | `{PascalVendor}{PascalName}Widget` | `HybridcoreAnnouncementsWidget` |
| Admin nav section | Core sections or your own | `Content` / `My Store` |

---

## Installation Checklist

When installing a new extension:

1. Drop the folder into `extensions/{vendor}/{name}/`
2. In admin panel → Extensions → **Sync** (discovers `extension.json`)
3. Click **Enable** — core runs migrations, loads routes, and runs `npm run build`
4. Assign permissions to roles in admin → Roles
5. Done — the extension is live

To create from scratch:

```bash
# Copy the structure from the demo:
cp -r extensions/hybridcore/demo extensions/myfirm/myextension

# Edit extension.json — set id, name, provider
# Rename the namespace in src/
# Add your logic
# Sync + Enable in admin
```
