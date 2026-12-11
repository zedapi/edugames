<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;

class ReadOnlyImageSession
{
    public function __construct(private readonly SessionManager $sessions) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $middleware = new class($this->sessions) extends StartSession
        {
            protected function handleStatefulRequest(Request $request, $session, Closure $next)
            {
                $request->setLaravelSession($this->startSession($request, $session));

                return $next($request);
            }
        };

        return $middleware->handle($request, $next);
    }
}
