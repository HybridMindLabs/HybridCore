<div align="center">

<img src="public/icon-192.png" alt="HybridCore" width="88" height="88" />

# HybridCore

**The self-hosted CMS and community platform built for gaming networks, server owners, and multiplayer projects.**

Run your servers, player accounts, store payments, news, real-time chat, and in-game rewards from one fast admin panel, on your own infrastructure.

<p>
  <a href="https://github.com/HybridMindLabs/HybridCore/actions/workflows/ci.yml"><img src="https://github.com/HybridMindLabs/HybridCore/actions/workflows/ci.yml/badge.svg" alt="CI" /></a>
  <a href="https://github.com/HybridMindLabs/HybridCore/actions/workflows/security-audit.yml"><img src="https://github.com/HybridMindLabs/HybridCore/actions/workflows/security-audit.yml/badge.svg" alt="Security Audit" /></a>
  <a href="https://github.com/HybridMindLabs/HybridCore/releases"><img src="https://img.shields.io/github/v/release/HybridMindLabs/HybridCore?label=release&color=0ea5e9" alt="Latest Release" /></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-PolyForm%20Noncommercial%201.0-334155" alt="License" /></a>
</p>

<p>
  <img src="https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white" alt="PHP 8.3+" />
  <img src="https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white" alt="Laravel 13" />
  <img src="https://img.shields.io/badge/Vue-3%20%2B%20TypeScript-4FC08D?logo=vuedotjs&logoColor=white" alt="Vue 3 + TypeScript" />
  <img src="https://img.shields.io/badge/Inertia.js-3-9553E9" alt="Inertia.js 3" />
  <img src="https://img.shields.io/badge/Tailwind_CSS-4-06B6D4?logo=tailwindcss&logoColor=white" alt="Tailwind CSS 4" />
  <img src="https://img.shields.io/badge/PHPStan-Level%206-2563EB" alt="PHPStan Level 6" />
</p>

<p>
  <a href="#why-hybridcore">Why HybridCore</a> ·
  <a href="#whats-inside">What's Inside</a> ·
  <a href="#architecture">Architecture</a> ·
  <a href="#quick-start">Quick Start</a> ·
  <a href="#extensions--themes">Extensions &amp; Themes</a> ·
  <a href="#documentation">Docs</a>
</p>

<br />

<img src="public/images/hero/hybridcore-server.webp" alt="HybridCore gaming community platform" width="840" />

</div>

---

## Why HybridCore?

Running a multiplayer community usually means stitching together five separate tools: a generic CMS, a third-party server list, an external store with a monthly cut, a forum, and brittle glue scripts that break whenever a game or framework updates.

HybridCore puts the entire operation on one self-hosted stack:

| Problem with cobbled stacks | How HybridCore handles it |
|---|---|
| Generic CMS with bolted-on gaming plugins | Built for game servers from day one: native A2S, Minecraft SLP, and FiveM query drivers, uptime history, reviews, and hidden backend nodes behind proxies. |
| Fragile RCON scripts for VIPs and rewards | Built-in HTTPS Game-Server Bridge with SHA-256 hashed tokens, retry queue, delivery logs, and event ingestion for AMXX, SourceMod, or any HTTP plugin. |
| SaaS store fees and vendor lock-in | Self-hosted payment ledger supporting Stripe, PayPal, Revolut, and Crypto behind one driver interface, with automatic PDF invoices, refunds, and finance reports. |
| Bloated core full of features you never use | Lean core plus Extension SDK v2. Stores, forums, ban lists, voting, stats, and tournaments install as modular extensions with isolated migrations. |
| Risky manual server updates | One-click panel or CLI self-updater with pre-flight checks, automatic `mysqldump` backup before migrating, health verification, and automatic rollback on failure. |
| Restrictive ecosystems for creators | Extension and theme authors keep full ownership and may sell or license their packages commercially under an explicit license exception. |

### Built for

- Counter-Strike 1.6 and CS2 server networks
- Minecraft, Rust, and FiveM communities
- Multi-game clans and esports projects that want one unified hub
- PHP and Vue developers building and selling commercial gaming extensions or themes

