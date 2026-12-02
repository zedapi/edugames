<?php

namespace App\Http\Middleware;

use App\Services\Auth\RegistrationAvailability;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRegistrationIsOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        $registration = app(RegistrationAvailability::class);

        if ($registration->disabled()) {
            return $registration->closedResponse(403);
        }

        return $next($request);
    }
}
