<?php

namespace Tests\Feature;

use App\Models\LegalPage;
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
}
