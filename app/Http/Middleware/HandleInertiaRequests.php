<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Admin\UpdateController;
use App\Models\ContactMessage;
use App\Models\ContentReport;
use App\Models\Game;
use App\Models\LegalPage;
use App\Models\Menu;
use App\Models\NewsArticle;
use App\Models\Server;
use App\Models\User;
use App\Providers\ExtensionServiceProvider;
use App\Services\AchievementService;
use App\Services\Auth\OAuthProviderRegistry;
use App\Services\Extensions\Registries\AccountTabRegistry;
use App\Services\Extensions\Registries\FilterRegistry;
use App\Services\Extensions\Registries\FooterLinkRegistry;
use App\Services\Extensions\Registries\NavigationRegistry;
use App\Services\Extensions\Registries\NotificationTypeRegistry;
use App\Services\Extensions\Registries\PublicNavigationRegistry;
use App\Services\Extensions\Registries\QuickActionRegistry;
use App\Services\Extensions\Registries\SlotRegistry;
use App\Services\Extensions\Registries\UserMenuRegistry;
use App\Services\Localization\LocaleService;
use App\Services\SettingsService;
use App\Services\Themes\ThemeResolver;
use App\Services\Themes\ThemeSettingsResolver;
use App\Services\TwoFactorPolicy;
use App\Support\Analytics;
use App\Support\Filters;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Middleware;
use Tighten\Ziggy\Ziggy;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /**
     * The panel is behind a login, so server rendering gains it nothing, and
     * its pages are free to use browser APIs during setup.
     *
     * @var array<int, string>
     */
    protected $withoutSsr = ['admin', 'admin/*'];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly ThemeResolver $themeResolver,
        private readonly ThemeSettingsResolver $themeSettings,
        private readonly NavigationRegistry $navigation,
        private readonly PublicNavigationRegistry $publicNavigation,
        private readonly AccountTabRegistry $accountTabs,
        private readonly UserMenuRegistry $userMenu,
        private readonly FooterLinkRegistry $footerLinks,
        private readonly QuickActionRegistry $quickActions,
        private readonly NotificationTypeRegistry $notificationTypes,
        private readonly SlotRegistry $slots,
        private readonly LocaleService $locales,
        private readonly OAuthProviderRegistry $oauth,
        private readonly TwoFactorPolicy $twoFactorPolicy,
    ) {}

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /** @return array<string, mixed> */
    private function resolveThemeProps(): array
    {
        return $this->themeResolver->activeProps($this->themeSettings);
    }

    /** @return array{players_online: int, games: Collection<int, array{name: string, slug: string}>, servers: Collection<int, array{name: string, map: string, players: string, ping: string, slug: string}>} */
    private function resolveAuthShell(): array
    {
        // Only rendered on auth pages — cache so the random-server pick isn't queried each time.
        return Cache::remember('inertia.auth_shell', 60, fn () => $this->buildAuthShellData());
    }

    /** @return array{players_online: int, games: Collection<int, array{name: string, slug: string}>, servers: Collection<int, array{name: string, map: string, players: string, ping: string, slug: string}>} */
    private function buildAuthShellData(): array
    {
        $games = Game::orderBy('name')->limit(6)->get(['name', 'slug']);

        $servers = Server::visible()->with(['latestSnapshot', 'game'])
            ->whereHas('latestSnapshot', fn ($q) => $q->where('is_online', true))
            ->inRandomOrder()
            ->limit(3)
            ->get();

        $latestIds = DB::table('server_snapshots')
            ->selectRaw('MAX(id) as id')
            ->groupBy('server_id');

        $playersOnline = (int) DB::table('server_snapshots')
            ->join('servers', 'servers.id', '=', 'server_snapshots.server_id')
            ->whereIn('server_snapshots.id', $latestIds)
            ->where('servers.is_active', true)
            ->where('servers.is_visible', true)
            ->where('server_snapshots.is_online', true)
            ->sum('server_snapshots.players_online');

        return [
            // A real figure for the badge beside the preview, which used to
            // repeat the same label as the heading above it.
            'players_online' => $playersOnline,
            'games' => $games->map(fn (Game $g) => [
                'name' => $g->name,
                'slug' => $g->slug,
            ])->values(),
            'servers' => $servers->map(fn (Server $s) => [
                'name' => (string) ($s->latestSnapshot?->name ?? $s->name),
                'map' => $s->latestSnapshot?->map ?? '—',
                'players' => ($s->latestSnapshot?->players_online ?? 0).' / '.($s->latestSnapshot?->players_max ?? 0),
                'ping' => $s->latestSnapshot?->ping ? $s->latestSnapshot->ping.'ms' : '—',
                'slug' => $s->game->slug,
            ])->values(),
        ];
    }

    public const MENUS_CACHE_KEY = 'inertia.menus';

    public const LEGAL_PAGES_CACHE_KEY = 'inertia.legal_pages';

    public const FOOTER_CACHE_KEY = 'inertia.site_footer';

    /**
     * messages.php of every enabled extension, nested as ext.{namespace} so the
     * frontend resolves t('ext.{namespace}.{key}'). Failures are silently
     * skipped — a broken lang file must not take down every page.
     *
     * @return array{ext?: array<string, array<string, mixed>>}
     */
    private function extensionTranslations(): array
    {
        try {
            $ext = [];

            foreach (ExtensionServiceProvider::enabledManifests() as $extension) {
                $manifest = $extension['metadata'];
                $namespace = is_string($manifest['lang_namespace'] ?? null) && $manifest['lang_namespace'] !== ''
                    ? $manifest['lang_namespace']
                    : (string) str(($manifest['slug'] ?? 'extension'))->afterLast('-')->afterLast('/');

                $messages = trans($namespace.'::messages');

                if (is_array($messages)) {
                    $ext[$namespace] = $messages;
                }
            }

            // Nested under "ext" so the frontend's dotted resolver reaches
            // t('ext.{namespace}.{key}') as translations.ext.{namespace}.{key}.
            return $ext === [] ? [] : ['ext' => $ext];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Games hosted here plus a live snapshot, for the public footer.
     *
     * @return array{games: array<int, array{slug: string, name: string, servers: int, players: int}>, servers_online: int, servers_total: int, players_online: int, latest_news_at: string|null}
     */
    private function buildFooter(): array
    {
        $servers = Server::query()
            ->where('is_active', true)
            ->where('is_visible', true)
            ->with(['latestSnapshot', 'game:id,slug,name'])
            ->get();

        $online = $servers->filter(fn (Server $s) => (bool) ($s->latestSnapshot?->is_online ?? false));

        $games = $servers
            ->groupBy(fn (Server $s) => $s->game->slug)
            ->map(fn ($group) => [
                'slug' => $group->first()->game->slug,
                'name' => $group->first()->game->name,
                'servers' => $group->count(),
                'players' => $group->sum(
                    fn (Server $s) => ($s->latestSnapshot?->is_online ?? false)
                        ? ($s->latestSnapshot->players_online ?? 0)
                        : 0
                ),
            ])
            ->sortByDesc('players')
            ->values()
            ->take(8)
            ->all();

        return [
            'games' => $games,
            'servers_online' => $online->count(),
            'servers_total' => $servers->count(),
            'players_online' => $online->sum(fn (Server $s) => $s->latestSnapshot->players_online ?? 0),
            // Lets the header mark News as new until the visitor has seen it.
            'latest_news_at' => ($latest = NewsArticle::published()->max('published_at'))
                ? Carbon::parse($latest)->toIso8601String()
                : null,
        ];
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function resolveMenus(): array
    {
        try {
            return Cache::remember(self::MENUS_CACHE_KEY, 3600, fn () => $this->buildMenus());
        } catch (\Throwable) {
            // Database unreachable (installer / outage) — render without menus.
            return [];
        }
    }

    /** @return array<string, array<int, array<string, string>>> */
    private function buildMenus(): array
    {
        $menus = Menu::with(['items' => fn ($q) => $q->whereNull('parent_id')->orderBy('sort'), 'items.children' => fn ($q) => $q->orderBy('sort')])
            ->whereNotNull('location')
            ->get();

        $result = [];
        foreach ($menus as $menu) {
            $result[$menu->location] = $menu->items->map(fn ($item) => [
                'label' => $item->label,
                'url' => $item->url,
                'target' => $item->target,
                'children' => $item->children->map(fn ($c) => [
                    'label' => $c->label,
                    'url' => $c->url,
                    'target' => $c->target,
                ])->toArray(),
            ])->toArray();
        }

        return $result;
    }

    public function share(Request $request): array
    {
        $isAdminRoute = $request->is('admin') || $request->is('admin/*');
        $isAuthRoute = $request->is(
            'login', 'register', 'forgot-password', 'reset-password', 'reset-password/*',
            'two-factor-challenge', 'admin/login', 'auth/complete-profile',
        );
        $user = $request->user();
        $canAccessAdmin = $user?->hasPermission('admin.access') ?? false;
        $locale = app()->getLocale();

        $shared = [
            ...parent::share($request),
            'app' => [
                'name' => $this->settings->appName(),
                // Settings → General → Branding; null means the wordmark.
                'logo' => $this->settings->get('branding_logo') ?: null,
                'logo_dark' => $this->settings->get('branding_logo_dark') ?: null,
                'version' => UpdateController::VERSION,
                'theme' => fn () => $this->resolveThemeProps(),
            ],
            'announcementBanner' => fn () => ! $isAdminRoute && $this->settings->get('announcement_banner_enabled', '0') === '1' && filled($this->settings->get('announcement_banner_text')) ? [
                'text' => (string) $this->settings->get('announcement_banner_text'),
                'type' => (string) ($this->settings->get('announcement_banner_type') ?: 'info'),
                'link' => (string) ($this->settings->get('announcement_banner_link') ?: ''),
            ] : null,
            'socialLinks' => fn () => $isAdminRoute ? [] : array_filter([
                'discord' => $this->settings->get('social_discord', ''),
                'steam' => $this->settings->get('social_steam', ''),
                'twitter' => $this->settings->get('social_twitter', ''),
                'youtube' => $this->settings->get('social_youtube', ''),
            ]),
            'auth' => [
                'user' => $user ? [
                    ...$user->only('id', 'name', 'email', 'is_admin'),
                    // Staff roles reach the panel through the admin.access permission,
                    // not only the is_admin flag.
                    'can_access_admin' => $canAccessAdmin,
                    'username' => $user->username,
                    'avatar' => $user->avatar,
                    'verified' => $user->hasVerifiedEmail(),
                    'two_factor_enabled' => $user->hasTwoFactorEnabled(),
                ] : null,
            ],
            'impersonating' => $request->session()->has('impersonator_id') && $user
                ? ['name' => $user->name]
                : null,
            // Admin sidebar for anyone allowed into the panel, limited to the
            // sections their permissions open (resolved once per session via Inertia::once).
            'adminNav' => Inertia::once(fn () => $canAccessAdmin
                ? $this->adminNavFor($user)
                : []),
            'registrationEnabled' => fn () => $this->settings->get('registration_enabled', '1') === '1',
            // Google Analytics is on for this page, so the cookie banner is needed.
            'cookieConsent' => fn () => rescue(fn () => Analytics::googleId($request) !== null, false, report: false),
            // Public (site header) links registered by enabled extensions.
            'publicNav' => fn () => $isAdminRoute ? [] : array_values(array_filter(
                $this->publicNavigation->compose(),
                fn (array $item) => $item['permission'] === null
                    || (bool) $user?->can($item['permission']),
            )),
            // Extension-registered account-panel tabs (auth users only).
            'accountTabs' => fn () => $user ? array_values(array_filter(
                $this->accountTabs->compose(),
                fn (array $item) => $item['permission'] === null
                    || (bool) $user->can($item['permission']),
            )) : [],
            // Extension-registered user-dropdown links (auth users only).
            'userMenu' => fn () => $user && ! $isAdminRoute ? array_values(array_filter(
                $this->userMenu->compose(),
                fn (array $item) => $item['permission'] === null
                    || (bool) $user->can($item['permission']),
            )) : [],
            // Extension-registered public footer links.
            'footerNav' => fn () => $isAdminRoute ? [] : array_values(array_filter(
                $this->footerLinks->compose(),
                fn (array $item) => $item['permission'] === null
                    || (bool) $user?->can($item['permission']),
            )),
            // Extension-registered quick actions shown in admin search (admins on admin routes only).
            'quickActions' => fn () => $isAdminRoute && $canAccessAdmin ? array_values(array_filter(
                $this->quickActions->compose(),
                fn (array $item) => $item['permission'] === null
                    || (bool) $user->can($item['permission']),
            )) : [],
            // Extension notification-type styling (type => {icon, accent}).
            'notificationTypes' => Inertia::once(fn () => $user ? $this->notificationTypes->compose() : []),
            'adminBadges' => fn () => $isAdminRoute && $canAccessAdmin
                ? Cache::remember('inertia.admin_badges', 60, static fn () => [
                    'unread_contact' => ContactMessage::whereNull('read_at')->count(),
                    'open_reports' => ContentReport::where('status', 'open')->count(),
                ])
                : [],
            // Days left in the mandatory-2FA grace window (Admin > Settings >
            // Security), or null when it doesn't apply — 2FA already on, the
            // policy is off, or this user was never touched by it.
            'twoFactorGraceDaysRemaining' => fn () => $user
                ? $this->twoFactorPolicy->daysRemaining($user)
                : null,
            'localization' => fn () => [
                'currentLocale' => $locale,
                'fallbackLocale' => $this->locales->fallbackLocale(),
                'supportedLocales' => $this->locales->supportedLocales(),
                'localeDirection' => $this->locales->direction($locale),
                'languageSwitcherEnabled' => $isAdminRoute
                    ? $this->locales->adminSwitcherEnabled()
                    : $this->locales->publicSwitcherEnabled(),
            ],
            // Icons for badges that extensions add (core badges have their own maps).
            'achievementIcons' => Inertia::once(fn () => AchievementService::extensionIcons()),
            // Ship translations once per locale instead of re-sending ~75 KB on every XHR click.
            'translations' => Inertia::once(fn () => [
                'auth' => trans('auth'),
                'account' => trans('account'),
                'messages' => trans('messages'),
                'navigation' => trans('navigation'),
                'home' => trans('home'),
                'roles' => trans('roles'),
                'members' => trans('members'),
                'profile' => trans('profile'),
                'servers' => trans('servers'),
                'news' => trans('news'),
                'rules' => trans('rules'),
                'contact' => trans('contact'),
                'legal' => trans('legal'),
                'achievements' => trans('achievements'),
                'report' => trans('report'),
                // Enabled extensions' messages.php, keyed "ext.{namespace}" —
                // reachable in Vue via t('ext.store.some_key').
                ...$this->extensionTranslations(),
            ])->as('translations:'.$locale),
            // Slot data is shared lazily — evaluated only when the page renders.
            // Frontend uses <ExtensionSlot name="home.right.bottom" /> to render.
            'extensionSlots' => fn () => $this->slots->compose(),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                // One-time reveal of a freshly generated bridge token.
                'bridge_token' => fn () => $request->session()->get('bridge_token'),
                // One-time reveal of a freshly issued API token.
                'plain_token' => fn () => $request->session()->get('plain_token'),
                // One-time reveal of a freshly generated/regenerated webhook secret.
                'webhook_secret' => fn () => $request->session()->get('webhook_secret'),
            ],
            'oauthProviders' => Inertia::once(fn () => $this->oauth->compose()),
            'legalPages' => Inertia::once(fn () => $isAdminRoute ? [] : rescue(fn () => Cache::remember(
                self::LEGAL_PAGES_CACHE_KEY,
                3600,
                fn () => LegalPage::orderBy('sort_order')->orderBy('id')
                    ->limit(5)
                    ->get(['slug', 'title'])
                    ->toArray(),
            ), [], report: false)),
            // Footer content for the public layout: the games actually hosted
            // here plus a live line. Skipped on /admin/* where no footer renders.
            'siteFooter' => fn () => $isAdminRoute ? null : rescue(fn () => Cache::remember(
                self::FOOTER_CACHE_KEY,
                120,
                fn () => $this->buildFooter(),
            ), null, report: false),
            'menus' => Inertia::once(fn () => $isAdminRoute ? [] : $this->resolveMenus()),
            'authShell' => fn () => $isAuthRoute ? rescue(fn () => $this->resolveAuthShell(), null, report: false) : null,
            // Only send ziggy in page props on full public page loads (which SSR renders);
            // admin routes bypass SSR and XHR navigations already have window.Ziggy.
            ...($request->inertia() || $isAdminRoute ? [] : [
                'ziggy' => fn () => [
                    ...(new Ziggy)->toArray(),
                    'location' => $request->url(),
                ],
            ]),
        ];

        // Extensions may add or reshape shared props via the filter chain.
        return app(FilterRegistry::class)
            ->apply(Filters::INERTIA_SHARED, $shared, $request);
    }

    /**
     * Admin sidebar sections holding only the items this user may open.
     * Super administrators keep everything through hasPermission().
     *
     * @return array<int, array{heading: ?string, items: array<int, array<string, mixed>>}>
     */
    private function adminNavFor(User $user): array
    {
        $sections = [];
        foreach ($this->navigation->compose() as $section) {
            $items = array_values(array_filter(
                $section['items'],
                fn (array $item) => $item['permission'] === null || $user->hasPermission($item['permission']),
            ));
            if ($items !== []) {
                $sections[] = [...$section, 'items' => $items];
            }
        }

        return $sections;
    }
}
