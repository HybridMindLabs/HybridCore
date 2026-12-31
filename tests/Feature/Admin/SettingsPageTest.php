<?php

namespace Tests\Feature\Admin;

use App\Models\ActivityLog;
use App\Models\Server;
use App\Models\ServerPlayer;
use App\Models\ServerSnapshot;
use App\Models\User;
use App\Services\SettingsService;
use App\Support\Analytics;
use App\Support\BusinessDetails;
use Database\Seeders\LegalPageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SettingsPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        file_put_contents(storage_path('installed.lock'), 'installed');
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('installed.lock'));
        parent::tearDown();
    }

    /** @param array<string, mixed> $overrides */
    private function save(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->admin)->put(route('admin.settings.update'), [
            'app_name' => 'HybridCore', 'app_url' => 'https://example.com', 'default_locale' => 'en',
            'timezone' => 'UTC', 'maintenance_mode' => false,
            ...$overrides,
        ]);
    }

    public function test_the_page_sends_defaults_history_and_the_extension_directory(): void
    {
        $this->actingAs($this->admin)->get(route('admin.settings.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('defaults.registration_enabled', true)
                ->where('defaults.password_min_length', 8)
                ->has('history')
                ->has('extensionSettings')
                ->has('disabledExtensions'));
    }

    public function test_a_save_is_recorded_with_what_changed_and_can_be_reverted(): void
    {
        $this->save(['app_name' => 'Before']);
        $this->save(['app_name' => 'After', 'seo_site_title' => 'Titled']);

        $log = ActivityLog::where('event', 'settings.updated')->latest('id')->first();
        $this->assertSame(['from' => 'Before', 'to' => 'After', 'masked' => false], $log->properties['changes']['app_name']);
        $this->assertArrayHasKey('seo_site_title', $log->properties['changes']);

        $this->actingAs($this->admin)->post(route('admin.settings.revert', $log))->assertSessionHas('success');

        $settings = app(SettingsService::class);
        $this->assertSame('Before', $settings->get('app_name'));
        // A key the save created goes away again, so its default applies.
        $this->assertSame('', (string) $settings->get('seo_site_title', ''));
    }

    public function test_secrets_are_logged_as_changed_but_never_with_their_value(): void
    {
        $this->save(['captcha_turnstile_secret_key' => 'super-secret-value']);

        $log = ActivityLog::where('event', 'settings.updated')->latest('id')->first();
        $this->assertArrayHasKey('captcha_turnstile_secret_key', $log->properties['changes']);
        $this->assertStringNotContainsString('super-secret-value', json_encode($log->properties));

        // The page shows it as a masked change, and a revert leaves the secret alone.
        $this->actingAs($this->admin)->get(route('admin.settings.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('history.0.changes.captcha_turnstile_secret_key.masked', true));
        $this->actingAs($this->admin)->post(route('admin.settings.revert', $log));
        $this->assertSame('super-secret-value', app(SettingsService::class)->get('captcha_turnstile_secret_key'));
    }

    public function test_a_save_that_changes_nothing_is_not_logged(): void
    {
        $this->save();
        $count = ActivityLog::where('event', 'settings.updated')->count();
        $this->save()->assertSessionHas('success', 'Nothing changed.');
        $this->assertSame($count, ActivityLog::where('event', 'settings.updated')->count());
    }

    public function test_import_takes_plain_settings_and_never_secrets(): void
    {
        $file = UploadedFile::fake()->createWithContent('settings.json', json_encode([
            'type' => 'settings',
            'data' => ['app_name' => 'Imported', 'oauth_google_client_secret' => 'stolen', 'bad key!' => 'x'],
        ]));

        $this->actingAs($this->admin)->post(route('admin.settings.import'), ['file' => $file])->assertSessionHas('success');

        $settings = app(SettingsService::class);
        $this->assertSame('Imported', $settings->get('app_name'));
        $this->assertNull($settings->get('oauth_google_client_secret'));
        $this->assertTrue(ActivityLog::where('event', 'settings.updated')->get()->contains(fn ($l) => $l->properties['imported'] ?? false));
    }

    public function test_import_refuses_a_file_that_is_not_a_settings_export(): void
    {
        $file = UploadedFile::fake()->createWithContent('other.json', json_encode(['type' => 'themes', 'data' => []]));

        $this->actingAs($this->admin)->post(route('admin.settings.import'), ['file' => $file])->assertSessionHas('error');
    }

    public function test_branding_urls_must_be_https_or_local_paths(): void
    {
        $this->save(['branding_logo' => 'javascript:alert(1)'])->assertSessionHasErrors('branding_logo');
        $this->save(['branding_logo' => '/storage/media/logo.webp', 'branding_favicon' => 'https://cdn.example.com/icon.png'])
            ->assertSessionHasNoErrors();

        $this->get('/')->assertSee('https://cdn.example.com/icon.png', false);
    }

    public function test_analytics_script_runs_on_public_pages_only_and_is_allowed_by_csp(): void
    {
        $this->save(['analytics_provider' => 'plausible', 'analytics_site_id' => 'example.com'])->assertSessionHasNoErrors();

        $public = $this->get('/');
        $public->assertSee('data-domain="example.com"', false);
        $this->assertStringContainsString('https://plausible.io', (string) $public->headers->get('Content-Security-Policy'));

        $this->assertNull(Analytics::script(request()->create('/admin/settings')));
        $this->save(['analytics_provider' => 'plausible', 'analytics_site_id' => 'bad id <x>'])->assertSessionHasErrors('analytics_site_id');
    }

    public function test_google_analytics_waits_for_consent_and_updates_the_legal_texts(): void
    {
        $this->save(['analytics_provider' => 'google', 'analytics_site_id' => 'UA-1234'])->assertSessionHasErrors('analytics_site_id');
        $this->save(['analytics_provider' => 'google', 'analytics_site_id' => 'G-ABC123XYZ'])->assertSessionHasNoErrors();

        $public = $this->get('/');
        $public->assertSee("gtag('consent', 'default'", false)
            ->assertSee('"G-ABC123XYZ"', false)
            // gtag.js is only injected by the inline loader after consent, never as a tag.
            ->assertDontSee('src="https://www.googletagmanager.com', false)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('cookieConsent', true));
        $csp = (string) $public->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('https://*.googletagmanager.com', $csp);
        $this->assertStringContainsString('https://*.google-analytics.com', $csp);

        $this->assertNull(Analytics::googleId(request()->create('/admin/settings')));

        $seeder = new LegalPageSeeder;
        $this->assertStringContainsString('`_ga`', BusinessDetails::fill($seeder->cookies()));
        $this->assertStringContainsString('Google Analytics', BusinessDetails::fill($seeder->privacy()));

        $this->save(['analytics_provider' => 'none']);
        $cookies = BusinessDetails::fill($seeder->cookies());
        $this->assertStringNotContainsString('_ga', $cookies);
        $this->assertStringContainsString('we do not ask for cookie consent', $cookies);
        $this->assertStringNotContainsString('{analytics_', $cookies.BusinessDetails::fill($seeder->privacy()));
    }

    public function test_old_notifications_are_pruned_by_the_retention_setting(): void
    {
        app(SettingsService::class)->set('notif_retention_days', '30');
        // [age in days, read?] => kept?
        $cases = [[40, true, false], [10, true, true], [40, false, true], [70, false, false]];
        foreach ($cases as [$days, $read, $kept]) {
            DB::table('notifications')->insert([
                'id' => "{$days}-".($read ? 'read' : 'unread'), 'type' => 'x', 'notifiable_type' => User::class,
                'notifiable_id' => $this->admin->id, 'data' => '{}', 'read_at' => $read ? now() : null,
                'created_at' => now()->subDays($days), 'updated_at' => now()->subDays($days),
            ]);
        }

        Artisan::call('schedule:test', ['--name' => 'prune-notifications']);

        $this->assertEqualsCanonicalizing(['10-read', '40-unread'], DB::table('notifications')->pluck('id')->all());
    }

    public function test_server_history_is_pruned_but_recent_player_lists_stay(): void
    {
        $server = Server::factory()->create();
        $snap = fn (int $hoursAgo) => ServerSnapshot::create([
            'server_id' => $server->id, 'is_online' => true, 'players_online' => 1, 'players_max' => 32,
            'recorded_at' => now()->subHours($hoursAgo),
        ]);
        $old = $snap(24 * 31);
        $weekOld = $snap(24 * 7);
        $fresh = $snap(1);
        foreach ([$old, $weekOld, $fresh] as $s) {
            ServerPlayer::insert(['snapshot_id' => $s->id, 'name' => 'p', 'score' => 0, 'duration' => 0]);
        }

        Artisan::call('schedule:test', ['--name' => 'prune-server-snapshots']);

        $this->assertEqualsCanonicalizing([$weekOld->id, $fresh->id], ServerSnapshot::pluck('id')->all());
        $this->assertSame([$fresh->id], ServerPlayer::pluck('snapshot_id')->all());
    }
}
