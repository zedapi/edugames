<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\Webhooks\ClickWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClickWebhookController extends Controller
{
    public function __invoke(Request $request, ClickWebhookService $service): JsonResponse
    {
        return $service->handle($request);
    }
}
