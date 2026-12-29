<?php

use App\Jobs\QueryServersJob;
use App\Jobs\QueueHeartbeatJob;
use App\Jobs\RunScheduledBackupJob;
use App\Models\ActivityLog;
use App\Models\NewsArticle;
use App\Models\NewsComment;
use App\Models\Payment;
use App\Models\ServerPlayer;
use App\Models\ServerSnapshot;
use App\Models\WebhookDelivery;
use App\Services\AnalyticsService;
use App\Services\Bridge\BridgeService;
use App\Services\Media\MediaLibrary;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Laravel\Pulse\Contracts\Ingest;

Artisan::command('hybridcore:media:scan', function (MediaLibrary $library) {
    $this->info('Added '.$library->scan().' image(s) to the media library.');
})->purpose('Add images already on the public disk to the media library');

// Query all active servers every 2 minutes. One job partitions them: the
// Source/GoldSource servers are queried concurrently in a single batch, the
// rest run as their own jobs.
Schedule::job(new QueryServersJob)
    ->everyTwoMinutes()
    ->name('query-servers')
    ->withoutOverlapping();

// Server history. A snapshot every 2 minutes is ~720 rows a day per server,
// each with one row per player online. The charts read up to 30 days of
// snapshots, but player names are only ever shown for the latest one, so the
// player rows go after a day. Deleted in batches so a big backlog never locks
// the tables the 2-minute query job writes to.
Schedule::call(function () {
    $batched = function ($query) {
        do {
            $deleted = (clone $query)->limit(5000)->delete();
        } while ($deleted === 5000);
    };

    $lastDayOld = ServerSnapshot::where('recorded_at', '<', now()->subDay())->max('id');
    if ($lastDayOld !== null) {
        $batched(ServerPlayer::where('snapshot_id', '<=', $lastDayOld));
    }
    $batched(ServerSnapshot::where('recorded_at', '<', now()->subDays(30)));
})->daily()->name('prune-server-snapshots')->withoutOverlapping();

// Prune page views older than 90 days
Schedule::call(function () {
    if (Schema::hasTable('page_views')) {
        app(AnalyticsService::class)->prune(90);
    }
})->daily()->name('prune-page-views');

// Scheduled database backups — admin-configurable (off/daily/weekly/monthly)
// in Admin -> System -> Backup. The tick itself is cheap (cached settings
// reads); the actual mysqldump runs on the queue via RunScheduledBackupJob,
// not inline here, so a slow dump never delays the scheduler.
Schedule::call(function () {
    if (RunScheduledBackupJob::isDue()) {
        RunScheduledBackupJob::dispatch();
    }
})->everyMinute()->name('scheduled-backup-check')->withoutOverlapping();

$batchedDelete = static function ($query): void {
    do {
        $deleted = (clone $query)->limit(5000)->delete();
    } while ($deleted === 5000);
};

// Prune activity log entries older than 180 days — a security/audit trail,
// so it gets longer retention than page_views rather than the same 90.
Schedule::call(function () use ($batchedDelete) {
    $batchedDelete(ActivityLog::where('created_at', '<', now()->subDays(180)));
})->daily()->name('prune-activity-log')->withoutOverlapping();

// Sign-in history holds IP addresses and browsers; the privacy policy keeps it
// for 180 days like the activity log.
Schedule::call(function () use ($batchedDelete) {
    $batchedDelete(DB::table('login_histories')->where('created_at', '<', now()->subDays(180)));
})->daily()->name('prune-login-history')->withoutOverlapping();

// Notifications by the "Retain notifications for" setting (Users & Access):
// read ones go after N days, unread ones get twice as long so nobody loses
// something they never saw.
Schedule::call(function () use ($batchedDelete) {
    if (! Schema::hasTable('notifications')) {
        return;
    }
    $days = max(1, (int) app(SettingsService::class)->get('notif_retention_days', 90));
    $batchedDelete(DB::table('notifications')->whereNotNull('read_at')->where('created_at', '<', now()->subDays($days)));
    $batchedDelete(DB::table('notifications')->whereNull('read_at')->where('created_at', '<', now()->subDays($days * 2)));
})->daily()->name('prune-notifications')->withoutOverlapping();

