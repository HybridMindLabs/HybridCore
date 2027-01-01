<?php

namespace Tests\Feature;

use App\Models\LegalPage;
use App\Services\SettingsService;
use App\Support\BusinessDetails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LegalAnalyticsPlaceholdersTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_swaps_only_the_default_analytics_lines(): void
    {
        LegalPage::query()->delete();
        LegalPage::create(['slug' => 'cookies', 'title' => 'Cookies', 'is_system' => true, 'sort_order' => 1, 'content' => implode("\n", [
            'Site only uses cookies the site needs to work. We do not use advertising or tracking cookies, so we do not ask for cookie consent.',
            '| `remember_web_…` | Keeps you signed in | Up to 400 days, or until you sign out |',
            '',
        ])]);
        LegalPage::create(['slug' => 'privacy', 'title' => 'Privacy', 'is_system' => true, 'sort_order' => 2, 'content' => 'My own wording about statistics.']);

        (require database_path('migrations/2026_12_31_000001_add_analytics_placeholders_to_legal_pages.php'))->up();

        $cookies = (string) LegalPage::where('slug', 'cookies')->value('content');
        $this->assertStringContainsString('{analytics_summary}', $cookies);
        $this->assertStringContainsString("sign out |\n{analytics_cookies}", $cookies);
        $this->assertSame('My own wording about statistics.', LegalPage::where('slug', 'privacy')->value('content'));
    }

    public function test_pages_whose_filled_text_changes_get_todays_date(): void
    {
        LegalPage::query()->delete();
        $cookies = LegalPage::create(['slug' => 'cookies', 'title' => 'Cookies', 'is_system' => true, 'sort_order' => 1,
            'content' => '{analytics_summary}', 'content_updated_at' => '2026-01-01']);
        $terms = LegalPage::create(['slug' => 'terms', 'title' => 'Terms', 'is_system' => true, 'sort_order' => 2,
            'content' => 'Run by {business_name}.', 'content_updated_at' => '2026-01-01']);

        $before = BusinessDetails::placeholders();
        app(SettingsService::class)->setMany(['analytics_provider' => 'google', 'analytics_site_id' => 'G-ABC123XYZ']);
        BusinessDetails::touchChangedPages($before);

        $this->assertSame(now()->format('Y-m-d'), $cookies->fresh()->content_updated_at->format('Y-m-d'));
        $this->assertSame('2026-01-01', $terms->fresh()->content_updated_at->format('Y-m-d'));
    }
}
