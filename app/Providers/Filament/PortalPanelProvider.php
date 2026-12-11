<?php

namespace App\Providers\Filament;

use App\Filament\Auth\AddContacts;
use App\Filament\Auth\CompleteContact;
use App\Filament\Auth\Profile;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\SetPassword;
use App\Http\Middleware\RequireCompanyContacts;
use App\Http\Middleware\RequireNewPassword;
use App\Livewire\Guide;
use App\Services\Support\ViewAs;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class PortalPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('portal')
            ->path('portal')
            ->brandName(fn () => config('app.name'))
            ->brandLogo(fn () => view('filament.logo'))
            ->brandLogoHeight('2.25rem')
            ->favicon('/icons/logo.svg')
            ->login()
            ->passwordReset(RequestPasswordReset::class)
            ->emailVerification()
            ->livewireComponents([SetPassword::class, AddContacts::class, CompleteContact::class])
            ->authenticatedRoutes(function (): void {
                Route::get('/set-password', SetPassword::class)->name('auth.set-password');
                Route::get('/add-contacts', AddContacts::class)->name('auth.add-contacts');
                Route::get('/my-contact', CompleteContact::class)->name('auth.my-contact');
            })
            ->profile(Profile::class, isSimple: false)
            ->multiFactorAuthentication([AppAuthentication::make()->recoverable()])
            ->maxContentWidth(Width::Full)
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            ->topNavigation()
            ->userMenuItems([Action::make('alerts')->label('Alerts on this device')->icon('heroicon-o-bell-alert')->alpineClickHandler("window.dispatchEvent(new CustomEvent('toggle-alerts'))"),
                Action::make('guide')->label('How to use this app')->icon('heroicon-o-question-mark-circle')->url(fn () => Guide::url())])
            ->renderHook(PanelsRenderHook::CONTENT_START, fn () => auth()->check() ? Blade::render('@livewire(\App\Livewire\ActivityAlerts::class)') : '')
            ->colors(['primary' => Color::Teal])
            ->discoverResources(in: app_path('Filament/Portal/Resources'), for: 'App\Filament\Portal\Resources')
            ->discoverPages(in: app_path('Filament/Portal/Pages'), for: 'App\Filament\Portal\Pages')
            ->renderHook(PanelsRenderHook::BODY_END, fn () => auth()->check() ? view('filament.file-preview') : '')
            ->renderHook(PanelsRenderHook::BODY_END, fn () => Guide::shouldShow() ? Blade::render('@livewire(\App\Livewire\Guide::class)') : '')
            ->renderHook(PanelsRenderHook::BODY_START, fn () => app(ViewAs::class)->isActive() ? view('filament.viewing-as') : '')
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.improve'))
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.phone-app'))
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->authMiddleware([RequireNewPassword::class, RequireCompanyContacts::class], isPersistent: true);
    }
}
