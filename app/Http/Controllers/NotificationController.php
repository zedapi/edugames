<?php

namespace App\Http\Controllers;

use App\Services\Auth\DeviceSessionService;
use App\Services\Notifications\BrowserPushSubscriptionService;
use App\Services\Notifications\NotificationService;
use App\Support\Localization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class NotificationController extends Controller
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly BrowserPushSubscriptionService $browserPushSubscriptions,
        private readonly DeviceSessionService $devices,
    ) {}

    public function index(Request $request): View
    {
        $user = Auth::user();

        return view('pages.notifications.index', [
            'title' => __('notifications.page_title'),
            'notifications' => $this->notifications->paginateForUser($user),
            'totalCount' => $this->notifications->totalCount($user),
            'unreadCount' => $this->notifications->unreadCount($user),
            'currentDeviceId' => $this->devices->currentDeviceForRequest($request, $user)?->getKey(),
            'browserPushConfig' => [
                'serverEnabled' => $this->browserPushSubscriptions->isConfigured(),
                'publicKey' => $this->browserPushSubscriptions->publicKey(),
                'subscribeUrl' => route('api.me.browser-push.subscriptions.store'),
                'unsubscribeUrl' => route('api.me.browser-push.subscriptions.destroy'),
                'labels' => [
                    'title' => __('notifications.browser_push.title'),
                    'description' => __('notifications.browser_push.description'),
                    'enable' => __('notifications.browser_push.enable'),
                    'disable' => __('notifications.browser_push.disable'),
                    'enabled' => __('notifications.browser_push.enabled'),
                    'disabled' => __('notifications.browser_push.disabled'),
                    'unsupported' => __('notifications.browser_push.unsupported'),
                    'blocked' => __('notifications.browser_push.blocked'),
                    'syncing' => __('notifications.browser_push.syncing'),
                    'prompt' => __('notifications.browser_push.prompt'),
                    'subscribed' => __('notifications.browser_push.subscribed'),
                    'unsubscribed' => __('notifications.browser_push.unsubscribed'),
                    'enableFailed' => __('notifications.browser_push.enable_failed'),
                    'disableFailed' => __('notifications.browser_push.disable_failed'),
                ],
            ],
        ]);
    }

    public function show(Request $request, string $locale, string $uuid): View
    {
        $notification = $this->notifications->getByUuidForUser(Auth::user(), $uuid);

        return view('pages.notifications.show', [
            'title' => $notification['title'],
            'notification' => $notification,
        ]);
    }

    public function markAllRead(Request $request): RedirectResponse|JsonResponse
    {
        $user = Auth::user();
        $this->notifications->markAllAsRead($user);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => __('notifications.all_marked_read'),
                'unreadCount' => $this->notifications->unreadCount($user),
                'totalCount' => $this->notifications->totalCount($user),
            ]);
        }

        return redirect()
            ->to(Localization::path('/notifications'))
            ->with('status', __('notifications.all_marked_read'));
    }

    public function destroy(Request $request, string $locale, string $uuid): RedirectResponse|JsonResponse
    {
        $user = Auth::user();

        $this->notifications->deleteForUser($user, $uuid);

        if ($request->expectsJson()) {
            return response()->json([
                'unreadCount' => $this->notifications->unreadCount($user),
                'totalCount' => $this->notifications->totalCount($user),
            ]);
        }

        return redirect()
            ->to(Localization::path('/notifications'))
            ->with('status', __('notifications.deleted'));
    }
}
