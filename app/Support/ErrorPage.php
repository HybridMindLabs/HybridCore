<?php

namespace App\Support;

use App\Services\Localization\LocaleService;
use App\Services\SettingsService;
use App\Services\Themes\ThemeResolver;
use App\Services\Themes\ThemeSettingsResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Everything the error pages need, resolved defensively: they render when the
 * database, cache or session may be the very thing that failed.
 */
class ErrorPage
{
    /** Messages the framework writes itself; they tell a visitor nothing. */
    private const FRAMEWORK_MESSAGES = ['Forbidden', 'This action is unauthorized.', 'Invalid signature.', 'Service Unavailable'];

    /** 5x7 dot patterns for the status code, one string per digit. */
    private const DIGITS = [
        '0' => '.###.#...##...##...##...##...#.###.',
        '1' => '..#...##....#....#....#....#...###.',
        '2' => '.###.#...#....#...#...#...#...#####',
        '3' => '####.....#....#.###.....#....#####.',
        '4' => '#...##...##...#.####....#....#....#',
        '5' => '######....####.....#....##...#.###.',
        '6' => '.###.#....#....####.#...##...#.###.',
        '7' => '#####....#...#...#...#....#....#...',
        '8' => '.###.#...##...#.###.#...##...#.###.',
        '9' => '.###.#...##...#.####....#....#.###.',
    ];

    /**
     * Links an error page to its log entry. One per request.
     */
    public static function reference(): string
    {
        $request = request();

        if (! $request->attributes->has('error_reference')) {
            $request->attributes->set('error_reference', Str::upper(Str::random(8)));
        }

        return (string) $request->attributes->get('error_reference');
    }

    /** @return array<string, mixed> */
    public static function data(int $status, ?Throwable $exception = null, ?string $key = null): array
    {
        $request = request();
        $locale = self::applyLocale($request);
        $settings = rescue(fn () => app(SettingsService::class), null, report: false);
        $get = fn (string $name) => rescue(fn () => $settings?->get($name), null, report: false);

        $key ??= Lang::has("errors.{$status}.title") ? (string) $status : ($status >= 500 ? '5xx' : '4xx');
        $retryAfter = $exception instanceof HttpExceptionInterface ? (int) ($exception->getHeaders()['Retry-After'] ?? 0) : 0;

        return [
            'status' => $status,
            'key' => $key,
            'locale' => $locale,
            'direction' => rescue(fn () => app(LocaleService::class)->direction($locale), 'ltr', report: false),
            'brand' => (string) (rescue(fn () => $settings?->appName(), null, report: false) ?? config('app.name', 'HybridCore')),
            'logo' => $get('branding_logo_dark') ?: $get('branding_logo'),
            'favicon' => $get('branding_favicon') ?: '/favicon.ico',
            'accent' => self::accent(),
            'path' => Str::limit('/'.ltrim(rawurldecode($request->path()), '/'), 80),
            'reason' => self::reason($status, $exception),
            'retryAfter' => min(max($retryAfter, 0), 3600),
            'reference' => $status === 500 ? self::reference() : null,
            'retryUrl' => $request->isMethod('GET') ? $request->fullUrl() : (self::previous($request) ?? url('/')),
            'backUrl' => self::previous($request),
            'impacts' => self::impacts($status),
        ];
    }

    /**
     * An Inertia visit that fails would otherwise show the error page inside a
     * modal frame. Page visits get the real page; form submissions go back to
     * the form with a message, so nothing typed is lost.
     */
    public static function forInertia(Response $response, Request $request): Response
    {
        $status = $response->getStatusCode();

        if (! $request->header('X-Inertia')
            || $status < 400
            // 409 and 423 are answered by the client: asset refresh and password confirmation.
            || in_array($status, [409, 422, 423], true)
            // Background refreshes must not take over a page someone is working on.
            || $request->header('X-Inertia-Partial-Component')
            || $request->header('Purpose') === 'prefetch'
            || $request->expectsJson()
            || (config('app.debug') && $status === 500)) {
            return $response;
        }

        if ($request->isMethod('GET')) {
            return Inertia::location($request->fullUrl());
        }

        if (! $request->hasSession()) {
            return $response;
        }

        $key = Lang::has("errors.{$status}.toast") ? (string) $status : '5xx';

        return redirect()->back(303, [], url('/'))
            ->with('error', __("errors.{$key}.toast", ['reference' => self::reference()]));
    }

    /**
     * An unknown address never reaches the locale middleware, so the language
     * comes from the URL, then the browser, then the site default.
     */
    private static function applyLocale(Request $request): string
    {
        if ($request->route() === null) {
            rescue(function () use ($request): void {
                $locales = app(LocaleService::class);
                $segment = (string) $request->segment(1);
                $preferred = $request->header('Accept-Language')
                    ? $request->getPreferredLanguage([$locales->defaultLocale(), ...$locales->supportedCodes()])
                    : null;

                app()->setLocale($locales->isSupported($segment) ? $segment : ($preferred ?? $locales->defaultLocale()));
            }, report: false);
        }

        return app()->getLocale();
    }

    private static function accent(): string
    {
        $accent = rescue(function () {
            $theme = app(ThemeResolver::class)->resolve();

            return $theme ? (app(ThemeSettingsResolver::class)->effective($theme)['hc_accent'] ?? null) : null;
        }, null, report: false);

        return is_string($accent) && preg_match('/^#[0-9a-f]{6}$/i', $accent) ? $accent : '#22d3ee';
    }

    private static function reason(int $status, ?Throwable $exception): ?string
    {
        if (! in_array($status, [403, 503], true) || ! $exception instanceof HttpExceptionInterface) {
            return null;
        }

        $message = trim($exception->getMessage());

        return $message === '' || in_array($message, self::FRAMEWORK_MESSAGES, true) ? null : $message;
    }

    /** The page the visitor came from, only when it is on this site. */
    private static function previous(Request $request): ?string
    {
        $referer = (string) $request->headers->get('referer');

        return str_starts_with($referer, $request->getSchemeAndHttpHost().'/') && $referer !== $request->fullUrl()
            ? $referer
            : null;
    }

    /**
     * The status code as bullet impacts: position, size and firing order. The
     * spread is derived from the code, so a page always looks the same.
     *
     * @return array<int, array{x: float, y: float, r: float, delay: int}>
     */
    private static function impacts(int $status): array
    {
        $impacts = [];
        $noise = fn (string $seed): float => (crc32($status.$seed) % 1000) / 1000;

        foreach (str_split((string) $status) as $position => $digit) {
            foreach (str_split(self::DIGITS[$digit]) as $cell => $mark) {
                if ($mark !== '#') {
                    continue;
                }

                $seed = "-{$position}-{$cell}";
                $impacts[] = [
                    'x' => round(12 + $position * 72 + ($cell % 5) * 12 + ($noise($seed.'x') - 0.5) * 3.4, 1),
                    'y' => round(12 + intdiv($cell, 5) * 12 + ($noise($seed.'y') - 0.5) * 3.4, 1),
                    'r' => round(3.7 + $noise($seed.'r') * 1.5, 1),
                    'delay' => (int) round(($position * 0.28 + $noise($seed.'d') * 0.3) * 1000),
                ];
            }
        }

        return $impacts;
    }
}
