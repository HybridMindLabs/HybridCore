<?php

namespace App\Services\Themes;

use App\Models\Theme;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Resolves the currently active theme for use by the public frontend.
 */
class ThemeResolver
{
    public const ACTIVE_PROPS_CACHE_KEY = 'theme.active_props';

    public static function clearCache(): void
    {
        Cache::forget(self::ACTIVE_PROPS_CACHE_KEY);
    }

    public function __construct(private readonly SettingsService $settings) {}

    /**
     * Returns cached active theme slug and effective settings as a plain array
     * (safe with cache.serializable_classes = false).
     *
     * @return array{slug: string, settings: array<string, mixed>}
     */
    public function activeProps(ThemeSettingsResolver $settingsResolver): array
    {
        /** @var array{slug: string, settings: array<string, mixed>} $props */
        $props = Cache::remember(self::ACTIVE_PROPS_CACHE_KEY, 300, function () use ($settingsResolver): array {
            $theme = $this->resolve();

            return [
                'slug' => $theme?->slug ?? 'default',
                'settings' => $theme ? $settingsResolver->effective($theme) : [],
            ];
        });

        return $props;
    }

    /**
     * Returns the active Theme model, falling back to the Default theme by slug,
     * then to the first installed theme, then null if none exist.
     */
    public function resolve(): ?Theme
    {
        try {
            if (! Schema::hasTable('themes')) {
                return null;
            }

            return Theme::where('active', true)->first()
                ?? Theme::where('slug', 'default')->first()
                ?? Theme::whereNotNull('installed_at')->first();
        } catch (\Throwable) {
            // No reachable database (fresh install, outage). Schema::hasTable()
            // throws rather than returning false here, so the check above is not
            // enough on its own. Callers fall back to the default theme.
            return null;
        }
    }

    public function activeSlug(): string
    {
        return $this->resolve()?->slug
            ?? $this->settings->get('active_theme', 'default')
            ?? 'default';
    }

    /**
     * Returns the absolute filesystem path of the active theme directory.
     * Returns null when no theme is resolved (themes directory empty).
     */
    public function activeThemePath(): ?string
    {
        $theme = $this->resolve();

        return $theme ? base_path('themes/'.$theme->path) : null;
    }
}
