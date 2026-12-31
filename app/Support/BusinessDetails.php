<?php

namespace App\Support;

use App\Services\SettingsService;

/**
 * Who runs the site: the details the law asks a seller to show, kept in
 * Settings → Contact and filled into the legal pages as {business_name} etc.
 */
final class BusinessDetails
{
    public const KEYS = [
        'business_name', 'business_address', 'business_registration',
        'business_vat', 'business_email', 'business_phone',
    ];

    /** @return array<string, string> */
    public static function all(): array
    {
        $settings = app(SettingsService::class);
        $details = [];

        foreach (self::KEYS as $key) {
            $details[$key] = trim((string) $settings->get($key, ''));
        }

        $details['business_name'] = $details['business_name'] ?: $settings->appName();
        // Not the contact form recipient: that inbox may be private. Only an
        // address the owner typed here is published.

        return $details;
    }

    /** Fill the {placeholders} in a legal text. */
    public static function fill(string $text): string
    {
        $values = [
            ...self::all(),
            'site_name' => app(SettingsService::class)->appName(),
            'contact_url' => '/contact',
            'session_minutes' => (string) config('session.lifetime'),
        ];

        $pairs = [];
        foreach ($values as $key => $value) {
            // An empty detail shows as missing, so the owner notices it.
            $pairs['{'.$key.'}'] = $value === '' ? '(not provided yet)' : preg_replace('/\s*\R\s*/', ', ', $value);
        }

        return strtr($text, $pairs + Analytics::legalPlaceholders());
    }
}