## What's Inside

### Game Servers & In-Game Bridge

- Live server browser powered by native query drivers (`SourceDriver` A2S for CS 1.6, CS2, Rust, and GoldSource/Source games; `MinecraftDriver` SLP; `FiveMDriver`).
- Real-time player counts, current map display, 7- and 30-day uptime history, player reviews, and star ratings.
- Hidden server support for backend nodes behind BungeeCord or Velocity, plus custom display addresses for proxy/domain setups.
- Token-authenticated **Game-Server Bridge** (`/api/bridge/*`) with command queuing, automatic redelivery (up to 5 attempts), pending cancellation, and telemetry ingestion (`player.kill`, connects, chat) dispatched straight to extensions. See [BRIDGE.md](BRIDGE.md).

### Payments & Financial Reporting

- Four payment drivers out of the box: **Stripe**, **PayPal**, **Revolut**, and **Crypto**, all sharing one driver contract and signed webhook handler.
- Complete payment ledger with refunds, recurring subscriptions, automatic PDF invoices, and date-range CSV exports.
- Built-in **Finance Report** tracking net revenue, refunds, order counts, paying members, MRR, period-over-period deltas, top sellers, payment method breakdown, and top supporters.

### Identity, Security & Moderation

- Full authentication suite: registration, email verification, password reset, TOTP 2FA, WebAuthn/Passkeys, brute-force lockout, and new-device login email alerts.
- Configurable mandatory-2FA policy for staff with a per-admin grace period.
- OAuth sign-in for **Discord**, **Steam**, and **Google** with encrypted credential storage in the database.
- Visual Role & Permission editor with multi-role assignment and wildcard permissions.
- Player account area: profile, avatar/banner upload, privacy modes, active session management with revocation, connected accounts, post-registration onboarding wizard, and GDPR data export/deletion.
- **Sudo mode** requiring password re-confirmation every 15 minutes before destructive admin actions (deleting users, issuing refunds, managing tokens, restoring backups, running updates).
- Full audit log recording who changed what (old to new values) with secrets redacted automatically.

### Community, CMS & Media

- Public player profiles, searchable member directory, following, activity feeds, blocking, online presence, and earned achievements/badges.
- Real-time private messaging with live delivery and typing indicators over Laravel Reverb WebSockets.
- News CMS with categories, tags, comments, `@mentions`, scheduled publishing, content reporting, unified moderation queue, and restore-capable trash.
- **Visual Page Builder** with reusable blocks (hero, rich text, columns, live servers, latest news, FAQ, call to action, image, gallery, YouTube, divider), live preview, scheduled publishing, 30-version revision history, and custom blocks registered by extensions.
- **Media Library** with bulk WebP upload (preserving animations), folders, alt text, multi-select cleanup, and a usage lookup across pages, news, rules, settings, and extensions that prevents deleting images still in use.

### Admin Panel & Operations

- Unified dashboard with growth metrics, revenue summaries, analytics, and live activity.
- Instant global command search (`Ctrl+K`) across users, servers, news, payments, and admin pages with type filters.
- 360-degree user view (roles, notes, payments, extension activity, impersonation), IP bans, sortable tables, saved filter views, and CSV exports.
- Per-admin staff alerts (server offline, contact message, content report, failed payment) delivered in-panel or by email to every staff member whose role can act on them.
- Scoped **Public REST API** (`/api/v1`) for Discord bots and external tools (servers, live players, stats, news, profiles, notifications, `users:lookup`) with per-token abilities, rate limits, and one-click rotation.
- Outbound **Webhooks** for any core or extension event (including `server.offline` and `server.online`) with HMAC signatures, delivery logs, test sends, and Discord-formatted embeds.
- Built-in system health screen (scheduler, Horizon workers, Reverb status), scheduled database backups, SEO/sitemap automation, email templates, maintenance mode, and full English + Bulgarian i18n.
- **Safe self-updates** from Admin or CLI with a pre-flight compatibility report, live progress bar, pre-migration database backup, post-update health check, optional GPG commit signature verification, and automatic rollback.

## Architecture

