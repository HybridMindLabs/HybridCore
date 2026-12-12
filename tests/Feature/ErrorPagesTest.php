<?php

namespace Tests\Feature;

use App\Support\ErrorPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        @mkdir(storage_path(), 0755, true);
        file_put_contents(storage_path('installed.lock'), 'installed');
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('installed.lock'));

        parent::tearDown();
    }

    public function test_404_uses_custom_error_page(): void
    {
        $this->get('/this-page-definitely-does-not-exist')
            ->assertNotFound()
            ->assertSee('Page not found')
            ->assertSee('HybridCore');
    }

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('admin.login.store'), [
                'email' => 'attacker@example.com',
                'password' => 'wrong-password',
            ]);
        }

        $this->post(route('admin.login.store'), [
            'email' => 'attacker@example.com',
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }

    public function test_an_unknown_address_uses_the_visitors_language(): void
    {
        $this->get('/no/such/page', ['Accept-Language' => 'bg-BG,bg;q=0.9'])
            ->assertNotFound()
            ->assertSee('Страницата не е намерена')
            ->assertSee('lang="bg"', false);

        $this->get('/no/such/page', ['Accept-Language' => 'en'])->assertSee('Page not found');
    }

    public function test_the_requested_address_is_escaped(): void
    {
        $this->get('/no/%3Cscript%3Ealert(1)')->assertNotFound()->assertDontSee('<script>alert(1)', false);
    }

    public function test_go_back_only_links_to_this_site(): void
    {
        $this->get('/no/such/page', ['Referer' => url('/servers')])->assertSee('href="'.url('/servers').'"', false);
        $this->get('/no/such/page', ['Referer' => 'https://evil.example/'])->assertDontSee('evil.example');
    }

    public function test_a_server_error_shows_the_code_that_is_written_to_the_log(): void
    {
        config(['app.debug' => false, 'logging.default' => 'null']);
        Route::middleware('web')->get('/_test/broken', fn () => throw new RuntimeException('database password is hunter2'));

        $this->get('/_test/broken')
            ->assertStatus(500)
            ->assertSee('Something broke on our side')
            ->assertSee(ErrorPage::reference())
            ->assertDontSee('hunter2');
    }

    public function test_every_error_page_renders(): void
    {
        config(['app.debug' => false]);

        foreach ([400, 401, 403, 404, 405, 413, 419, 429, 500, 502, 503] as $status) {
            Route::middleware('web')->get("/_test/{$status}", fn () => abort($status));
            $this->get("/_test/{$status}")->assertStatus($status)->assertDontSee('errors.')->assertDontSee('javascript:', false);
        }
    }

    public function test_an_inertia_visit_gets_the_full_error_page(): void
    {
        $this->get('/no/such/page', ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', url('/no/such/page'));
    }

    public function test_a_failed_inertia_form_goes_back_with_a_message(): void
    {
        Route::middleware('web')->post('/_test/save', fn () => abort(403));

        $this->from('/servers')
            ->post('/_test/save', [], ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml'])
            ->assertStatus(303)
            ->assertRedirect('/servers')
            ->assertSessionHas('error', __('errors.403.toast'));
    }

    public function test_both_languages_have_the_same_texts(): void
    {
        $keys = fn (string $locale): array => array_keys(Arr::dot(require lang_path("{$locale}/errors.php")));

        $this->assertSame($keys('en'), $keys('bg'));
    }
}
