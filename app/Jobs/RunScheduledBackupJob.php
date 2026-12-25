<?php

namespace App\Jobs;

use App\Services\ActivityLogService;
use App\Services\DatabaseBackupService;
use App\Services\SettingsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;

class RunScheduledBackupJob implements ShouldQueue
{
    use Queueable;

    // mysqldump on a large DB can run well past a typical request timeout —
    // this runs on the queue, not inline in the scheduler tick.
    public int $timeout = 600;

    // No automatic retry: a failed run is picked up by the next scheduled
    // tick (daily at the soonest) rather than hammering a broken mysqldump
    // setup immediately.
    public int $tries = 1;

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('scheduled-backup'))->expireAfter(660)];
    }

    /** Cheap check run every minute by the scheduler; only dispatches the heavy job when actually due. */
    public static function isDue(): bool
    {
        $settings = app(SettingsService::class);

        $schedule = $settings->get('backup_schedule', 'off');
        if ($schedule === 'off') {
            return false;
        }

        $tz = (string) (config('app.schedule_timezone') ?: config('app.timezone', 'UTC'));
        $now = now($tz);

        if ($now->format('H:i') !== (string) $settings->get('backup_time', '03:00')) {
            return false;
        }

        $lastRun = $settings->get('backup_last_run_at');
        if ($lastRun === null) {
            return true;
        }

        $interval = match ($schedule) {
            'daily' => 1,
            'weekly' => 7,
            'monthly' => 28,
            default => null,
        };

        // Whole calendar days: the last run is stamped a few seconds after the
        // scheduled minute, so counting 24-hour periods would skip a day.
        return $interval !== null
            && Carbon::parse($lastRun)->setTimezone($tz)->startOfDay()->addDays($interval)->lte($now);
    }

    public function handle(DatabaseBackupService $backups, SettingsService $settings, ActivityLogService $activity): void
    {
        $result = $backups->create();

        if (! $result['ok']) {
            $activity->log('backup.scheduled-failed', 'Scheduled database backup failed: '.$result['error']);

            return;
        }

        $settings->set('backup_last_run_at', now()->toIso8601String());

        $deleted = $backups->prune((int) $settings->get('backup_retention', 7));

        $activity->log(
            'backup.scheduled',
            'Scheduled database backup created: '.$result['filename'].($deleted > 0 ? " ({$deleted} old backup(s) pruned)" : '')
        );
    }
}
