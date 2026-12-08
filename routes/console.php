<?php

use App\Jobs\PollLibreNmsAlerts;
use App\Jobs\SyncLibreNmsDevices;
use App\Models\LibrenmsConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

// Two minutes: if a run dies, the next one must not wait a day for its lock to expire.
Schedule::command('mail:fetch')->everyMinute()->withoutOverlapping(2)->runInBackground();
Schedule::command('tickets:check-sla')->everyMinute()->withoutOverlapping(2);
Schedule::command('reports:make')->monthlyOn(1, '06:00')->timezone(config('app.display_timezone'));
Schedule::command('payments:check')->dailyAt('08:00')->timezone(config('app.display_timezone'))->withoutOverlapping(30);
Schedule::command('devices:check')->dailyAt('07:00')->timezone(config('app.display_timezone'))->when(fn () => config('services.anthropic.daily_check'));
Schedule::command('backup:run')->dailyAt('02:00')->timezone(config('app.display_timezone'));
Schedule::call(fn () => Cache::forever('scheduler.ran_at', now()->timestamp))->name('scheduler:heartbeat')->everyMinute();

Schedule::command('tickets:auto-close')->hourly()->withoutOverlapping();

Schedule::call(function (): void {
    LibrenmsConnection::monitored()->pluck('id')->each(fn (int $id) => PollLibreNmsAlerts::dispatch($id));
})->name('librenms:alerts')->everyMinute();

Schedule::call(function (): void {
    LibrenmsConnection::monitored()->pluck('id')->each(fn (int $id) => SyncLibreNmsDevices::dispatch($id));
})->name('librenms:devices')->everyFiveMinutes();
