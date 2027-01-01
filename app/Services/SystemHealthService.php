<?php

namespace App\Services;

use App\Services\Diagnostics\LogReader;
use App\Services\Installer\InstallationStateService;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Number;
use Throwable;

class SystemHealthService
{
    private const REQUIRED_EXTENSIONS = ['pdo_mysql', 'mbstring', 'openssl', 'tokenizer', 'xml', 'ctype', 'curl', 'json'];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly LogReader $logs,
    ) {}

    /**
     * Run all diagnostic checks and return status items.
     *
     * @return array<int, array{label: string, category: string, status: string, detail: string, fix?: string, href?: string}>
     */
    public function runChecks(): array
    {
        $checks = [];

        // ── Runtime ───────────────────────────────────────────
        $checks[] = [
            'label' => 'PHP Version',
            'category' => 'Runtime',
            'status' => version_compare(PHP_VERSION, '8.3.0', '>=') ? 'ok' : 'fail',
            'detail' => PHP_VERSION.' (8.3+ required)',
        ];

        $checks[] = [
            'label' => 'Laravel Version',
            'category' => 'Runtime',
            'status' => 'ok',
            'detail' => app()->version(),
        ];

        $missing = array_filter(self::REQUIRED_EXTENSIONS, fn (string $ext) => ! extension_loaded($ext) && $ext !== 'json');
        $checks[] = [
            'label' => 'PHP Extensions',
            'category' => 'Runtime',
            'status' => $missing === [] ? 'ok' : 'fail',
            'detail' => $missing === [] ? 'All required extensions loaded' : 'Missing: '.implode(', ', $missing),
        ];

        $checks[] = [
            'label' => 'APP_KEY',
            'category' => 'Runtime',
            'status' => config('app.key') ? 'ok' : 'fail',
            'detail' => config('app.key') ? 'Set' : 'Missing — run php artisan key:generate',
        ];

        // ── Storage & Data ─────────────────────────────────────
        try {
            $started = hrtime(true);
            DB::select('select 1');
            $dbOk = true;
            $dbDetail = DB::connection()->getDatabaseName().', answers in '.round((hrtime(true) - $started) / 1e6, 1).' ms';
        } catch (Throwable) {
            $dbOk = false;
            $dbDetail = 'Connection failed';
        }
        $checks[] = [
            'label' => 'Database Connection',
            'category' => 'Storage & Data',
            'status' => $dbOk ? 'ok' : 'fail',
            'detail' => $dbDetail,
        ];

        $checks[] = [
            'label' => 'Storage Writable',
            'category' => 'Storage & Data',
            'status' => is_writable(storage_path()) ? 'ok' : 'fail',
            'detail' => storage_path(),
        ];

        $checks[] = [
            'label' => 'Bootstrap Cache Writable',
            'category' => 'Storage & Data',
            'status' => is_writable(base_path('bootstrap/cache')) ? 'ok' : 'fail',
            'detail' => base_path('bootstrap/cache'),
        ];

        try {
            Cache::put('hc_health_check', '1', 5);
            $cacheOk = Cache::get('hc_health_check') === '1';
        } catch (Throwable) {
            $cacheOk = false;
        }
        $checks[] = [
            'label' => 'Cache Writable',
            'category' => 'Storage & Data',
            'status' => $cacheOk ? 'ok' : 'fail',
            'detail' => (string) config('cache.default'),
        ];

        $checks[] = [...$this->diskCheck(), 'category' => 'Storage & Data'];
        $checks[] = [...$this->migrationCheck(), 'category' => 'Storage & Data'];
        $checks[] = [...$this->backupCheck(), 'category' => 'Storage & Data'];

        // ── Background Services ────────────────────────────────
        $checks[] = [
            'label' => 'Session Driver',
            'category' => 'Background Services',
            'status' => config('session.driver') ? 'ok' : 'warn',
            'detail' => (string) config('session.driver'),
        ];

        $queueDriver = config('queue.default');
        $checks[] = [
            'label' => 'Queue Driver',
            'category' => 'Background Services',
            'status' => match (true) {
                $queueDriver === null => 'warn',
                $queueDriver === 'sync' => 'warn',
                default => 'ok',
            },
            'detail' => $queueDriver === 'sync'
                ? 'sync — jobs block requests, worker idle. Use redis/database in production.'
                : (string) $queueDriver,
        ];

        $checks[] = [
            ...$this->heartbeatCheck(
                label: 'Scheduler',
                heartbeat: 'scheduler',
                staleAfterMinutes: 3,
                missingDetail: 'No heartbeat yet — nothing is running the scheduler. Run "php artisan hybridcore:systemd" for a service that does.',
            ),
            'category' => 'Background Services',
        ];

        $checks[] = [
            ...$this->heartbeatCheck(
                label: 'Queue Worker',
                heartbeat: 'queue-worker',
                staleAfterMinutes: 3,
                missingDetail: 'No heartbeat yet — no worker has processed a job. Run "php artisan hybridcore:systemd" for a service that keeps one running.',
            ),
            'category' => 'Background Services',
        ];

        $checks[] = [...$this->failedJobsCheck(), 'category' => 'Background Services'];

        if ($queueDriver !== 'sync') {
            $checks[] = [...$this->queueBacklogCheck(), 'category' => 'Background Services'];
        }

        $checks[] = [...$this->reverbCheck(), 'category' => 'Background Services'];

        $mailSends = ! in_array(config('mail.default'), [null, '', 'log', 'array'], true);
        $checks[] = [
            'label' => 'Mail Configuration',
            'category' => 'Background Services',
            'status' => $mailSends && config('mail.from.address') ? 'ok' : 'warn',
            'detail' => match (true) {
                ! $mailSends => (string) (config('mail.default') ?: 'Not set').': emails are not delivered',
                ! config('mail.from.address') => 'No sender address',
                default => (string) config('mail.default'),
            },
            'fix' => 'Enter your SMTP details and a sender address in Settings, then send a test email.',
            'href' => route('admin.settings.index'),
        ];

        // ── Environment & Security ─────────────────────────────
        // The same answer the installer itself acts on.
        $installed = app(InstallationStateService::class)->isInstalled();
        $checks[] = [
            'label' => 'Installation Lock',
            'category' => 'Environment & Security',
            'status' => $installed ? 'ok' : 'fail',
            'detail' => $installed ? 'Locked' : 'Missing — installer is open!',
            'fix' => 'Create an empty file named storage/installed.lock on the server. Until then anyone can run the setup again.',
        ];

        $checks[] = [
            'label' => 'Environment',
            'category' => 'Environment & Security',
            'status' => app()->environment('production') ? 'ok' : 'warn',
            'detail' => app()->environment(),
            'fix' => 'On a live site set APP_ENV=production in .env, then clear the config cache.',
        ];

        $checks[] = [
            'label' => 'Debug Mode',
            'category' => 'Environment & Security',
            'status' => config('app.debug') ? 'warn' : 'ok',
            'detail' => config('app.debug') ? 'Enabled — disable in production!' : 'Disabled',
            'fix' => 'Set APP_DEBUG=false in .env, then clear the config cache.',
        ];

        $https = str_starts_with((string) config('app.url'), 'https://');
        $checks[] = [
            'label' => 'Site Address',
            'category' => 'Environment & Security',
            'status' => $https || ! app()->environment('production') ? 'ok' : 'warn',
            'detail' => (string) config('app.url'),
            'fix' => 'Set APP_URL in .env to the https:// address of the site. Links in emails are built from it.',
        ];

        $checks[] = [...$this->errorsCheck(), 'category' => 'Environment & Security'];

        return $checks;
    }

    /** @return array{label: string, status: string, detail: string, fix?: string, href?: string} */
    private function diskCheck(): array
    {
        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());

        if ($free === false || $total === false) {
            return ['label' => 'Disk Space', 'status' => 'ok', 'detail' => 'Not reported by this server'];
        }

        return [
            'label' => 'Disk Space',
            'status' => match (true) {
                $free < 500 * 1024 ** 2 => 'fail',
                $free < 2 * 1024 ** 3 => 'warn',
                default => 'ok',
            },
            'detail' => Number::fileSize($free, 1).' free of '.Number::fileSize($total, 1),
            'fix' => 'Delete old backups and clear large log files. A full disk stops uploads, backups and updates.',
            'href' => route('admin.backup.index'),
        ];
    }

    /** @return array{label: string, status: string, detail: string, fix?: string, href?: string} */
    private function migrationCheck(): array
    {
        try {
            /** @var Migrator $migrator */
            $migrator = app('migrator');
            $pending = count(array_diff(
                array_keys($migrator->getMigrationFiles(database_path('migrations'))),
                $migrator->getRepository()->getRan(),
            ));
        } catch (Throwable) {
            return ['label' => 'Database Updates', 'status' => 'fail', 'detail' => 'Could not be read'];
        }

        return [
            'label' => 'Database Updates',
            'status' => $pending === 0 ? 'ok' : 'fail',
            'detail' => $pending === 0 ? 'All applied' : $pending.' not applied',
            'fix' => 'Run "php artisan migrate --force" on the server.',
        ];
    }

    /** @return array{label: string, status: string, detail: string, fix?: string, href?: string} */
    private function backupCheck(): array
    {
        $files = [...(glob(storage_path('app/backups/*.sql')) ?: []), ...(glob(storage_path('app/backups/*.sql.gz')) ?: [])];
        $newest = $files === [] ? null : Carbon::createFromTimestamp(max(array_map('filemtime', $files)), config('app.timezone'));
        $days = ['daily' => 1, 'weekly' => 7, 'monthly' => 28][$this->settings->get('backup_schedule', 'off')] ?? null;

        $check = [
            'label' => 'Last Backup',
            'detail' => $newest === null ? 'None yet' : $newest->locale('en')->diffForHumans(),
            'href' => route('admin.backup.index'),
        ];

        if ($days === null) {
            return [...$check, 'status' => 'warn', 'detail' => $check['detail'].', no schedule', 'fix' => 'Turn on scheduled backups.'];
        }

        // One extra day, so a backup that is merely due is not reported.
        $late = $newest === null || $newest->lt(now()->subDays($days + 1));

        return [...$check, 'status' => $late ? 'warn' : 'ok', 'fix' => 'The schedule is on but no recent backup exists. Create one now and check that the scheduler runs.'];
    }

    /** @return array{label: string, status: string, detail: string, fix?: string, href?: string} */
    private function failedJobsCheck(): array
    {
        $failed = rescue(fn () => DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count(), 0, report: false);

        return [
            'label' => 'Failed Jobs',
            'status' => $failed === 0 ? 'ok' : 'warn',
            'detail' => $failed === 0 ? 'None in the last 24 hours' : $failed.' in the last 24 hours',
            'fix' => 'Open Horizon to see why they failed and run them again.',
            'href' => '/horizon/failed',
        ];
    }

    /** @return array{label: string, status: string, detail: string, fix?: string, href?: string} */
    private function queueBacklogCheck(): array
    {
        try {
            $waiting = Queue::size();
        } catch (Throwable) {
            return ['label' => 'Waiting Jobs', 'status' => 'fail', 'detail' => 'The queue cannot be reached', 'fix' => 'Check that the queue service, for example Redis, is running.'];
        }

        return [
            'label' => 'Waiting Jobs',
            'status' => $waiting > 500 ? 'warn' : 'ok',
            'detail' => number_format($waiting),
            'fix' => 'Jobs arrive faster than they are processed. Check the queue worker and its number of processes.',
            'href' => '/horizon',
        ];
    }

    /** @return array{label: string, status: string, detail: string, fix?: string, href?: string} */
    private function errorsCheck(): array
    {
        $errors = $this->logs->errorsSince(now()->subDay());

        return [
            'label' => 'Application Errors',
            'status' => $errors === 0 ? 'ok' : 'warn',
            'detail' => $errors === 0 ? 'None in the last 24 hours' : number_format($errors).' in the last 24 hours',
            'fix' => 'Open System Logs to see what failed and where.',
            'href' => route('admin.system-logs.index', ['level' => 'error']),
        ];
    }

    /**
     * Record a background-service heartbeat. Kept in a file, not the cache,
     * so "Clear cache" does not make running services look dead.
     */
    public static function beat(string $name): void
    {
        $dir = storage_path('framework/heartbeats');
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        @file_put_contents($dir.'/'.$name, now()->toIso8601String(), LOCK_EX);
    }

    /**
     * @return array{label: string, status: string, detail: string, fix?: string}
     */
    private function heartbeatCheck(string $label, string $heartbeat, int $staleAfterMinutes, string $missingDetail): array
    {
        $file = storage_path('framework/heartbeats/'.$heartbeat);
        $lastRun = is_file($file) ? trim((string) @file_get_contents($file)) : null;

        if (! $lastRun) {
            return ['label' => $label, 'status' => 'warn', 'detail' => $missingDetail];
        }

        // Measured from the heartbeat to now: the other way round is negative,
        // which would never count as stale.
        $age = Carbon::parse($lastRun)->diffInMinutes(now());
        $ago = $age < 1 ? 'less than a minute ago' : ((int) $age).' min ago';

        return [
            'label' => $label,
            'status' => $age <= $staleAfterMinutes ? 'ok' : 'fail',
            'detail' => $age <= $staleAfterMinutes
                ? 'Last heartbeat '.$ago
                : 'Stale — last heartbeat '.$ago.' (expected every minute)',
            'fix' => 'Restart the service on the server. "php artisan hybridcore:systemd" shows how to set it up.',
        ];
    }

    /**
     * @return array{label: string, status: string, detail: string}
     */
    private function reverbCheck(): array
    {
        $label = 'Reverb (Websockets)';

        if (config('broadcasting.default') !== 'reverb') {
            return ['label' => $label, 'status' => 'warn', 'detail' => 'Broadcasting driver is not "reverb"'];
        }

        $host = config('broadcasting.connections.reverb.options.host');
        $port = (int) config('broadcasting.connections.reverb.options.port');

        if (! $host || ! $port) {
            return ['label' => $label, 'status' => 'warn', 'detail' => 'REVERB_HOST/REVERB_PORT not configured'];
        }

        $connection = @fsockopen($host, $port, $errno, $errstr, 2);

        if (! $connection) {
            return ['label' => $label, 'status' => 'fail', 'detail' => "Could not reach {$host}:{$port} — {$errstr}"];
        }

        fclose($connection);

        return ['label' => $label, 'status' => 'ok', 'detail' => "Reachable at {$host}:{$port}"];
    }
}
