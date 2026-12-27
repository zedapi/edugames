<?php

namespace App\Http\Controllers\Live;

use App\Http\Controllers\Controller;
use App\Http\Requests\Live\ReportLiveSessionRequest;
use App\Services\Live\LiveBroadcastService;
use App\Services\Live\LiveSupervisorClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LiveInternalController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store'];

    public function __construct(
        private readonly LiveSupervisorClient $supervisor,
        private readonly LiveBroadcastService $broadcast,
    ) {}

    public function desired(Request $request): JsonResponse
    {
        $this->supervisor->authorizeInternalRequest($request);

        return response()->json($this->broadcast->desired(), headers: self::NO_STORE);
    }

    public function output(Request $request, int $session): JsonResponse
    {
        $this->supervisor->authorizeInternalRequest($request);

        $output = $this->broadcast->output($session);

        return $output === null
            ? $this->conflict('output_unavailable')
            : response()->json($output, headers: self::NO_STORE);
    }

    public function report(ReportLiveSessionRequest $request): JsonResponse
    {
        return $this->broadcast->report($request->validated())
            ? response()->json(['ok' => true], headers: self::NO_STORE)
            : $this->conflict('report_rejected');
    }

    private function conflict(string $error): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => $error], 409, self::NO_STORE);
    }
}
