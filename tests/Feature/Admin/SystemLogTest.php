<?php

namespace Tests\Feature\Admin;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Diagnostics\LogReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SystemLogTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        file_put_contents(storage_path('installed.lock'), 'installed');

        // Never the real storage/logs: these tests clear files.
        $this->directory = storage_path('framework/testing/logs-'.uniqid());
        File::ensureDirectoryExists($this->directory);
        $this->app->instance(LogReader::class, new LogReader($this->directory));

        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        @unlink(storage_path('installed.lock'));

        parent::tearDown();
    }

    private function write(string $content, string $file = 'laravel.log'): void
    {
        file_put_contents($this->directory.'/'.$file, $content);
    }

    private function exceptionEntry(string $time, int $id, string $reference = 'ABCD1234'): string
    {
        $base = base_path();

        return <<<LOG
        [{$time}] production.ERROR: No order {$id} at checkout {"userId":7,"error_id":"{$reference}","exception":"[object] (RuntimeException(code: 0): No order {$id} at checkout at {$base}/vendor/laravel/framework/src/Model.php:12)
        [stacktrace]
        #0 {$base}/vendor/laravel/framework/src/Builder.php(90): Illuminate\\\\Database\\\\Builder->find({$id})
        #1 {$base}/extensions/hybridcore/shop/src/Cart.php(41): Hybridcore\\\\Shop\\\\Cart->load()
        #2 {main}
        "} 

        LOG;
    }

    public function test_it_reads_an_exception_as_one_entry_with_its_origin(): void
    {
        $this->write($this->exceptionEntry('2026-12-01 10:00:00', 15));

        $entries = app(LogReader::class)->read('laravel.log')['entries'];

        $this->assertCount(1, $entries);
        $this->assertSame('No order 15 at checkout', $entries[0]['message']);
        $this->assertSame('RuntimeException', $entries[0]['exception']);
        $this->assertSame('extensions/hybridcore/shop/src/Cart.php:41', $entries[0]['where']);
        $this->assertSame('hybridcore/shop', $entries[0]['extension']);
        $this->assertSame('ABCD1234', $entries[0]['reference']);
        $this->assertCount(3, $entries[0]['trace']);
    }

    public function test_repeats_of_one_problem_are_grouped(): void
    {
        $this->write(
            $this->exceptionEntry('2026-12-01 10:00:00', 15, 'AAAA1111')
            .$this->exceptionEntry('2026-12-01 11:00:00', 982, 'BBBB2222')
            ."[2026-12-01 12:00:00] production.WARNING: Disk is slow\n"
        );

        $this->get(route('admin.system-logs.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/SystemLogs/Index')
            ->has('entries.data', 2)
            ->where('entries.data.0.message', 'Disk is slow')
            ->where('entries.data.1.count', 2)
            ->where('entries.data.1.reference', 'BBBB2222')
            ->where('counts', ['warning' => 1, 'error' => 1]));

        $this->get(route('admin.system-logs.index', ['group' => 0, 'level' => 'error']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('entries.data', 2));
    }

    public function test_an_error_code_from_an_error_page_finds_its_entry(): void
    {
        $this->write($this->exceptionEntry('2026-12-01 10:00:00', 15, 'AAAA1111')."[2026-12-01 12:00:00] production.ERROR: Other\n");

        $this->get(route('admin.system-logs.index', ['search' => 'aaaa1111']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('entries.data', 1)
                ->where('entries.data.0.reference', 'AAAA1111'));
    }

    public function test_the_last_day_is_counted_by_hour(): void
    {
        $this->travelTo('2026-12-02 12:30:00');
        $this->write("[2026-12-01 11:00:00] production.ERROR: Too old\n[2026-12-02 12:10:00] production.ERROR: Now\n[2026-12-02 11:59:00] production.WARNING: Earlier\n");

        $this->get(route('admin.system-logs.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('activity', 24)
            ->where('activity.23.errors', 1)
            ->where('activity.22.warnings', 1)
            ->where('activity.0.errors', 0));

        $this->assertSame(1, app(LogReader::class)->errorsSince(now()->subDay()));
    }

    public function test_only_log_files_can_be_read_or_cleared(): void
    {
        $this->write("[2026-12-01 12:00:00] production.ERROR: Keep me\n");
        file_put_contents(dirname($this->directory).'/secret.log', 'secret');

        foreach (['../secret.log', '/etc/passwd', '../../../.env'] as $file) {
            $this->get(route('admin.system-logs.download', ['file' => $file]))->assertNotFound();
            $this->post(route('admin.system-logs.clear'), ['file' => $file])->assertNotFound();
        }

        $this->assertSame('secret', file_get_contents(dirname($this->directory).'/secret.log'));
        unlink(dirname($this->directory).'/secret.log');
    }

    public function test_only_the_chosen_file_is_cleared_and_it_is_recorded(): void
    {
        $this->write("[2026-12-01 12:00:00] production.ERROR: Keep me\n");
        $this->write("[2026-12-01 12:00:00] production.ERROR: Remove me\n", 'worker.log');

        $this->post(route('admin.system-logs.clear'), ['file' => 'worker.log'])->assertRedirect();

        $this->assertSame('', file_get_contents($this->directory.'/worker.log'));
        $this->assertStringContainsString('Keep me', (string) file_get_contents($this->directory.'/laravel.log'));
        $this->assertDatabaseHas((new ActivityLog)->getTable(), ['event' => 'system.log-cleared']);
    }

    public function test_viewing_logs_does_not_allow_clearing_them(): void
    {
        $this->write("[2026-12-01 12:00:00] production.ERROR: Keep me\n");
        $route = app('router')->getRoutes()->getByName('admin.system-logs.clear');

        $this->assertContains('perm:system.manage', $route->gatherMiddleware());
        $this->assertNotContains('perm:system.view', $route->gatherMiddleware());
    }

    public function test_a_large_file_is_read_from_the_end(): void
    {
        $this->write(str_repeat('[2026-12-01 12:00:00] production.INFO: '.str_repeat('x', 1000)."\n", 6000)."[2026-12-01 13:00:00] production.ERROR: Newest\n");

        $result = app(LogReader::class)->read('laravel.log');

        $this->assertTrue($result['truncated']);
        $this->assertSame('Newest', $result['entries'][0]['message']);
        $this->assertLessThan(6000, count($result['entries']));
    }
}
