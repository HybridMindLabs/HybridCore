<?php

use App\Http\Middleware\CheckIpBan;
use App\Http\Middleware\EnsureAppIsInstalled;
use App\Http\Middleware\EnsureIsAdmin;
use App\Http\Middleware\EnsureNotBanned;
use App\Http\Middleware\EnsureNotInMaintenance;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsureTwoFactorEnabled;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfInstalled;
use App\Http\Middleware\RequireRecentPassword;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\TrackLastSeen;
use App\Http\Middleware\TrackPageView;
use App\Services\Installer\InstallationStateService;
use App\Support\ErrorPage;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function (): void {
            // Installer — accessible only when not yet installed.
            //
            // Every middleware that touches the database is excluded: before
            // installation there is no database to touch, and the installer is
            // precisely the page that must render when the database is absent
            // or misconfigured. None of them are meaningful here anyway —
            // there are no analytics, bans, or maintenance flags to read yet.
            Route::middleware(['web', RedirectIfInstalled::class])
                ->withoutMiddleware([
                    EnsureNotInMaintenance::class,
                    EnsureNotBanned::class,
                    TrackPageView::class,
                    TrackLastSeen::class,
                    CheckIpBan::class,
                ])
                ->prefix('install')
                ->group(base_path('routes/installer.php'));

            // Admin auth (login/logout) — accessible when installed, no auth required
            Route::middleware(['web', EnsureAppIsInstalled::class])
                ->prefix('admin')
                ->group(base_path('routes/admin_auth.php'));

            // Admin panel — requires installation + authentication + admin role
            // + (once its grace period elapses) two-factor authentication.
            Route::middleware(['web', EnsureAppIsInstalled::class, 'auth', EnsureIsAdmin::class, EnsureTwoFactorEnabled::class])
                ->prefix('admin')
                ->group(base_path('routes/admin.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // An update puts the site in maintenance mode for its whole run; the
        // panel's progress poll must keep answering or the progress bar
        // freezes until the very end. It stays behind admin auth.
        $middleware->preventRequestsDuringMaintenance(except: ['admin/updates/status']);

        // Most self-hosted installs sit behind Cloudflare, a load balancer or
        // some other reverse proxy. The origin then sees a plain HTTP request
        // from the proxy's IP, so without honouring the forwarded headers
        // Laravel builds http:// URLs for an https:// site — redirects get
        // blocked as mixed content — and every visitor shares the proxy's
        // address, which quietly breaks rate limiting and IP bans.
        //
        // Defaults to trusting any proxy, because we cannot know the owner's
        // topology. Set TRUSTED_PROXIES to a comma-separated list to restrict
        // it (recommended when the origin is reachable directly, since a
        // trusted proxy is allowed to declare the client's IP).
        $trustedProxies = trim((string) env('TRUSTED_PROXIES', '*'));

        if ($trustedProxies !== '') {
            $middleware->trustProxies(
                at: $trustedProxies === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', $trustedProxies)))),
                headers: Request::HEADER_X_FORWARDED_FOR
                    | Request::HEADER_X_FORWARDED_HOST
                    | Request::HEADER_X_FORWARDED_PORT
                    | Request::HEADER_X_FORWARDED_PROTO
                    | Request::HEADER_X_FORWARDED_AWS_ELB,
            );
        }

        $middleware->append(SecurityHeaders::class);

        $middleware->web(append: [
            SetLocale::class,
            EnsureNotInMaintenance::class,
            EnsureNotBanned::class,
            HandleInertiaRequests::class,
            TrackPageView::class,
            TrackLastSeen::class,
            CheckIpBan::class,
        ]);

        $middleware->api(append: [
            CheckIpBan::class,
            EnsureNotBanned::class,
        ]);

        // When not authenticated: redirect to admin login if on admin path and app is installed;
        // otherwise redirect to the installer.
        $middleware->redirectGuestsTo(function (Request $request) {
            $installed = app(InstallationStateService::class)->isInstalled();

            if ($installed) {
                return ($request->is('admin') || $request->is('admin/*'))
                    ? route('admin.login')
                    : route('login');
            }

            return route('installer.welcome');
        });

        $middleware->alias([
            'installed' => EnsureAppIsInstalled::class,
            'not_installed' => RedirectIfInstalled::class,
            'admin' => EnsureIsAdmin::class,
            'perm' => EnsurePermission::class,
            'abilities' => CheckAbilities::class,
            'sudo' => RequireRecentPassword::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            // expectsJson() is Laravel's own default and has to stay in the
            // condition. Narrowing this to api/* alone made every fetch()-based
            // endpoint outside that prefix answer a failed validation with a
            // redirect instead of a 422, so the JSON the caller was waiting for
            // never arrived — see the 2FA disable and recovery-code forms.
            fn (Request $request) => $request->is('api/*')
                || $request->isPrecognitive()
                || $request->expectsJson(),
        );

        // Safety net: before installation, any stray database error becomes a
        // redirect to the installer instead of a raw 500. The installer itself
        // is exempt so its own connection test errors still surface properly.
        $exceptions->render(function (QueryException $e, Request $request) {
            $installed = file_exists(storage_path('installed.lock'))
                || (bool) config('app.installed', false);

            if (! $installed && ! $request->is('install*') && ! $request->expectsJson()) {
                return redirect('/install');
            }

            return null; // default handling
        });

        // The code shown on the error page, so the entry can be found in System Logs.
        $exceptions->context(fn (): array => app()->runningInConsole() && ! app()->runningUnitTests()
            ? []
            : ['error_id' => ErrorPage::reference()]);

        $exceptions->respond(fn (Response $response, Throwable $e, Request $request) => ErrorPage::forInertia($response, $request));
    })->create();
