<?php

namespace App\Services\Auth;

use App\Models\LoginEvent;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

class LoginHistoryService
{
    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 50;

    private const KNOWN_METHODS = [
        'password',
        'google_oauth',
        'google_one_tap',
        'registration',
        'password_reset_link',
        'remember_cookie',
        'admin_panel',
    ];

    private const KNOWN_FILTERS = [
        'all',
        'success',
        'failure',
    ];

    public function recentForUser(User $user, int $limit = self::DEFAULT_LIMIT, ?int $currentDeviceId = null): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        return $this->baseQuery($user, 'all')
            ->limit($limit)
            ->get([
                'login_events.id',
                'login_events.successful',
                'login_events.auth_method',
                'login_events.failure_reason',
                'login_events.device_label',
                'login_events.location_label',
                'login_events.user_device_id',
                'login_events.created_at',
                'user_devices.device_name',
            ])
            ->map(fn (LoginEvent $event): array => $this->present($event, $currentDeviceId))
            ->all();
    }

    public function paginatedForUser(
        User $user,
        int $perPage = self::DEFAULT_LIMIT,
        int $page = 1,
        string $status = 'all',
        ?int $currentDeviceId = null,
    ): LengthAwarePaginator {
        $perPage = max(1, min(self::MAX_LIMIT, $perPage));

        return $this->baseQuery($user, $status)
            ->paginate(
                $perPage,
                [
                    'login_events.id',
                    'login_events.successful',
                    'login_events.auth_method',
                    'login_events.failure_reason',
                    'login_events.device_label',
                    'login_events.location_label',
                    'login_events.user_device_id',
                    'login_events.created_at',
                    'user_devices.device_name',
                ],
                'page',
                max(1, $page),
            )
            ->through(fn (LoginEvent $event): array => $this->present($event, $currentDeviceId));
    }

    public function normalizeStatusFilter(?string $status): string
    {
        $normalized = strtolower(trim((string) $status));

        return in_array($normalized, self::KNOWN_FILTERS, true) ? $normalized : 'all';
    }

    private function baseQuery(User $user, string $status)
    {
        $query = LoginEvent::query()
            ->leftJoin('user_devices', 'user_devices.id', '=', 'login_events.user_device_id')
            ->where('login_events.user_id', $user->getKey())
            ->orderByDesc('login_events.created_at')
            ->orderByDesc('login_events.id');

        return match ($this->normalizeStatusFilter($status)) {
            'success' => $query->where('login_events.successful', true),
            'failure' => $query->where('login_events.successful', false),
            default => $query,
        };
    }

    private function present(LoginEvent $event, ?int $currentDeviceId): array
    {
        $createdAt = $event->created_at instanceof Carbon
            ? $event->created_at->copy()->timezone((string) config('app.timezone'))
            : null;
        $deviceId = (int) ($event->user_device_id ?? 0);

        return [
            'id' => (int) $event->getKey(),
            'successful' => (bool) $event->successful,
            'statusLabel' => $event->successful
                ? __('auth.login_history.status.success')
                : __('auth.login_history.status.failure'),
            'methodLabel' => $this->methodLabel((string) ($event->auth_method ?? '')),
            'reasonLabel' => $this->reasonLabel((string) ($event->failure_reason ?? '')),
            'deviceLabel' => $this->deviceLabel($event),
            'locationLabel' => trim((string) ($event->location_label ?? '')) !== ''
                ? (string) $event->location_label
                : __('profile.location_unavailable'),
            'isCurrentSession' => $currentDeviceId !== null && $deviceId > 0 && $deviceId === $currentDeviceId,
            'createdAt' => $createdAt?->toIso8601String(),
            'createdAtLabel' => $createdAt?->format('d.m.Y H:i'),
        ];
    }

    private function deviceLabel(LoginEvent $event): string
    {
        foreach ([$event->device_label, $event->getAttribute('device_name')] as $candidate) {
            $label = trim((string) $candidate);

            if ($label !== '') {
                return $label;
            }
        }

        return __('profile.unknown_device');
    }

    private function methodLabel(string $method): string
    {
        return in_array($method, self::KNOWN_METHODS, true)
            ? __('auth.login_history.methods.'.$method)
            : __('auth.login_history.methods.unknown');
    }

    private function reasonLabel(string $reason): ?string
    {
        if ($reason === '') {
            return null;
        }

        // Provider error codes are appended at runtime (google_provider_*), so an
        // unmatched reason must degrade to a generic label instead of leaking a key.
        $key = 'auth.login_history.reasons.'.$reason;
        $label = __($key);

        return $label === $key ? __('auth.login_history.reasons.unknown') : $label;
    }
}
