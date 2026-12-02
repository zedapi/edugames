<?php

namespace App\View\Components\Header;

use App\Services\Auth\DeviceSessionService;
use App\Services\Notifications\BrowserPushSubscriptionService;
use App\Services\Notifications\NotificationService;
use App\Support\Localization;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\Component;

class NotificationDropdown extends Component
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly BrowserPushSubscriptionService $browserPushSubscriptions,
        private readonly DeviceSessionService $devices,
    ) {}

    public function render(): View|Closure|string
    {
        $user = Auth::user();

        if (! $user) {
            return '';
        }

        $currentDevice = $this->devices->currentDeviceForRequest(request(), $user);

        return view('components.header.notification-dropdown', [
            'notifications' => $this->notifications->recentForUser($user, 5),
            'unreadCount' => $this->notifications->unreadCount($user),
            'notificationsUrl' => Localization::path('/notifications'),
            'markAllReadUrl' => Localization::path('/notifications/mark-all-read'),
            'notificationChannel' => 'users.'.$user->getKey().'.notifications',
            'notificationAudioUrl' => asset('assets/notification/new-notification.mp3'),
            'currentDeviceId' => $currentDevice?->getKey(),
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
}
