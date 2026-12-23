<?php

use App\Services\Backup\BackupScheduleSettingsResolver;
use App\Services\Retention\DataRetentionSettingsResolver;
use Illuminate\Support\Facades\Schedule;

$backupCron = '0 2 * * *';
try {
    BackupScheduleSettingsResolver::applyToRuntime();
    $backupCron = BackupScheduleSettingsResolver::cronExpression();
} catch (\Throwable) {
    try {
        $backupCron = BackupScheduleSettingsResolver::cronExpression(
            BackupScheduleSettingsResolver::defaults()
        );
    } catch (\Throwable) {
        $backupCron = '0 2 * * *';
    }
}

$pruneTime = '03:40';
try {
    DataRetentionSettingsResolver::applyToRuntime();
    $pruneTime = (string) config('data_retention.prune_time', '03:40');
} catch (\Throwable) {
    $pruneTime = (string) config('data_retention.prune_time', '03:40');
}

Schedule::command('erp:database-backup')
    ->cron($backupCron)
    ->when(fn () => (bool) config('backup.enabled', true))
    ->withoutOverlapping(180)
    ->appendOutputTo(storage_path('logs/backup.log'));

Schedule::command('erp:release-expired-stock-reservations')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('erp:revoke-idle-night-sessions')
    ->everyMinute()
    ->timezone(config('app.timezone', 'Africa/Nairobi'))
    ->withoutOverlapping();

Schedule::command('inventory:finalize-pending-sale-stock --limit=50')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/finalize-pending-sale-stock.log'));

Schedule::command('inventory:deduct-due-deferred-sale-stock --limit=100')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/deduct-due-deferred-sale-stock.log'));

Schedule::command('erp:expire-stale-orders')
    ->hourly()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/expire-stale-orders.log'));

Schedule::command('erp:backfill-sale-routes')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('erp:recover-stale-background-tasks')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('erp:send-system-issue-digest')
    ->dailyAt(config('system_issues.digest_time', '18:00'))
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/system-issue-digest.log'));

Schedule::command('erp:notify-expiring-stock')
    ->dailyAt('09:00')
    ->timezone(config('app.timezone', 'Africa/Nairobi'))
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/expiring-stock-alerts.log'));

Schedule::command('erp:clear-stale-in-app-notifications')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/clear-stale-in-app-notifications.log'));

Schedule::command('erp:send-ai-insights')
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/ai-insights-digest.log'));

Schedule::command('erp:send-hospitality-pos-email-reports')
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/hospitality-pos-email-reports.log'));

Schedule::command('erp:release-expired-hotel-room-stays')
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/release-expired-hotel-room-stays.log'));

Schedule::command('erp:run-hospitality-night-audit')
    ->dailyAt('00:30')
    ->timezone(config('app.timezone', 'Africa/Nairobi'))
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/hospitality-night-audit.log'));

Schedule::command('erp:prune-system-issue-reports')
    ->dailyAt(config('system_issues.prune_time', '03:15'))
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/prune-system-issue-reports.log'));

// Hygiene only — keeps recent failures for the Queues UI / Grafana triage.
// Operators clear the live backlog with ERP Speed → Queues → Clear failed.
Schedule::command('queue:prune-failed --hours=720')
    ->dailyAt('03:35')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/prune-failed-jobs.log'));

Schedule::command('erp:prune-platform-mail')
    ->dailyAt('03:25')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/prune-platform-mail.log'));

Schedule::command('erp:prune-operational-data --source=schedule')
    ->dailyAt($pruneTime)
    ->timezone(config('app.timezone', 'Africa/Nairobi'))
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/prune-operational-data.log'));

Schedule::command('erp:send-subscription-renewal-reminders')
    ->dailyAt(config('platform_billing.renewal_reminder_time', '09:00'))
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/subscription-renewal-reminders.log'));

Schedule::command('erp:send-debt-reminders')
    ->dailyAt('09:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/debt-reminders.log'));

Schedule::command('erp:send-driving-reminders')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/driving-reminders.log'));

Schedule::command('erp:send-spa-appointment-reminders')
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/spa-appointment-reminders.log'));

Schedule::command('erp:close-idle-mobile-rep-attendance')
    ->dailyAt('00:05')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/close-idle-mobile-rep-attendance.log'));

Schedule::command('erp:mark-attendance-absents')
    ->dailyAt('00:20')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/mark-attendance-absents.log'));

Schedule::command('erp:close-forgotten-clock-outs')
    ->dailyAt('02:05')
    ->timezone(config('app.timezone', 'Africa/Nairobi'))
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/close-forgotten-clock-outs.log'));

// Safety net: retry pending punches often. Device pulls only run during Admin clock windows.
Schedule::command('erp:sync-hikvision-attendance')
    ->everyFiveMinutes()
    ->timezone(config('app.timezone', 'Africa/Nairobi'))
    ->withoutOverlapping(4)
    ->appendOutputTo(storage_path('logs/sync-hikvision-attendance.log'));

Schedule::command('erp:warm-completed-sales-cache')
    ->dailyAt(config('completed_sales_cache.schedule_daily_at', '01:30'))
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/warm-completed-sales-cache.log'));

Schedule::command('erp:warm-completed-sales-cache --days=3')
    ->hourly()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/warm-completed-sales-cache-hourly.log'));

/** Heartbeat for platform infrastructure health UI (must see age < ~2 minutes). */
Schedule::call(function () {
    \Illuminate\Support\Facades\Cache::put(
        \App\Services\Platform\PlatformHealthProbe::SCHEDULER_HEARTBEAT_KEY,
        now()->toIso8601String(),
        now()->addHours(2),
    );
})->everyMinute()->name('platform-scheduler-heartbeat');

Schedule::command('erp:flush-speed-metrics')
    ->everyMinute()
    ->withoutOverlapping()
    ->when(fn () => (bool) config('platform_speed.enabled', true))
    ->appendOutputTo(storage_path('logs/flush-speed-metrics.log'));

Schedule::command('erp:run-speed-synthetic')
    ->everyMinute()
    ->withoutOverlapping()
    ->when(fn () => (bool) config('platform_speed.synthetic.enabled', true))
    ->appendOutputTo(storage_path('logs/run-speed-synthetic.log'));

Schedule::command('erp:prune-speed-metrics')
    ->dailyAt('03:55')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/prune-speed-metrics.log'));

Schedule::command('erp:monitor-attendance-agents')
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/monitor-attendance-agents.log'));

/** Soft-failed return credit notes — retry often during business daytime (sales-style recovery). */
Schedule::command('erp:retry-pending-kra-credit-notes')
    ->everyFifteenMinutes()
    ->between('8:00', '18:59')
    ->timezone(config('app.timezone', 'Africa/Nairobi'))
    ->withoutOverlapping(50)
    ->appendOutputTo(storage_path('logs/retry-pending-kra-credit-notes.log'));

// Checkout defers eTIMS manually-upload so tills get QR fast — retry often.
Schedule::command('erp:retry-pending-kra-invoice-uploads')
    ->everyTwoMinutes()
    ->timezone(config('app.timezone', 'Africa/Nairobi'))
    ->withoutOverlapping(3)
    ->appendOutputTo(storage_path('logs/retry-pending-kra-invoice-uploads.log'));
