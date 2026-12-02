<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserLoginHistoryResource;
use App\Services\Auth\DeviceSessionService;
use App\Services\Auth\LoginHistoryService;
use App\Support\ApiResponse;
use App\Support\QueryParam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserLoginHistoryController extends Controller
{
    public function __construct(
        private readonly LoginHistoryService $history,
        private readonly DeviceSessionService $devices,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentDeviceId = $this->devices->currentDeviceForRequest($request, $user)?->getKey();
        $status = $this->history->normalizeStatusFilter(QueryParam::nullable($request, 'status'));
        $perPage = (int) $request->integer('per_page', LoginHistoryService::DEFAULT_LIMIT);
        $page = (int) $request->integer('page', 1);
        $entries = $this->history->paginatedForUser(
            $user,
            $perPage,
            $page,
            $status,
            $currentDeviceId ? (int) $currentDeviceId : null,
        );

        return ApiResponse::success('login_history_listed', 'profile.login_history_listed', [
            'entries' => $entries->getCollection()
                ->map(fn (array $entry): array => (new UserLoginHistoryResource($entry))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'currentPage' => $entries->currentPage(),
                'lastPage' => $entries->lastPage(),
                'perPage' => $entries->perPage(),
                'total' => $entries->total(),
                'from' => $entries->firstItem(),
                'to' => $entries->lastItem(),
                'hasMorePages' => $entries->hasMorePages(),
            ],
            'filters' => [
                'status' => $status,
            ],
        ]);
    }
}
