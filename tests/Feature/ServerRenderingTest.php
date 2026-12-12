<?php

namespace Tests\Feature;

use App\Jobs\RebuildAssetsJob;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Mockery;
use Tests\TestCase;

class ServerRenderingTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_pages_are_rendered_on_the_server_and_the_panel_is_not(): void
    {
        config(['app.installed' => true, 'inertia.ssr.enabled' => true, 'inertia.ssr.ensure_bundle_exists' => false]);
        Http::fake(['*/render' => Http::response(['head' => [], 'body' => '<div id="app">rendered</div>'])]);

        $this->get('/admin/login')->assertOk();
        $this->actingAs(User::factory()->create(['is_admin' => true]))->get('/admin/users');
        Http::assertNothingSent();

        $this->get('/')->assertOk();
        Http::assertSentCount(1);
    }

    public function test_a_rebuild_stops_the_renderer_that_holds_the_old_bundle(): void
    {
        config(['inertia.ssr.enabled' => true]);
        Process::fake();
        File::partialMock()->shouldReceive('isDirectory', 'copyDirectory', 'deleteDirectory', 'ensureDirectoryExists')->andReturnFalse();

        $kernel = Mockery::mock(Kernel::class);
        $kernel->shouldReceive('call')->once()->with('inertia:stop-ssr', ['--graceful' => true])->andReturn(0);
        Artisan::swap($kernel);

        (new RebuildAssetsJob)->handle();
    }
}
