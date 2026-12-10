<?php

namespace App\Providers;

use App\Filament\Support\Improve;
use App\Services\Support\Settings;
use Filament\Forms\Components\Textarea;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Table;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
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

        Table::configureUsing(fn (Table $table) => $table->paginationPageOptions([10, 25, 50, 100, 250, 500])->defaultPaginationPageOption(100));
        Improve::register();
        Textarea::configureUsing(fn (Textarea $box) => $box->hintActions(Improve::actions()));
        Password::defaults(fn () => Password::min(config('support.passwords.min')));
        FilamentTimezone::set(config('app.display_timezone'));
    }
}
