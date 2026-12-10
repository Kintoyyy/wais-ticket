<?php

namespace App\Providers;

use App\Filament\Support\Improve;
use App\Services\Audit\Audit;
use App\Services\Support\Settings;
use Filament\Forms\Components\Textarea;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Table;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Settings::class);
    }

    public function boot(): void
    {
        // Never while the config is being cached: passwords would end up in that file.
        if (! $this->app->runningInConsole() || ! array_intersect($_SERVER['argv'] ?? [], ['config:cache', 'optimize'])) {
            $this->app->make(Settings::class)->apply();
        }

        // Background workers run for an hour, so they have to look again.
        Queue::before(function (JobProcessing $event): void {
            if ($event->connectionName !== 'sync') {
                $this->app->make(Settings::class)->apply();
            }
        });

        // The audit log: every change to a record, and every sign-in.
        Event::listen(['eloquent.created: *', 'eloquent.updated: *', 'eloquent.deleted: *', 'eloquent.restored: *', 'eloquent.forceDeleted: *'],
            fn (string $event, array $models) => $this->app->make(Audit::class)->model(Str::between($event, 'eloquent.', ':'), $models[0]));
        Event::listen(Login::class, fn (Login $event) => $this->app->make(Audit::class)->record('signed in', $event->user, user: $event->user));
        Event::listen(Logout::class, fn (Logout $event) => $event->user ? $this->app->make(Audit::class)->record('signed out', $event->user, user: $event->user) : null);
        Event::listen(Failed::class, fn (Failed $event) => $this->app->make(Audit::class)->record('sign-in failed', $event->user, note: 'Tried as '.Str::limit((string) ($event->credentials['email'] ?? ''), 100), user: null, label: $event->user ? null : Str::limit((string) ($event->credentials['email'] ?? ''), 100)));
        Event::listen(PasswordReset::class, fn (PasswordReset $event) => $this->app->make(Audit::class)->record('password reset', $event->user, user: $event->user));

        Table::configureUsing(fn (Table $table) => $table->paginationPageOptions([10, 25, 50, 100, 250, 500])->defaultPaginationPageOption(100));
        Improve::register();
        Textarea::configureUsing(fn (Textarea $box) => $box->hintActions(Improve::actions()));
        Password::defaults(fn () => Password::min(config('support.passwords.min')));
        FilamentTimezone::set(config('app.display_timezone'));
    }
}
