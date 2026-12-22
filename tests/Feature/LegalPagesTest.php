<?php

namespace Tests\Feature;

use App\Models\LegalPage;
use App\Services\SettingsService;
use Database\Seeders\LegalPageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class LegalPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.installed' => true]);
        $this->seed(LegalPageSeeder::class);
    }

    public function test_the_business_details_from_settings_fill_the_legal_pages(): void
    {
        app(SettingsService::class)->set('business_name', 'Example Ltd');
        app(SettingsService::class)->set('business_address', "1 Main St\nSofia");

        $this->get('/legal/refunds')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('content', fn (string $html) => str_contains($html, 'Example Ltd')
                && str_contains($html, '1 Main St, Sofia')
                && str_contains($html, '(not provided yet)')
                && ! str_contains($html, '{business_')));
    }

    public function test_every_default_page_has_no_unfilled_placeholder(): void
    {
        foreach (LegalPage::pluck('slug') as $slug) {
            $this->get('/legal/'.$slug)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->where('content', fn (string $html) => ! preg_match('/\{[a-z_]+\}/', $html)));
        }
    }

    public function test_an_untouched_old_default_text_is_replaced_and_an_edited_one_is_kept(): void
    {
        $seeder = new LegalPageSeeder;
        LegalPage::where('slug', 'privacy')->update(['content' => 'Our own privacy text.']);
        LegalPage::where('slug', 'refunds')->delete();

        $migration = require database_path('migrations/2026_12_22_000001_update_default_legal_pages.php');
        $migration->up();

        $this->assertSame('Our own privacy text.', LegalPage::where('slug', 'privacy')->value('content'));
        $this->assertSame($seeder->refunds(), LegalPage::where('slug', 'refunds')->value('content'));
    }
}