HybridCore keeps core logic lean and pushes game-specific features into extensions through well-defined registries, hooks, filters, and UI slots.

```mermaid
flowchart TB
    Players["Players & Visitors (Vue 3 + Inertia SSR)"] --> Core
    Admins["Staff Admin Panel (Ctrl+K, Page Builder, Sudo Mode)"] --> Core
    Bots["Discord Bots & Integrations (/api/v1 Scoped Tokens)"] --> Core
    GameServers["Game Servers (CS2 / CS1.6 / MC / Rust / FiveM)"] <-->|"A2S / SLP / FiveM Query + HTTPS Bridge"| Core

    subgraph Core["HybridCore (Laravel 13 + PHP 8.3+)"]
        direction LR
        App["Core Services\nAuth, Payments, CMS, Media, Audit"]
        SDK["Extension SDK v2\nHooks, Filters, Slots, Registries"]
        App <--> SDK
    end

    SDK <--> Ext["Extensions & Themes\nShop, Bans, Vote, Forum, Stats, Custom"]
    Core <--> DB[("MySQL / MariaDB")]
    Core <--> Redis[("Redis\nCache, Sessions, Horizon Queues")]
    Core <--> Reverb["Laravel Reverb\nWebSockets (DMs, Presence, Alerts)"]
    Core <--> Gateways["Payment Gateways\nStripe, PayPal, Revolut, Crypto"]
```

## Tech Stack

| Layer | Technology |
|---|---|
| Backend | PHP 8.3+ / 8.4, Laravel 13 |
| Frontend | Vue 3, Inertia.js 3 (with SSR support), TypeScript 6 |
| Styling & Icons | Tailwind CSS 4, `@lucide/vue` |
| Database | MySQL 8.0+ / MariaDB 10.6+ |
| Cache, Queues & Search | Redis 6+, Laravel Horizon, Laravel Scout |
| Real-time | Laravel Reverb (WebSockets) |
| Monitoring & Flags | Laravel Pulse, Laravel Pennant |
| Build & Testing | Vite 8, PHPUnit 12 / ParaTest (1,087 tests), Playwright, PHPStan Level 6, Laravel Pint, ESLint |

## Quick Start

### Prerequisites

