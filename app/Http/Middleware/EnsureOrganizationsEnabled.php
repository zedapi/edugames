<?php

namespace App\Http\Middleware;

use App\Support\OrganizationSupport;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOrganizationsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(OrganizationSupport::isEnabled(), 404);

        return $next($request);
    }
}
