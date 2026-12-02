<?php

namespace App\Http\Middleware;

use App\Support\BlogSupport;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureBlogTablesExist
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(BlogSupport::isReady(), 404);

        return $next($request);
    }
}
