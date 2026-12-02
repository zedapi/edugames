<?php

namespace App\Http\Middleware;

use App\Models\SavedItem;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ValidateSignature;

class ValidateSharedMaterialSignature extends ValidateSignature
{
    public function handle($request, Closure $next, ...$args)
    {
        if ($this->isOwner($request)) {
            return $next($request);
        }

        return parent::handle($request, $next, ...$args);
    }

    private function isOwner(Request $request): bool
    {
        $savedItem = $request->route('savedItem');
        $user = $request->user();

        return $user !== null
            && $savedItem instanceof SavedItem
            && (int) $savedItem->user_id === (int) $user->getKey();
    }
}
