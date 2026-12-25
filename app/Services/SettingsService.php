<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SettingsService
{
    private const CACHE_KEY = 'hybridcore.settings';

    private const DEFAULTS = [
        'app_name' => null, // falls back to config('app.name')
        'app_url' => null, // falls back to config('app.url')
        'default_locale' => 'en',
        'timezone' => 'UTC',
        'maintenance_mode' => '0',
        'active_theme' => 'default',
        'backup_schedule' => 'off', // off|daily|weekly|monthly
        'backup_time' => '03:00',
        'backup_retention' => '7',
    ];

    /** @var array<string, mixed>|null Request-scoped memo (disabled in unit tests where raw Setting writes occur). */
    private ?array $loaded = null;

    /**
     * Keys whose values are encrypted at rest (OAuth client secrets, API
     * keys, etc). Decrypted transparently by get(), encrypted by set().
     */
    private const ENCRYPTED_KEYS = [
        'oauth_discord_client_secret',
        'oauth_steam_client_secret',
        'oauth_google_client_secret',
        'captcha_turnstile_secret_key',
        'captcha_hcaptcha_secret_key',
        'captcha_recaptcha_v2_secret_key',
        'captcha_recaptcha_v3_secret_key',
        'mail_password',
        'extensions_github_token',
    ];

    public function get(string $key, mixed $default = null): mixed
    {
        $all = $this->all();

        if (array_key_exists($key, $all)) {
            $value = $all[$key];

            if ($value !== null && in_array($key, self::ENCRYPTED_KEYS, true)) {
                return $this->decrypt((string) $value);
            }

            return $value;
        }

        return $default ?? (self::DEFAULTS[$key] ?? null);
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        $useMemo = ! app()->runningUnitTests();
        if ($useMemo && $this->loaded !== null) {
            return $this->loaded;
        }

        $values = Cache::remember(self::CACHE_KEY, 3600, function () {
            try {
                if (! Schema::hasTable('settings')) {
                    return [];
                }

                return Setting::all()->pluck('value', 'key')->toArray();
            } catch (\Throwable) {
                // Database unreachable/misconfigured (fresh install, outage):
                // fall back to defaults so pages — the installer above all —
                // can still render instead of dying on a settings read.
                return [];
            }
        });

        if ($useMemo) {
            $this->loaded = $values;
        }

        return $values;
    }

    public function set(string $key, mixed $value): void
    {
        $this->setMany([$key => $value]);
    }

    /** Removes a stored value, so reads fall back to the default again. */
    public function forget(string $key): void
    {
        Setting::where('key', $key)->delete();
        $this->loaded = null;
        Cache::forget(self::CACHE_KEY);
    }

    /** Stored encrypted; never shown, logged or reverted in clear. */
    public function isSecret(string $key): bool
    {
        return in_array($key, self::ENCRYPTED_KEYS, true);
    }

    /**
     * @param  array<string, mixed>  $values
     *
     * Blank values for encrypted keys are skipped — admins leave the field
     * empty to keep the currently stored secret instead of clearing it.
     */
    public function setMany(array $values): void
    {
        $prepared = [];

        foreach ($values as $key => $value) {
            if (in_array($key, self::ENCRYPTED_KEYS, true)) {
                if ($value === null || $value === '') {
                    continue;
                }

                $value = Crypt::encryptString((string) $value);
            }

            $prepared[(string) $key] = (string) $value;
        }

        if ($prepared !== []) {
            DB::transaction(static function () use ($prepared): void {
                foreach ($prepared as $key => $value) {
                    Setting::updateOrCreate(['key' => $key], ['value' => $value]);
                }
            });
        }

        $this->loaded = null;
        Cache::forget(self::CACHE_KEY);
    }

    public function appName(): string
    {
        return $this->get('app_name') ?? config('app.name', 'HybridCore');
    }

    private function decrypt(string $value): ?string
    {
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
