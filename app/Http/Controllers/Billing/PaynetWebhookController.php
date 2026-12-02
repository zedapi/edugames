<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\Webhooks\PaynetWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaynetWebhookController extends Controller
{
    public function __invoke(Request $request, PaynetWebhookService $service): JsonResponse
    {
        return $service->handle($request);
    }
}
