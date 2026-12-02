<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;

// withoutOverlapping() prevents a slow run (notifications call external SMS/email/Slack
// APIs synchronously) from being started a second time by the next minute's tick, which
// could otherwise race on incident creation and send duplicate alerts.
//
// The explicit expiry is critical: withoutOverlapping defaults to a 24-HOUR lock. If a
// run were ever killed mid-execution (OOM, deploy, crash) the stale lock would silently
// block ALL subsequent overdue checks for a full day — catastrophic for a safety system.
// A short expiry means a crashed lock self-heals within minutes. Overlap is already safe
// because trigger/imminent/escalation each commit their guard (status / warned_at /
// escalated_at) BEFORE notifying, so a concurrent run skips work that's already done.
//
// Every entry is onOneServer(): supervisor runs a scheduler on each Fly machine, and a
// bluegreen deploy briefly runs old and new machines side by side. Without it, jobs such
// as the monthly watchdog test alert fire once per machine. The lock lives in the shared
// cache store (database by default), the same one withoutOverlapping() already relies on.
Schedule::command('callouts:check-overdue')->everyMinute()->withoutOverlapping(5)->onOneServer();
Schedule::command('shifts:notify-started')->everyMinute()->withoutOverlapping(5)->onOneServer();
Schedule::command('callouts:purge-sensitive-data')->daily()->onOneServer();

// Monitor the monitor: alert if the independent backup watchdog drifts out of sync,
// becomes unreachable, or if any active callout is missing backup coverage.
Schedule::command('callouts:check-watchdog-sync')->everyFifteenMinutes()->withoutOverlapping(10)->onOneServer();

// Monthly test alert at 12:00 on the 1st to verify watchdog system is working
Schedule::command('watchdog:test-alert')->monthlyOn(1, '12:00')->onOneServer();

// Ping Better Stack heartbeat every minute. If this stops, Better Stack will alert us
// that the scheduler is down — catching cron/environment failures early.
Schedule::call(function () {
    $url = config('services.betterstack.heartbeat_url');
    if ($url) {
        Http::timeout(5)->get($url);
    }
})->everyMinute()->name('betterstack-heartbeat')->withoutOverlapping(5)->onOneServer();

// Keep failed_jobs from growing forever; a month is plenty for investigating a failure.
Schedule::command('queue:prune-failed', ['--hours' => 720])->daily()->onOneServer();

// Audit-log retention. Always sweeps audits of deleted users; deletes by age only
// once AUDIT_RETENTION_DAYS is set (config('audit.retention_days')), since that
// permanently removes history.
Schedule::command('audits:prune')->daily()->onOneServer();

// Long-run river level and rainfall distributions for the weather page. Runs
// weekly but only recomputes gauges whose statistics are missing or over a year
// old, so each gauge pulls its five years of EA history about once a year.
Schedule::command('gauges:compute-statistics')->weeklyOn(0, '03:17')->withoutOverlapping(120)->onOneServer();

// Keep live gauge readings cached so the weather page never waits on the EA API.
Schedule::command('gauges:warm')->everyFifteenMinutes()->withoutOverlapping(15)->onOneServer();

// Fill in gauge readings for the past week's trips whose readings the EA hadn't
// published when they were logged.
Schedule::command('trips:record-gauge-readings', ['--days' => 7])->dailyAt('04:43')->withoutOverlapping(60)->onOneServer();
