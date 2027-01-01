<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateSettingsRequest;
use App\Mail\TestMailMail;
use App\Models\ActivityLog;
use App\Models\Extension;
use App\Models\Role;
use App\Models\Theme;
use App\Services\ActivityLogService;
use App\Services\Extensions\ExtensionSettingsResolver;
use App\Services\Extensions\Registries\SettingsRegistry;
use App\Services\Localization\LocaleService;
use App\Services\SettingsService;
use App\Support\BusinessDetails;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

class SettingController extends Controller
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly ActivityLogService $activity,
        private readonly SettingsRegistry $extensionSettingsRegistry,
        private readonly ExtensionSettingsResolver $extensionResolver,
    ) {}

    public function index(): Response
    {
        return Inertia::render('Admin/Settings/Index', [
            'settings' => $this->formValues(fn (string $key, mixed $default = null) => $this->settings->get($key, $default)),
            // The same shape with nothing stored, for "reset to default".
            'defaults' => $this->formValues(fn (string $key, mixed $default = null) => $default),
            'localeCatalog' => app(LocaleService::class)->catalog(),
            'timezones' => timezone_identifiers_list(),
            'roles' => Role::orderBy('sort')->get(['id', 'name', 'slug', 'color']),
            'extensionSettings' => $this->extensionDirectory(),
            'disabledExtensions' => Extension::where('enabled', false)->count(),
            'history' => $this->history(),
        ]);
    }

    /**
     * Every enabled extension and where its settings live: its own settings
     * page when it registered one, the generic form on its extension page when
     * it only declares a settings schema, or nothing. Pages the viewer may not
     * open are left out.
     *
     * @return array<int, array<string, mixed>>
     */
    private function extensionDirectory(): array
    {
        $user = request()->user();
        $pages = collect($this->extensionSettingsRegistry->compose())
            ->filter(fn (array $p) => $p['permission'] === null || $user?->can($p['permission']))
            ->keyBy('slug');

        $entries = Extension::where('enabled', true)->orderBy('name')->get()->map(function (Extension $ext) use ($pages) {
            $namespace = $ext->metadata['lang_namespace'] ?? str($ext->slug)->afterLast('/')->toString();
            $page = $pages->pull($namespace);
            $fields = count(rescue(fn () => $this->extensionResolver->schema($ext), [], report: false));

            return [
                'id' => $ext->id,
                'name' => $ext->name,
                'description' => $ext->description,
                'version' => $ext->version,
                'author' => $ext->author,
                'settings_url' => $page['url'] ?? ($fields > 0 ? route('admin.extensions.show', $ext, absolute: false).'#settings' : null),
                'fields' => $fields,
                'custom_page' => $page !== null,
                'manage_url' => route('admin.extensions.show', $ext, absolute: false),
            ];
        });

        // A settings page with no matching extension (registered by core or a
        // renamed extension) is still listed, so nothing becomes unreachable.
        $orphans = $pages->values()->map(fn (array $p) => [
            'id' => null, 'name' => $p['label'], 'description' => null, 'version' => null, 'author' => null,
            'settings_url' => $p['url'], 'fields' => 0, 'custom_page' => true, 'manage_url' => null,
        ]);

        return $entries->concat($orphans)->values()->all();
    }

    /**
     * Every setting as the form edits it, read through $get, so the page can
     * be given both the stored values and the defaults.
     *
     * @param  Closure(string, mixed=): mixed  $get
     * @return array<string, mixed>
     */
    private function formValues(Closure $get): array
    {
        return [
            'app_name' => $get('app_name', config('app.name')),
            'app_url' => $get('app_url', config('app.url')),
            'default_locale' => $get('default_locale', 'en'),
            'timezone' => $get('timezone', config('app.timezone', 'UTC')),
            'maintenance_mode' => (bool) $get('maintenance_mode', '0'),
            'active_theme' => $get('active_theme', 'default'),
            'active_theme_name' => Theme::where('slug', $get('active_theme', 'default'))->value('name'),
            'seo_site_title' => $get('seo_site_title', ''),
            'seo_meta_description' => $get('seo_meta_description', ''),
            'seo_og_image' => $get('seo_og_image', ''),
            'social_discord' => $get('social_discord', ''),
            'social_steam' => $get('social_steam', ''),
            'social_twitter' => $get('social_twitter', ''),
            'social_youtube' => $get('social_youtube', ''),
            'registration_enabled' => $get('registration_enabled', '1') === '1',
            'email_verification_required' => $get('email_verification_required', '0') === '1',
            'default_user_role' => $get('default_user_role', 'member'),
            'oauth_enabled' => $get('oauth_enabled', '0') === '1',
            'oauth_discord_enabled' => $get('oauth_discord_enabled', '0') === '1',
            'oauth_discord_client_id' => $get('oauth_discord_client_id', ''),
            'oauth_discord_client_secret_set' => filled($get('oauth_discord_client_secret')),
            'oauth_steam_enabled' => $get('oauth_steam_enabled', '0') === '1',
            'oauth_steam_client_secret_set' => filled($get('oauth_steam_client_secret')),
            'oauth_google_enabled' => $get('oauth_google_enabled', '0') === '1',
            'oauth_google_client_id' => $get('oauth_google_client_id', ''),
            'oauth_google_client_secret_set' => filled($get('oauth_google_client_secret')),
            'password_min_length' => (int) ($get('password_min_length', '8') ?: 8),
            'password_require_mixed' => $get('password_require_mixed', '0') === '1',
            'password_require_numbers' => $get('password_require_numbers', '1') === '1',
            'require_2fa_for_admins' => $get('security.require_2fa_for_admins', '1') === '1',
            'require_2fa_grace_days' => (int) ($get('security.require_2fa_grace_days', '3') ?: 3),
            'loc_default_locale' => $get('localization.default_locale', 'en') ?: 'en',
            'loc_fallback_locale' => $get('localization.fallback_locale', 'en') ?: 'en',
            'loc_supported_locales' => $get('localization.supported_locales', 'en,bg') ?: 'en,bg',
            'loc_public_switcher' => ($get('localization.public_switcher_enabled') ?? '1') === '1',
            'loc_admin_switcher' => ($get('localization.admin_switcher_enabled') ?? '1') === '1',
            'avatar_enabled' => ($get('avatar_enabled', '1')) === '1',
            'avatar_max_kb' => (int) ($get('avatar_max_kb', '2048') ?: 2048),
            'banner_enabled' => ($get('banner_enabled', '1')) === '1',
            'banner_max_kb' => (int) ($get('banner_max_kb', '4096') ?: 4096),
            'username_change_cooldown_days' => (int) ($get('username_change_cooldown_days', '30') ?: 30),
            'dm_enabled' => ($get('dm_enabled', '1')) === '1',
            'dm_daily_limit' => (int) ($get('dm_daily_limit', '100') ?: 100),
            'dm_max_length' => (int) ($get('dm_max_length', '2000') ?: 2000),
            'notif_retention_days' => (int) ($get('notif_retention_days', '90') ?: 90),
            // Contact
            'contact_recipient_email' => $get('contact_recipient_email', ''),
            ...collect(BusinessDetails::KEYS)->mapWithKeys(fn ($key) => [$key => $get($key, '')])->all(),
            // Captcha
            'captcha_provider' => $get('captcha_provider', 'none'),
            'captcha_turnstile_site_key' => $get('captcha_turnstile_site_key', ''),
            'captcha_turnstile_secret_key_set' => filled($get('captcha_turnstile_secret_key')),
            'captcha_hcaptcha_site_key' => $get('captcha_hcaptcha_site_key', ''),
            'captcha_hcaptcha_secret_key_set' => filled($get('captcha_hcaptcha_secret_key')),
            'captcha_recaptcha_v2_site_key' => $get('captcha_recaptcha_v2_site_key', ''),
            'captcha_recaptcha_v2_secret_key_set' => filled($get('captcha_recaptcha_v2_secret_key')),
            'captcha_recaptcha_v3_site_key' => $get('captcha_recaptcha_v3_site_key', ''),
            'captcha_recaptcha_v3_secret_key_set' => filled($get('captcha_recaptcha_v3_secret_key')),
            'announcement_banner_enabled' => ($get('announcement_banner_enabled', '0')) === '1',
            'announcement_banner_text' => (string) ($get('announcement_banner_text', '')),
            'announcement_banner_type' => (string) ($get('announcement_banner_type', 'info')),
            'announcement_banner_link' => (string) ($get('announcement_banner_link', '')),
            // Branding
            'branding_logo' => (string) ($get('branding_logo', '') ?? ''),
            'branding_logo_dark' => (string) ($get('branding_logo_dark', '') ?? ''),
            'branding_favicon' => (string) ($get('branding_favicon', '') ?? ''),
            // Analytics
            'analytics_provider' => (string) ($get('analytics_provider', 'none') ?? 'none'),
            'analytics_site_id' => (string) ($get('analytics_site_id', '') ?? ''),
            'analytics_script_url' => (string) ($get('analytics_script_url', '') ?? ''),
        ];
    }

    public function update(UpdateSettingsRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $before = $this->settings->all();
        $legalBefore = BusinessDetails::placeholders();

        $this->settings->setMany([
            'app_name' => $data['app_name'],
            'app_url' => $data['app_url'],
            'default_locale' => $data['default_locale'],
            'timezone' => $data['timezone'],
            'maintenance_mode' => $data['maintenance_mode'] ? '1' : '0',
            'active_theme' => $data['active_theme'] ?? 'default',
            'seo_site_title' => $data['seo_site_title'] ?? '',
            'seo_meta_description' => $data['seo_meta_description'] ?? '',
            'seo_og_image' => $data['seo_og_image'] ?? '',
            'social_discord' => $data['social_discord'] ?? '',
            'social_steam' => $data['social_steam'] ?? '',
            'social_twitter' => $data['social_twitter'] ?? '',
            'social_youtube' => $data['social_youtube'] ?? '',
            'registration_enabled' => ($data['registration_enabled'] ?? false) ? '1' : '0',
            'email_verification_required' => ($data['email_verification_required'] ?? false) ? '1' : '0',
            'default_user_role' => $data['default_user_role'] ?? 'member',
            'oauth_enabled' => ($data['oauth_enabled'] ?? false) ? '1' : '0',
            'oauth_discord_enabled' => ($data['oauth_discord_enabled'] ?? false) ? '1' : '0',
            'oauth_discord_client_id' => $data['oauth_discord_client_id'] ?? '',
            'oauth_discord_client_secret' => $data['oauth_discord_client_secret'] ?? '',
            'oauth_steam_enabled' => ($data['oauth_steam_enabled'] ?? false) ? '1' : '0',
            'oauth_steam_client_secret' => $data['oauth_steam_client_secret'] ?? '',
            'oauth_google_enabled' => ($data['oauth_google_enabled'] ?? false) ? '1' : '0',
            'oauth_google_client_id' => $data['oauth_google_client_id'] ?? '',
            'oauth_google_client_secret' => $data['oauth_google_client_secret'] ?? '',
            'password_min_length' => (string) ($data['password_min_length'] ?? 8),
            'password_require_mixed' => ($data['password_require_mixed'] ?? false) ? '1' : '0',
            'password_require_numbers' => ($data['password_require_numbers'] ?? true) ? '1' : '0',
            'security.require_2fa_for_admins' => ($data['require_2fa_for_admins'] ?? true) ? '1' : '0',
            'security.require_2fa_grace_days' => (string) ($data['require_2fa_grace_days'] ?? 3),
            'localization.default_locale' => $data['loc_default_locale'] ?? 'en',
            'localization.fallback_locale' => $data['loc_fallback_locale'] ?? 'en',
            'localization.supported_locales' => $data['loc_supported_locales'] ?? 'en,bg',
            'localization.public_switcher_enabled' => ($data['loc_public_switcher'] ?? true) ? '1' : '0',
            'localization.admin_switcher_enabled' => ($data['loc_admin_switcher'] ?? true) ? '1' : '0',
            'avatar_enabled' => ($data['avatar_enabled'] ?? true) ? '1' : '0',
            'avatar_max_kb' => (string) ($data['avatar_max_kb'] ?? 2048),
            'banner_enabled' => ($data['banner_enabled'] ?? true) ? '1' : '0',
            'banner_max_kb' => (string) ($data['banner_max_kb'] ?? 4096),
            'username_change_cooldown_days' => (string) ($data['username_change_cooldown_days'] ?? 30),
            'dm_enabled' => ($data['dm_enabled'] ?? true) ? '1' : '0',
            'dm_daily_limit' => (string) ($data['dm_daily_limit'] ?? 100),
            'dm_max_length' => (string) ($data['dm_max_length'] ?? 2000),
            'notif_retention_days' => (string) ($data['notif_retention_days'] ?? 90),
            // Contact
            'contact_recipient_email' => $data['contact_recipient_email'] ?? '',
            ...collect(BusinessDetails::KEYS)->mapWithKeys(fn ($key) => [$key => trim((string) ($data[$key] ?? ''))])->all(),
            // Captcha
            'captcha_provider' => $data['captcha_provider'] ?? 'none',
            'captcha_turnstile_site_key' => $data['captcha_turnstile_site_key'] ?? '',
            'captcha_turnstile_secret_key' => $data['captcha_turnstile_secret_key'] ?? '',
            'captcha_hcaptcha_site_key' => $data['captcha_hcaptcha_site_key'] ?? '',
            'captcha_hcaptcha_secret_key' => $data['captcha_hcaptcha_secret_key'] ?? '',
            'captcha_recaptcha_v2_site_key' => $data['captcha_recaptcha_v2_site_key'] ?? '',
            'captcha_recaptcha_v2_secret_key' => $data['captcha_recaptcha_v2_secret_key'] ?? '',
            'captcha_recaptcha_v3_site_key' => $data['captcha_recaptcha_v3_site_key'] ?? '',
            'captcha_recaptcha_v3_secret_key' => $data['captcha_recaptcha_v3_secret_key'] ?? '',
            'branding_logo' => $data['branding_logo'] ?? '',
            'branding_logo_dark' => $data['branding_logo_dark'] ?? '',
            'branding_favicon' => $data['branding_favicon'] ?? '',
            'analytics_provider' => $data['analytics_provider'] ?? 'none',
            'analytics_site_id' => $data['analytics_site_id'] ?? '',
            'analytics_script_url' => $data['analytics_script_url'] ?? '',
        ]);

        // The settings page has no banner fields; a save from it must not
        // switch off a banner that was set elsewhere.
        if (array_key_exists('announcement_banner_enabled', $data)) {
            $this->settings->setMany([
                'announcement_banner_enabled' => $data['announcement_banner_enabled'] ? '1' : '0',
                'announcement_banner_text' => $data['announcement_banner_text'] ?? '',
                'announcement_banner_type' => $data['announcement_banner_type'] ?? 'info',
                'announcement_banner_link' => $data['announcement_banner_link'] ?? '',
            ]);
        }

        BusinessDetails::touchChangedPages($legalBefore);

        $changes = $this->diff($before, $this->settings->all());
        if ($changes !== []) {
            $this->activity->log('settings.updated', 'Updated platform settings: '.implode(', ', array_keys($changes)), null, ['changes' => $changes]);
        }

        // Back to the same page and tab (?tab=…) the admin saved from.
        return back(fallback: route('admin.settings.index'))->with('success', $changes === [] ? 'Nothing changed.' : 'Settings saved.');
    }

    /**
     * Stored values that differ between two snapshots. Secrets are recorded as
     * changed but never with their value, and cannot be reverted.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{from: mixed, to: mixed, masked: bool}>
     */
    private function diff(array $before, array $after): array
    {
        $changes = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            $from = $before[$key] ?? null;
            $to = $after[$key] ?? null;
            if ($from === $to) {
                continue;
            }
            $secret = $this->settings->isSecret($key);
            $changes[$key] = [
                'from' => $secret ? null : $from,
                'to' => $secret ? null : $to,
                'masked' => $secret,
            ];
        }

        return $changes;
    }

    /**
     * The last saves from this page, newest first, with what each changed.
     *
     * @return array<int, array<string, mixed>>
     */
    private function history(): array
    {
        return ActivityLog::with('causer')
            ->where('event', 'settings.updated')
            ->latest('id')
            ->limit(15)
            ->get()
            ->filter(fn (ActivityLog $log) => is_array($log->properties['changes'] ?? null))
            ->map(fn (ActivityLog $log) => [
                'id' => $log->id,
                'by' => $log->causer?->getAttribute('username') ?? $log->causer?->getAttribute('name') ?? 'System',
                'at' => $log->created_at?->toIso8601String(),
                // The activity log redacts secret keys to "[redacted]" on its own;
                // those come back as masked changes.
                'changes' => collect(is_array($log->properties['changes'] ?? null) ? $log->properties['changes'] : [])
                    ->map(fn ($c) => is_array($c) && isset($c['masked'])
                        ? $c
                        : ['from' => null, 'to' => null, 'masked' => true])
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * Loads a file from Backup → Export settings (another install, or this one
     * before a big change). Secrets and anything that looks like one are never
     * taken from a file; the import is recorded so it can be reverted.
     */
    public function import(Request $request): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:512', 'mimetypes:application/json,text/plain']]);

        $payload = json_decode((string) file_get_contents($request->file('file')->getRealPath()), true);
        if (! is_array($payload) || ($payload['type'] ?? null) !== 'settings' || ! is_array($payload['data'] ?? null)) {
            return back()->with('error', 'That is not a settings export from HybridCore.');
        }

        $values = [];
        $skipped = 0;
        foreach ($payload['data'] as $key => $value) {
            $sensitive = collect(BackupController::SENSITIVE_SETTING_PATTERNS)->contains(fn (string $p) => str_contains(strtolower((string) $key), $p));
            $valid = is_string($key) && preg_match('/^[a-z0-9_.:-]{1,100}$/', $key) === 1
                && (is_scalar($value) || $value === null) && strlen((string) $value) <= 10000;

            if (! $valid || $sensitive || $this->settings->isSecret((string) $key)) {
                $skipped++;

                continue;
            }
            $values[$key] = (string) $value;
        }

        $before = $this->settings->all();
        $legalBefore = BusinessDetails::placeholders();
        $this->settings->setMany($values);
        BusinessDetails::touchChangedPages($legalBefore);
        $changes = $this->diff($before, $this->settings->all());

        if ($changes !== []) {
            $this->activity->log('settings.updated', 'Imported settings: '.implode(', ', array_keys($changes)), null, ['changes' => $changes, 'imported' => true]);
        }

        $message = count($changes).' setting(s) changed by the import';

        return back()->with('success', $skipped > 0 ? "{$message}; {$skipped} skipped (secrets or invalid)." : "{$message}.");
    }

    /** Puts back the values one save replaced. Secrets are left as they are. */
    public function revert(ActivityLog $log): RedirectResponse
    {
        abort_unless($log->event === 'settings.updated' && is_array($log->properties['changes'] ?? null), 404);

        $restored = [];
        $legalBefore = BusinessDetails::placeholders();
        foreach ($log->properties['changes'] as $key => $change) {
            if (! is_string($key) || ! is_array($change) || ($change['masked'] ?? true)) {
                continue;
            }
            if ($change['from'] === null) {
                $this->settings->forget($key);
            } else {
                $this->settings->setMany([$key => $change['from']]);
            }
            $restored[] = $key;
        }
        BusinessDetails::touchChangedPages($legalBefore);

        $this->activity->log('settings.reverted', 'Reverted settings: '.implode(', ', $restored), null, ['reverted_log' => $log->id]);

        return back()->with('success', $restored === [] ? 'Nothing to revert.' : 'Reverted '.count($restored).' setting(s).');
    }

    public function testEmail(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $to = $request->input('email');

        try {
            Mail::to($to)->send(new TestMailMail($to));
        } catch (\Throwable $e) {
            return back()->with('error', 'Mail failed: '.$e->getMessage());
        }

        return back()->with('success', 'Test email sent to '.$to);
    }
}