// Look for a newer core release once a day and tell the administrators the
// first time a given version shows up. Without this an update — including a
// security one — is only noticed if somebody opens the updates page.
Schedule::command('hybridcore:update:check --notify')
    ->dailyAt('04:30')
    ->name('check-for-updates')
    ->withoutOverlapping();

// Same for installed extensions that declare an update feed. Offset from the
// core check so the two do not go out over the network at the same minute.
Schedule::command('hybridcore:extensions:check-updates --notify')
    ->dailyAt('04:45')
    ->name('check-extension-updates')
    ->withoutOverlapping();

// Weekly digest email for users with unread notifications
Schedule::command('hybridcore:email:digest')->weeklyOn(1, '09:00')->name('email-digest');

// Safety net for time-based achievements (e.g. "veteran") — most
// achievements are checked immediately at the relevant action instead.
Schedule::command('hybridcore:achievements:check')->daily()->name('check-achievements');

// Purge trashed news articles/comments older than their retention window
Schedule::command('model:prune', [
    '--model' => [NewsArticle::class, NewsComment::class],
])->daily()->name('prune-trash');

// Purge finished/expired bridge commands
Schedule::call(function () {
    app(BridgeService::class)->prune();
})->daily()->name('prune-bridge-commands');

// Purge old ingested bridge events (rolling telemetry log)
Schedule::call(function () {
    app(BridgeService::class)->pruneEvents();
})->daily()->name('prune-bridge-events');

// Prune webhook delivery log entries older than 30 days — each row carries
// a full JSON payload and every fired event adds one, with nothing else
// bounding the table.
Schedule::call(function () use ($batchedDelete) {
    $batchedDelete(WebhookDelivery::where('created_at', '<', now()->subDays(30)));
})->daily()->name('prune-webhook-deliveries')->withoutOverlapping();

// Prune abandoned checkouts — a payment stuck pending days after creation
// never got a webhook (buyer closed the tab, Stripe Checkout sessions expire
// after 24h) and never will.
Schedule::call(function () use ($batchedDelete) {
    $batchedDelete(Payment::where('status', Payment::STATUS_PENDING)->where('created_at', '<', now()->subDays(2)));
})->daily()->name('prune-abandoned-payments')->withoutOverlapping();

// Prune GDPR user data export JSON files older than 48 hours so PII does not
// accumulate indefinitely on disk.
Schedule::call(function () {
    $dir = storage_path('app/exports');
    if (! is_dir($dir)) {
        return;
    }

    $cutoff = now()->subHours(48)->timestamp;
    foreach (glob($dir.'/user_*.json') ?: [] as $file) {
        if (filemtime($file) < $cutoff) {
            @unlink($file);
        }
    }
})->daily()->name('prune-data-exports')->withoutOverlapping();

// Heartbeats for the admin System Health page — see SystemHealthController::checks().
Schedule::call(function () {
    Cache::put('health.scheduler_last_run', now()->toIso8601String(), now()->addHour());
})->everyMinute()->name('health-scheduler-heartbeat');

Schedule::job(new QueueHeartbeatJob)->everyMinute()->name('health-queue-heartbeat');

// Pulse only trims on a 1-in-1000 ingest lottery, which a quiet site rarely
// wins, so its tables grew far past PULSE_STORAGE_KEEP. Trim on a clock.
Schedule::call(function () {
    if (config('pulse.enabled')) {
        app(Ingest::class)->trim();
    }
})->hourly()->name('pulse-trim')->withoutOverlapping();

// Prune abandoned extension ZIP import previews (uploaded but never
// confirmed or cancelled) — see ExtensionManager::previewZip()/confirmImport().
Schedule::call(function () {
    $dir = storage_path('app/extension-imports');

    if (! is_dir($dir)) {
        return;
    }

    foreach (glob($dir.'/*.zip') ?: [] as $file) {
        if (filemtime($file) < now()->subHour()->timestamp) {
            @unlink($file);
        }
    }
})->hourly()->name('prune-extension-import-previews');
