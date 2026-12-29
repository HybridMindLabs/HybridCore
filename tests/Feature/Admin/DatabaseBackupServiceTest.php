<?php

namespace Tests\Feature\Admin;

use App\Services\DatabaseBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\TestCase;

class DatabaseBackupServiceTest extends TestCase
{
    use RefreshDatabase;

    private ?string $file = null;

    protected function tearDown(): void
    {
        if ($this->file !== null) {
            @unlink(storage_path('app/backups/'.$this->file));
        }

        parent::tearDown();
    }

    public function test_backup_keeps_only_the_structure_of_telemetry_tables(): void
    {
        config(['hybridcore.mysqldump_path' => PHP_BINARY]);

        $commands = [];
        Process::fake(function (PendingProcess $process) use (&$commands) {
            $command = (array) $process->command;
            $commands[] = $command;

            if (in_array('--no-data', $command, true)) {
                return Process::result("CREATE TABLE `pulse_entries` (id int);\n");
            }

            $target = Str::after((string) collect($command)->first(fn ($arg) => str_starts_with($arg, '--result-file=')), '--result-file=');
            file_put_contents($target, "CREATE TABLE `users` (id int);\nINSERT INTO `users` VALUES (1);\n");

            return Process::result();
        });

        $result = app(DatabaseBackupService::class)->create();
        $this->file = $result['filename'] ?? null;

        $this->assertTrue($result['ok']);
        $this->assertCount(2, $commands);

        $database = config('database.connections.'.config('database.default').'.database');
        $this->assertContains("--ignore-table={$database}.pulse_entries", $commands[0]);
        $this->assertContains("--ignore-table={$database}.sessions", $commands[0]);
        $this->assertNotContains("--ignore-table={$database}.users", $commands[0]);
        $this->assertContains('pulse_entries', $commands[1]);

        $this->assertStringEndsWith('.sql.gz', (string) $this->file);
        $this->assertFileDoesNotExist(storage_path('app/backups/'.substr((string) $this->file, 0, -3)));
        $dump = (string) gzdecode((string) file_get_contents(storage_path('app/backups/'.$this->file)));
        $this->assertStringContainsString('INSERT INTO `users`', $dump);
        $this->assertStringContainsString('CREATE TABLE `pulse_entries`', $dump);
    }
}
