<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\Webhooks\LemonSqueezyWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LemonSqueezyWebhookController extends Controller
{
    public function __invoke(Request $request, LemonSqueezyWebhookService $service): JsonResponse
    {
        return $service->handle($request);
    }
}
