<?php

namespace App\Http\Middleware;

use App\Services\Support\ViewAs;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Someone with a temporary password can do nothing but replace it or sign out. */
class RequireNewPassword
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app(ViewAs::class)->isActive()) {
            return $next($request);
        }

        $user = $request->user();

        if ($user?->temporary_password_until && ! $request->routeIs('filament.*.auth.set-password', 'filament.*.auth.logout')) {
            return redirect()->route($user->isStaff() ? 'filament.admin.auth.set-password' : 'filament.portal.auth.set-password');
        }

        return $next($request);
    }
}
