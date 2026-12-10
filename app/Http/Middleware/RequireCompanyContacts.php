<?php

namespace App\Http\Middleware;

use App\Filament\Auth\AddContacts;
use App\Services\Support\ViewAs;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A company's manager tells us whom to call before anything else, so an outage never finds us without a number. */
class RequireCompanyContacts
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app(ViewAs::class)->isActive()) {
            return $next($request);
        }

        $user = $request->user();

        if ($user && AddContacts::isNeededFor($user) && ! $request->routeIs('filament.portal.auth.add-contacts', 'filament.portal.auth.set-password', 'filament.portal.auth.logout')) {
            return redirect()->route('filament.portal.auth.add-contacts');
        }

        return $next($request);
    }
}
