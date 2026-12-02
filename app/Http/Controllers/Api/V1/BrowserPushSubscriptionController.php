<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Notifications\DestroyBrowserPushSubscriptionRequest;
use App\Http\Requests\Notifications\StoreBrowserPushSubscriptionRequest;
use App\Services\Audit\UserAuditLogService;
use App\Services\Auth\DeviceSessionService;
use App\Services\Notifications\BrowserPushSubscriptionService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class BrowserPushSubscriptionController extends Controller
{
    public function __construct(
        private readonly BrowserPushSubscriptionService $subscriptions,
        private readonly DeviceSessionService $devices,
        private readonly UserAuditLogService $audit,
    ) {}

    public function store(StoreBrowserPushSubscriptionRequest $request): JsonResponse
    {
        abort_unless($this->subscriptions->isConfigured(), 404);

        $device = $this->devices->currentDeviceForRequest($request, $request->user());
        $subscription = $this->subscriptions->upsert(
            $request->user(),
            $request->validated(),
            $request->userAgent(),
            $device?->getKey(),
        );

        $this->audit->recordAction($request->user(), 'notification.browser_push.enabled', $request, [
            'user_device_id' => $device?->getKey(),
        ]);

        return ApiResponse::success(
            'browser_push_subscribed',
            'notifications.browser_push.subscribed',
            [
                'subscription' => [
                    'enabled' => $subscription->revoked_at === null,
                ],
            ],
        );
    }

    public function destroy(DestroyBrowserPushSubscriptionRequest $request): JsonResponse
    {
        abort_unless($this->subscriptions->isConfigured(), 404);

        $this->subscriptions->revoke($request->user(), (string) $request->validated('endpoint'));

        $this->audit->recordAction($request->user(), 'notification.browser_push.disabled', $request);

        return ApiResponse::success(
            'browser_push_unsubscribed',
            'notifications.browser_push.unsubscribed',
        );
    }
}
