<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Audit\UserAuditLogService;
use App\Services\Notifications\TelegramLinkService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TelegramConnectionController extends Controller
{
    public function __construct(
        private readonly TelegramLinkService $links,
        private readonly UserAuditLogService $audit,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success(
            'telegram_status',
            'profile.telegram.status_loaded',
            [
                'telegram' => $this->links->statusForUser($request->user()),
            ],
        );
    }

    public function challenge(Request $request): JsonResponse
    {
        abort_unless($this->links->isConfigured(), 404);

        return ApiResponse::success(
            'telegram_challenge_created',
            'profile.telegram.challenge_created',
            [
                'telegram' => $this->links->issue($request->user()),
            ],
        );
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->links->revokeByUser($request->user());

        $this->audit->recordAction($request->user(), 'notification.telegram.unlinked', $request);

        return ApiResponse::success(
            'telegram_unlinked',
            'profile.telegram.unlinked',
            [
                'telegram' => $this->links->statusForUser($request->user()),
            ],
        );
    }
}
