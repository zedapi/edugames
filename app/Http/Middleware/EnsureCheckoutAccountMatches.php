<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use App\Support\Billing\CheckoutAccountMarker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCheckoutAccountMatches
{
    public function handle(Request $request, Closure $next): Response
    {
        $marker = $request->input(CheckoutAccountMarker::FIELD);

        if ($marker === null || CheckoutAccountMarker::matches($request->user(), $marker)) {
            return $next($request);
        }

        return ApiResponse::error('checkout_account_changed', 'billing.errors.account_changed', 409);
    }
}
