<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Home\StoreHomeCardEventsRequest;
use App\Services\Home\HomeCardEvents;
use App\Services\Home\HomeCardStoreUnavailable;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class HomeCardEventController extends Controller
{
    public function store(StoreHomeCardEventsRequest $request, HomeCardEvents $homeCards): JsonResponse
    {
        $events = $request->validated('events');

        try {
            $result = $homeCards->record($request, $request->validated('context'), $events);
        } catch (HomeCardStoreUnavailable) {
            return ApiResponse::error('home_cards_unavailable', 'common.internal_error', 503);
        }

        return response()->json($result, $result['refused'] === count($events) ? 422 : 200);
    }
}
