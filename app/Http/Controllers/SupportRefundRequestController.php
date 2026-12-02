<?php

namespace App\Http\Controllers;

use App\Http\Requests\Support\StoreRefundRequest;
use App\Services\Billing\SupportRefundRequestService;
use Illuminate\Http\JsonResponse;

class SupportRefundRequestController extends Controller
{
    public function __construct(private readonly SupportRefundRequestService $refundRequests) {}

    public function store(StoreRefundRequest $request): JsonResponse
    {
        $refundRequest = $this->refundRequests->submit(
            $request->user(),
            (string) $request->validated('payment_id'),
            (string) $request->validated('reason'),
        );

        return response()->json([
            'data' => [
                'id' => $refundRequest->public_id,
                'status' => $refundRequest->status,
                'requested_at' => $refundRequest->requested_at?->toIso8601String(),
                'ticket_id' => $refundRequest->supportTicket?->public_id,
            ],
        ], 201);
    }
}
