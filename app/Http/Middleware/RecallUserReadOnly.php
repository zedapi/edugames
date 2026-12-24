<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Recaller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class RecallUserReadOnly
{
    public function handle(Request $request, Closure $next): mixed
    {
        $guard = Auth::guard();
        $name = $guard->getRecallerName();
        $recaller = new Recaller((string) $request->cookies->get($name, ''));
        $request->cookies->remove($name);

        if (! $guard->check() && $recaller->valid()) {
            $user = $guard->getProvider()->retrieveByToken($recaller->id(), $recaller->token());

            if ($user !== null && hash_equals($guard->hashPasswordForCookie($user->getAuthPassword()), $recaller->hash())) {
                $guard->setUser($user);
            }
        }

        return $next($request);
    }
}
