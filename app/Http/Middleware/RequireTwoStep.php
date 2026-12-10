<?php

namespace App\Http\Middleware;

use App\Services\Support\ViewAs;
use Closure;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Illuminate\Http\Request;

/** Our staff need two-step sign-in, unless an admin turned that off in Settings. */
class RequireTwoStep extends EnsureMultiFactorAuthenticationIsEnabled
{
    public function handle(Request $request, Closure $next): mixed
    {
        return config('app.require_staff_mfa') && ! app(ViewAs::class)->isActive() ? parent::handle($request, $next) : $next($request);
    }
}