- PHP 8.3+ with required extensions (see [DEPLOYMENT.md](DEPLOYMENT.md#1-server-requirements))
- Composer 2.x and Node.js 20.19+
- MySQL 8.0+ / MariaDB 10.6+ and Redis 6+

### Local installation

```bash
git clone https://github.com/HybridMindLabs/HybridCore.git hybridcore
cd hybridcore

composer install
npm install

cp .env.example .env
php artisan key:generate

npm run build
```

Point your web server at `public/` (or run `php artisan serve`) and visit the site. On first launch, HybridCore redirects automatically to the 6-step web installer at `/install`:

1. **Welcome:** platform overview
2. **Requirements:** PHP version, extensions, and directory permissions check
3. **Database:** live connection verification before saving
4. **Admin Account:** create the initial super-admin
5. **Site Settings:** site name, URL, default locale, and timezone
6. **Finish:** runs migrations, seeds defaults, and locks installation

Installation state is tracked by three independent markers (`storage/installed.lock`, `APP_INSTALLED=true`, and the `installed_at` database setting), so a temporary database outage or missing file cannot accidentally reopen the installer. Inspect anytime with `php artisan hybridcore:install-status`.

### Daily development commands

```bash
npm run dev                     # Vite dev server with hot reload
php artisan serve               # Local HTTP server
php artisan horizon             # Redis queue workers
php artisan test --parallel     # Run the full PHP test suite
./vendor/bin/pint               # Code formatting (Laravel Pint)
./vendor/bin/phpstan analyse    # Static analysis (PHPStan Level 6)
npm run lint                    # ESLint check
npm run type-check              # Vue / TypeScript type check
npm run build                   # Production client + SSR build
```

## Extensions & Themes

### Extensions (SDK v2)

Extensions live in `extensions/{vendor}/{name}/` and are managed from **Admin → Extensions** (disk sync, ZIP upload, enable/disable, GitHub release checks, one-click updates, and uninstall with optional data retention).

- Scaffold a new extension in seconds:
  ```bash
  php artisan hybridcore:make-extension yourvendor/yourname --with-admin --with-web
  ```
- Register routes (`web`, `admin`, `api`), migrations, seeders, scheduled tasks, permissions, API abilities, webhooks, admin navigation, dashboard widgets, page builder blocks, search providers, profile/account tabs, hooks, value filters, and Vue page slots without modifying a single core file.
- ZIP imports validate manifest integrity and archive paths; updates swap files atomically and roll back if migrations fail; an extension that fails to boot is isolated and flagged in Admin instead of crashing the site.
- A complete working reference extension ships inside the repository at [`extensions/hybridcore/demo/`](extensions/hybridcore/demo/README.md).

### Themes

Themes live in `themes/{Name}/`, customize the public storefront/community UI (while keeping the admin panel consistent and reliable), and expose typed settings (`color`, `text`, `textarea`, `toggle`, `select`, `image`) directly in **Admin → Themes**. Color tokens inject cleanly as CSS variables before first paint.

## Updating in Production

```bash
php artisan hybridcore:update          # Git install: pre-flight, backup, pull, composer, migrate
php artisan hybridcore:update --local  # ZIP install: run after replacing release files
```

Updates can also be triggered from **Admin → System → Updates** (which rebuilds frontend assets automatically). Pre-flight checks abort safely if tracked files were modified or disk space is under 512 MB, and any failed step rolls back migrations and code automatically. Switch to the `beta` channel to test pre-releases, or enable `HYBRIDCORE_REQUIRE_SIGNED_UPDATES=true` to require GPG-verified commits.

## Documentation

| Guide | What it covers | Audience |
|---|---|---|
| [DEPLOYMENT.md](DEPLOYMENT.md) | Full Linux production setup: requirements, nginx, Redis, Supervisor, Reverb, SSR, hardening, upgrades, and release ZIP builds | Server Admins |
| [extensions/BUILDING_EXTENSIONS.md](extensions/BUILDING_EXTENSIONS.md) | Complete Extension SDK v2 reference: manifest, `ServiceProvider`, registries, hooks, filters, page slots, blocks, and conventions | Extension Developers |
| [docs/wiki/Managing-Extensions.md](docs/wiki/Managing-Extensions.md) | Installing, updating, disabling, and uninstalling extensions from the admin panel, plus the trust model | Site Administrators |
| [BRIDGE.md](BRIDGE.md) | Game-Server Bridge protocol: SHA-256 auth, `/poll`, `/ack`, `/events`, retry semantics, and security rules | Game Plugin Developers |
| [themes/Default/README.md](themes/Default/README.md) | Theme manifest (`theme.json`), settings schema, CSS color token overrides, and structure | Theme Designers |
| [extensions/hybridcore/demo/README.md](extensions/hybridcore/demo/README.md) | Working reference extension demonstrating every registry in Extension SDK v2 | Extension Developers |
| [DESIGN.md](DESIGN.md) | Official dark-first design system, Tailwind v4 color tokens, typography, and UI specifications | Frontend & Theme Devs |
| [CONTRIBUTING.md](CONTRIBUTING.md) | Branch workflow, Conventional Commits, automated releases, code standards, and PR checks | Contributors |
| [SECURITY.md](SECURITY.md) | Supported versions, built-in security controls, private vulnerability reporting, and extension trust boundaries | Security & Operators |
| [CHANGELOG.md](CHANGELOG.md) | Full release history (auto-updated on every release) | Everyone |
| [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md) | Community standards and reporting | Everyone |

## License

HybridCore is licensed under **[PolyForm Noncommercial 1.0.0](LICENSE)**:

- **Free to self-host and run** for your own gaming communities, clans, and non-profit projects.
- **Reselling or white-labeling HybridCore itself** as a commercial product or hosted service is not permitted without a commercial license.
- **Explicit exception for creators:** Extension and theme authors own their work completely and may sell, distribute, or license their extensions and themes under any terms they choose.

See [LICENSE](LICENSE) for the full legal text.
