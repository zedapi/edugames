<?php

namespace App\Http\Middleware;

use App\Support\LibrarySupport;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureLibraryEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(LibrarySupport::isEnabled(), 404);

        return $next($request);
    }
}
