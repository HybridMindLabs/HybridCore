<?php

namespace App\Support;

use App\Services\SettingsService;
use Illuminate\Http\Request;

/**
 * The visitor-analytics script chosen in Settings → Analytics. Plausible and
 * Umami count visits without cookies and load straight away. Google Analytics
 * sets cookies, so it loads only after the visitor accepts the consent banner
 * (Consent Mode v2, everything denied by default). Nothing is added to the
 * admin panel or installer, and the providers' origins are let through the
 * content security policy.
 */
final class Analytics
{
    public const PROVIDERS = ['none', 'plausible', 'umami', 'google'];

    public const GOOGLE_ID_PATTERN = '/^G-[A-Z0-9]{4,20}$/';

    private const DEFAULT_SCRIPTS = ['plausible' => 'https://plausible.io/js/script.js'];

    /**
     * Cookieless provider script, or null when none runs here.
     *
     * @return array{src: string, attributes: array<string, string>}|null
     */
    public static function script(?Request $request = null): ?array
    {
        [$provider, $siteId] = self::config($request);
        if (! in_array($provider, ['plausible', 'umami'], true)) {
            return null;
        }

        $src = trim((string) app(SettingsService::class)->get('analytics_script_url', '')) ?: (self::DEFAULT_SCRIPTS[$provider] ?? '');
        if (! str_starts_with($src, 'https://')) {
            return null;
        }

        return [
            'src' => $src,
            'attributes' => $provider === 'umami' ? ['data-website-id' => $siteId] : ['data-domain' => $siteId],
        ];
    }

    /** Google Analytics measurement ID when GA runs here (behind the consent banner), else null. */
    public static function googleId(?Request $request = null): ?string
    {
        [$provider, $siteId] = self::config($request);

        return $provider === 'google' && preg_match(self::GOOGLE_ID_PATTERN, $siteId) ? $siteId : null;
    }

    /**
     * Extra CSP sources for the active provider.
     *
     * @return array{script: string, connect: string}
     */
    public static function cspSources(?Request $request = null): array
    {
        if (self::googleId($request) !== null) {
            // Google's documented CSP for GA4 (images are already allowed from any https host).
            return [
                'script' => ' https://*.googletagmanager.com',
                'connect' => ' https://*.google-analytics.com https://*.analytics.google.com https://*.googletagmanager.com',
            ];
        }

        $host = parse_url(self::script($request)['src'] ?? '', PHP_URL_HOST);
        $origin = is_string($host) ? ' https://'.$host : '';

        return ['script' => $origin, 'connect' => $origin];
    }

    /**
     * Legal-text placeholders that describe whatever analytics is switched on,
     * so the cookie and privacy pages stay true when the owner changes it.
     *
     * @return array<string, string>
     */
    public static function legalPlaceholders(): array
    {
        $settings = app(SettingsService::class);
        $provider = (string) $settings->get('analytics_provider', 'none');
        $google = $provider === 'google' && preg_match(self::GOOGLE_ID_PATTERN, trim((string) $settings->get('analytics_site_id', '')));

        if ($google) {
            return [
                '{analytics_summary}' => 'Apart from the cookies the site needs to work, we use Google Analytics statistics cookies, but only if you accept them in the cookie banner. You can change your choice at any time with "Cookie settings" at the bottom of every page.',
                '{analytics_cookies}' => "| `hc_consent` | Remembers whether you accepted or declined statistics cookies | 180 days |\n"
                    .'| `_ga`, `_ga_…` (Google Analytics) | Counts visits and tells returning visitors apart, only after you accept | Up to 13 months |',
                '{analytics_privacy}' => '- **Visitor statistics**: only if you accept statistics cookies, Google Analytics (Google Ireland Ltd.) receives your IP address, browser details and the pages you visit. Advertising features are switched off. You can withdraw your consent with "Cookie settings" at the bottom of any page.',
            ];
        }

        return [
            '{analytics_summary}' => 'We do not use advertising or tracking cookies, so we do not ask for cookie consent.',
            '{analytics_cookies}' => '',
            '{analytics_privacy}' => in_array($provider, ['plausible', 'umami'], true)
                ? '- **Visitor statistics**: '.ucfirst($provider).' counts visits without cookies and without storing your IP address.'
                : '',
        ];
    }

    /** @return array{0: string, 1: string} provider and site ID, provider 'none' outside public pages */
    private static function config(?Request $request): array
    {
        $request ??= request();
        if ($request->is('admin', 'admin/*', 'install', 'install/*')) {
            return ['none', ''];
        }

        $settings = app(SettingsService::class);
        $provider = (string) $settings->get('analytics_provider', 'none');
        $siteId = trim((string) $settings->get('analytics_site_id', ''));

        return $siteId === '' ? ['none', ''] : [$provider, $siteId];
    }
}
