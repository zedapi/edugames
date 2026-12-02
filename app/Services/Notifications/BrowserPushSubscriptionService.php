<?php

namespace App\Services\Notifications;

use App\Models\BrowserPushSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;

class BrowserPushSubscriptionService
{
    public function isConfigured(): bool
    {
        if (! (bool) config('edugames.notifications.browser_push.enabled', false)) {
            return false;
        }

        $subject = trim((string) config('edugames.notifications.browser_push.vapid.subject'));
        $publicKey = trim((string) config('edugames.notifications.browser_push.vapid.public_key'));
        $privateKey = trim((string) config('edugames.notifications.browser_push.vapid.private_key'));

        return $subject !== ''
            && ($this->isMailtoSubject($subject) || $this->isHttpsSubject($subject))
            && $publicKey !== ''
            && $privateKey !== '';
    }

    public function publicKey(): ?string
    {
        $key = trim((string) config('edugames.notifications.browser_push.vapid.public_key'));

        return $key !== '' ? $key : null;
    }

    public function upsert(
        User $user,
        array $payload,
        ?string $userAgent = null,
        ?int $userDeviceId = null,
    ): BrowserPushSubscription {
        $endpoint = trim((string) ($payload['endpoint'] ?? ''));
        $endpointHash = hash('sha256', $endpoint);
        $expiration = $this->expirationFromPayload($payload['expirationTime'] ?? null);

        return BrowserPushSubscription::query()->updateOrCreate(
            ['endpoint_hash' => $endpointHash],
            [
                'user_id' => $user->getKey(),
                'user_device_id' => $userDeviceId,
                'endpoint' => $endpoint,
                'public_key' => trim((string) data_get($payload, 'keys.p256dh')),
                'auth_token' => trim((string) data_get($payload, 'keys.auth')),
                'content_encoding' => trim((string) ($payload['contentEncoding'] ?? '')) ?: 'aes128gcm',
                'locale' => $user->preferredLocale(),
                'user_agent' => $this->normalizeUserAgent($userAgent),
                'expires_at' => $expiration,
                'last_seen_at' => now(),
                'failure_reason' => null,
                'last_failure_at' => null,
                'revoked_at' => null,
            ],
        );
    }

    public function revoke(User $user, string $endpoint): void
    {
        $endpoint = trim($endpoint);

        if ($endpoint === '') {
            return;
        }

        BrowserPushSubscription::query()
            ->where('user_id', $user->getKey())
            ->where('endpoint_hash', hash('sha256', $endpoint))
            ->update([
                'revoked_at' => now(),
                'last_seen_at' => now(),
            ]);
    }

    private function expirationFromPayload(mixed $value): ?CarbonImmutable
    {
        if (! is_numeric($value)) {
            return null;
        }

        $milliseconds = (int) $value;

        if ($milliseconds <= 0) {
            return null;
        }

        return CarbonImmutable::createFromTimestampMs($milliseconds);
    }

    private function normalizeUserAgent(?string $userAgent): ?string
    {
        $value = trim((string) $userAgent);

        return $value !== '' ? mb_substr($value, 0, 1000) : null;
    }

    private function isMailtoSubject(string $subject): bool
    {
        return str_starts_with(strtolower($subject), 'mailto:');
    }

    private function isHttpsSubject(string $subject): bool
    {
        return str_starts_with(strtolower($subject), 'https://');
    }
}
