<?php

namespace App\Http\Requests\Admin;

use App\Support\Analytics;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'app_name' => ['required', 'string', 'max:255'],
            'app_url' => ['required', 'url:http,https', 'max:255'],
            'default_locale' => ['required', 'string', 'max:10'],
            'timezone' => ['required', 'string', 'timezone'],
            'maintenance_mode' => ['boolean'],
            'active_theme' => ['nullable', 'string', 'max:255'],
            'seo_site_title' => ['nullable', 'string', 'max:255'],
            'seo_meta_description' => ['nullable', 'string', 'max:500'],
            'seo_og_image' => ['nullable', 'string', 'max:255'],
            'social_discord' => ['nullable', 'url:http,https', 'max:255'],
            'social_steam' => ['nullable', 'url:http,https', 'max:255'],
            'social_twitter' => ['nullable', 'url:http,https', 'max:255'],
            'social_youtube' => ['nullable', 'url:http,https', 'max:255'],
            'registration_enabled' => ['boolean'],
            'email_verification_required' => ['boolean'],
            'default_user_role' => ['nullable', 'string', 'max:100'],
            'oauth_enabled' => ['boolean'],
            'oauth_discord_enabled' => ['boolean'],
            'oauth_discord_client_id' => ['nullable', 'string', 'max:255'],
            'oauth_discord_client_secret' => ['nullable', 'string', 'max:255'],
            'oauth_steam_enabled' => ['boolean'],
            'oauth_steam_client_secret' => ['nullable', 'string', 'max:255'],
            'oauth_google_enabled' => ['boolean'],
            'oauth_google_client_id' => ['nullable', 'string', 'max:255'],
            'oauth_google_client_secret' => ['nullable', 'string', 'max:255'],
            'password_min_length' => ['nullable', 'integer', 'min:8', 'max:128'],
            'password_require_mixed' => ['boolean'],
            'password_require_numbers' => ['boolean'],
            'require_2fa_for_admins' => ['boolean'],
            'require_2fa_grace_days' => ['nullable', 'integer', 'min:0', 'max:90'],
            'loc_default_locale' => ['nullable', 'string', 'max:10', 'regex:/^[a-z]{2}(-[A-Za-z]{2,4})?$/'],
            'loc_fallback_locale' => ['nullable', 'string', 'max:10', 'regex:/^[a-z]{2}(-[A-Za-z]{2,4})?$/'],
            'loc_supported_locales' => ['nullable', 'string', 'max:255', 'regex:/^[a-z]{2}(\s*,\s*[a-z]{2})*$/'],
            'loc_public_switcher' => ['boolean'],
            'loc_admin_switcher' => ['boolean'],
            'avatar_enabled' => ['boolean'],
            'avatar_max_kb' => ['nullable', 'integer', 'min:128', 'max:10240'],
            'banner_enabled' => ['boolean'],
            'banner_max_kb' => ['nullable', 'integer', 'min:512', 'max:20480'],
            'username_change_cooldown_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'dm_enabled' => ['boolean'],
            'dm_daily_limit' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'dm_max_length' => ['nullable', 'integer', 'min:100', 'max:10000'],
            'notif_retention_days' => ['nullable', 'integer', 'min:7', 'max:365'],
            // Contact
            'contact_recipient_email' => ['nullable', 'email', 'max:255'],
            // Who runs the site, shown on the legal pages and invoices
            'business_name' => ['nullable', 'string', 'max:255'],
            'business_address' => ['nullable', 'string', 'max:500'],
            'business_registration' => ['nullable', 'string', 'max:100'],
            'business_vat' => ['nullable', 'string', 'max:100'],
            'business_email' => ['nullable', 'email', 'max:255'],
            'business_phone' => ['nullable', 'string', 'max:50'],
            // Captcha
            'captcha_provider' => ['nullable', 'string', 'in:none,turnstile,hcaptcha,recaptcha_v2,recaptcha_v3'],
            'captcha_turnstile_site_key' => ['nullable', 'string', 'max:255'],
            'captcha_turnstile_secret_key' => ['nullable', 'string', 'max:255'],
            'captcha_hcaptcha_site_key' => ['nullable', 'string', 'max:255'],
            'captcha_hcaptcha_secret_key' => ['nullable', 'string', 'max:255'],
            'captcha_recaptcha_v2_site_key' => ['nullable', 'string', 'max:255'],
            'captcha_recaptcha_v2_secret_key' => ['nullable', 'string', 'max:255'],
            'captcha_recaptcha_v3_site_key' => ['nullable', 'string', 'max:255'],
            'captcha_recaptcha_v3_secret_key' => ['nullable', 'string', 'max:255'],
            // Announcement banner
            'announcement_banner_enabled' => ['boolean'],
            'announcement_banner_text' => ['nullable', 'string', 'max:500'],
            'announcement_banner_type' => ['nullable', 'string', 'in:info,warning,danger,success'],
            'announcement_banner_link' => ['nullable', 'string', 'max:255', 'regex:#^(https?://|/)#i'],
            // Images from the media library or another https host; nothing
            // that could run script (javascript:, data:) in an <img> or <link>.
            'branding_logo' => ['nullable', 'string', 'max:500', 'regex:#^(https://|/)#'],
            'branding_logo_dark' => ['nullable', 'string', 'max:500', 'regex:#^(https://|/)#'],
            'branding_favicon' => ['nullable', 'string', 'max:500', 'regex:#^(https://|/)#'],
            'analytics_provider' => ['nullable', Rule::in(Analytics::PROVIDERS)],
            'analytics_site_id' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._:-]*$/',
                Rule::when($this->input('analytics_provider') === 'google', ['required', 'regex:'.Analytics::GOOGLE_ID_PATTERN])],
            'analytics_script_url' => ['nullable', 'url:https', 'max:500'],
        ];
    }
}
