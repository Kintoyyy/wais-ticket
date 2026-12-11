<?php

use App\Jobs\PollLibreNmsAlerts;
use App\Jobs\SyncCloudflare;
use App\Jobs\SyncLibreNmsDevices;
use App\Models\AuditLog;
use App\Models\LibrenmsConnection;
use App\Services\Cloudflare\CloudflareClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

// Two minutes: if a run dies, the next one must not wait a day for its lock to expire.
Schedule::command('mail:fetch')->everyFifteenSeconds()->withoutOverlapping(2)->runInBackground();
// First in line and on its own, so nothing slow holds up a ringing phone.
Schedule::command('tickets:ring')->everyMinute()->withoutOverlapping(2)->runInBackground();
Schedule::command('tickets:check-sla')->everyMinute()->withoutOverlapping(2);
Schedule::command('reports:make')->monthlyOn(1, '06:00')->timezone(config('app.display_timezone'))->when(fn () => config('support.monthly_reports'));
Schedule::command('payments:check')->dailyAt('08:00')->timezone(config('app.display_timezone'))->withoutOverlapping(30);
Schedule::command('devices:check')->dailyAt(config('services.ai.check_at'))->timezone(config('app.display_timezone'))->when(fn () => config('services.ai.daily_check'));
Schedule::job(new SyncCloudflare)->everyFiveMinutes()->withoutOverlapping()->when(fn () => CloudflareClient::enabled());
Schedule::command('briefing:send')->dailyAt(config('support.briefing.at'))->timezone(config('app.display_timezone'));
Schedule::command('backup:run')->dailyAt(config('support.backup.at'))->timezone(config('app.display_timezone'));
// "Back up now" and restores from the Settings page.
Schedule::command('backup:work')->everyMinute()->withoutOverlapping(240);
Schedule::call(fn () => Cache::forever('scheduler.ran_at', now()->timestamp))->name('scheduler:heartbeat')->everyMinute();

Schedule::command('model:prune', ['--model' => [AuditLog::class]])->dailyAt('03:30')->timezone(config('app.display_timezone'));
Schedule::command('tickets:auto-close')->hourly()->withoutOverlapping();

Schedule::call(function (): void {
    LibrenmsConnection::monitored()->pluck('id')->each(fn (int $id) => PollLibreNmsAlerts::dispatch($id));
})->name('librenms:alerts')->everyMinute();

Schedule::call(function (): void {
    LibrenmsConnection::monitored()->pluck('id')->each(fn (int $id) => SyncLibreNmsDevices::dispatch($id));
})->name('librenms:devices')->everyFiveMinutes();
