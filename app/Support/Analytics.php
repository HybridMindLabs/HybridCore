<?php

namespace App\Support;

use App\Services\SettingsService;
use Illuminate\Http\Request;

/**
 * The visitor-analytics script chosen in Settings → General. Only cookieless
 * providers are offered (Plausible, Umami), so no consent banner is needed.
 * It is added to public pages only, never to the admin panel, and its origin
 * is let through the content security policy.
 */
final class Analytics
{
    public const PROVIDERS = ['none', 'plausible', 'umami'];

    private const DEFAULT_SCRIPTS = ['plausible' => 'https://plausible.io/js/script.js'];

    /** @return array{src: string, attributes: array<string, string>}|null */
    public static function script(?Request $request = null): ?array
    {
        $request ??= request();
        if ($request->is('admin', 'admin/*', 'install', 'install/*')) {
            return null;
        }

        $settings = app(SettingsService::class);
        $provider = (string) $settings->get('analytics_provider', 'none');
        $siteId = trim((string) $settings->get('analytics_site_id', ''));
        $src = trim((string) $settings->get('analytics_script_url', '')) ?: (self::DEFAULT_SCRIPTS[$provider] ?? '');

        if ($provider === 'none' || $siteId === '' || ! str_starts_with($src, 'https://')) {
            return null;
        }

        return [
            'src' => $src,
            'attributes' => $provider === 'umami' ? ['data-website-id' => $siteId] : ['data-domain' => $siteId],
        ];
    }

    /** scheme://host of the script, for the CSP, or null when none runs here. */
    public static function origin(?Request $request = null): ?string
    {
        $script = self::script($request);
        if ($script === null) {
            return null;
        }

        $parts = parse_url($script['src']);

        return isset($parts['host']) ? 'https://'.$parts['host'] : null;
    }
}
