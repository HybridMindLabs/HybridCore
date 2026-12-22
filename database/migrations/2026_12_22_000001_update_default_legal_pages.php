<?php

use App\Models\LegalPage;
use Database\Seeders\LegalPageSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Sites still showing the old default Terms, Privacy and Cookie texts get the
 * new ones, which match what the site actually collects. A text the owner has
 * edited is left alone. The Refund Policy is added where it is missing.
 */
return new class extends Migration
{
    /** md5 of each old default text, as the installer seeded it. */
    private const OLD_DEFAULTS = [
        'terms' => 'bae9ec1c09b8e2fb9509a56b45feb0ff',
        'privacy' => '6ba821e3d6dc290b62a44323c361a702',
        'cookies' => 'c58acfaa397a2b34946535cdf77d3c15',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('legal_pages')) {
            return;
        }

        $seeder = new LegalPageSeeder;

        foreach (self::OLD_DEFAULTS as $slug => $hash) {
            $page = LegalPage::where('slug', $slug)->first();

            if ($page !== null && md5((string) $page->content) === $hash) {
                $page->update(['content' => $seeder->{$slug}(), 'content_updated_at' => now()->format('Y-m-d')]);
            }
        }

        if (! LegalPage::where('slug', 'refunds')->exists()) {
            LegalPage::create([
                'slug' => 'refunds',
                'title' => 'Refund Policy',
                'content' => $seeder->refunds(),
                'content_updated_at' => now()->format('Y-m-d'),
                'is_system' => true,
                'sort_order' => (int) LegalPage::max('sort_order') + 1,
            ]);
        }
    }

    public function down(): void
    {
        // The new texts stay: putting the old, inaccurate ones back helps no one.
    }
};
