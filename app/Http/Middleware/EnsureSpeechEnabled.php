<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSpeechEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('speech.enabled'), 404);

        return $next($request);
    }
}
