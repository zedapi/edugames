<?php

namespace App\Services\Auth;

use App\Jobs\SendSignInAlertMailJob;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserKnownDevice;
use App\Support\Localization;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;

class KnownDeviceSignInService
{
    private const REQUEST_TOKEN_ATTRIBUTE = 'auth.known_device_token';

    private const MESSAGE_KEY = 'notifications.account.new_device_message';

    private const TITLE_KEY = 'notifications.account.new_device_title';

    private const KNOWN_MESSAGE_KEY = 'notifications.account.known_device_message';

    private const KNOWN_TITLE_KEY = 'notifications.account.known_device_title';

    /**
     * Silent session resumption on a browser profile the account already trusts
     * is not a new authentication, so it never raises an account alert.
     */
    private const SILENT_METHODS = ['remember_cookie'];

    public function __construct(
        private readonly IpLocationService $locations,
        private readonly DeviceSessionService $devices,
    ) {}

    public function review(
        Request $request,
        User $user,
        UserDevice $session,
        bool $initialRegistration = false,
        ?string $authMethod = null,
    ): void {
        $tokenHash = hash('sha256', $this->deviceToken($request));
        $userAgent = trim((string) $request->userAgent());
        $ipAddress = trim((string) $request->ip());
        $ipHash = $ipAddress !== '' ? hash('sha256', $ipAddress) : null;
        $now = now();

        $alert = DB::transaction(function () use (
            $request,
            $user,
            $session,
            $initialRegistration,
            $authMethod,
            $tokenHash,
            $userAgent,
            $ipHash,
            $now,
        ): ?array {
            $known = UserKnownDevice::query()->firstOrCreate(
                [
                    'user_id' => $user->getKey(),
                    'recognition_hash' => $tokenHash,
                ],
                [
                    'fingerprint' => $tokenHash,
                    'device_name' => $session->device_name,
                    'user_agent_hash' => $userAgent !== '' ? hash('sha256', $userAgent) : null,
                    'last_ip_hash' => $ipHash,
                    'last_user_device_id' => $session->getKey(),
                    'first_seen_at' => $now,
                    'last_seen_at' => $now,
                ],
            );

            $isNewDevice = $known->wasRecentlyCreated;
            $previousIpHash = $isNewDevice ? $ipHash : $known->last_ip_hash;

            if (! $isNewDevice) {
                $known->forceFill([
                    'device_name' => $session->device_name,
                    'user_agent_hash' => $userAgent !== '' ? hash('sha256', $userAgent) : null,
                    'last_ip_hash' => $ipHash ?? $known->last_ip_hash,
                    'last_user_device_id' => $session->getKey(),
                    'last_seen_at' => $now,
                ])->save();
            }

            if ($initialRegistration) {
                return null;
            }

            if (! $isNewDevice && in_array((string) $authMethod, self::SILENT_METHODS, true)) {
                return null;
            }

            $isNewLocation = ! $isNewDevice
                && $ipHash !== null
                && $previousIpHash !== null
                && ! hash_equals($previousIpHash, $ipHash);

            if (! $isNewDevice && ! $isNewLocation) {
                return null;
            }

            $targetDeviceIds = collect($this->devices->activeDeviceIdsForUser($user, $request))
                ->reject(fn (int $deviceId): bool => $deviceId === $session->getKey())
                ->values()
                ->all();

            return [
                'context' => $this->notify($request, $user, $session, $targetDeviceIds, $now, $isNewDevice),
                'is_new_device' => $isNewDevice,
            ];
        });

        if ($alert === null) {
            return;
        }

        // Outside the transaction, so a rolled back alert never reaches the inbox, and on the
        // queue, so a slow mail provider never holds the sign-in response.
        SendSignInAlertMailJob::dispatch((int) $user->getKey(), $alert['context'], (bool) $alert['is_new_device']);
    }

    /**
     * @return array<string, string>
     */
    private function notify(
        Request $request,
        User $user,
        UserDevice $session,
        array $targetDeviceIds,
        Carbon $now,
        bool $isNewDevice,
    ): array {
        $locale = $user->preferredLocale();
        $previousLocale = app()->getLocale();

        try {
            App::setLocale($locale);
            $deviceLabel = $this->devices->deviceNameForUserAgent((string) $request->userAgent());
            $locationLabel = $this->locations->label((string) $request->ip())
                ?: __('profile.location_unavailable');
            $unknownDevice = __('profile.unknown_device');
        } finally {
            App::setLocale($previousLocale);
        }

        $replacements = [
            'device' => $deviceLabel ?: $unknownDevice,
            'location' => $this->originLabel((string) $request->ip(), $locationLabel),
            'time' => $now->copy()->timezone((string) config('app.timezone'))->format('d.m.Y H:i'),
        ];
        $params = $replacements + [
            'delivery' => [
                'browser_push' => true,
                'telegram' => true,
            ],
            'security' => [
                'signed_in_at' => $now->toIso8601String(),
                'user_device_id' => $session->getKey(),
            ],
        ];

        $titleKey = $isNewDevice ? self::TITLE_KEY : self::KNOWN_TITLE_KEY;
        $messageKey = $isNewDevice ? self::MESSAGE_KEY : self::KNOWN_MESSAGE_KEY;

        $notification = Notification::query()->create([
            'sender_type' => Notification::SENDER_TYPE_SYSTEM,
            'type' => $isNewDevice ? 'warning' : 'info',
            'title' => __($titleKey, $replacements, $locale),
            'message' => __($messageKey, $replacements, $locale),
            'message_key' => $messageKey,
            'params' => $params,
            'link' => url(Localization::path('/profile', $locale)).'#sessions',
            'created_at' => $now,
        ]);

        $recipient = NotificationRecipient::query()->create([
            'notification_id' => $notification->getKey(),
            'user_id' => $user->getKey(),
            'origin_user_device_id' => $session->getKey(),
            'session_targeted' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($targetDeviceIds !== []) {
            DB::table('notification_recipient_session_targets')->insert(
                collect($targetDeviceIds)
                    ->map(fn (int $deviceId): array => [
                        'notification_recipient_id' => $recipient->getKey(),
                        'user_device_id' => $deviceId,
                    ])
                    ->all(),
            );
        }

        return $replacements;
    }

    private function originLabel(string $ipAddress, string $locationLabel): string
    {
        $network = $this->maskedNetwork($ipAddress);

        if ($network === null) {
            return $locationLabel;
        }

        return $locationLabel !== '' ? $locationLabel.' ('.$network.')' : $network;
    }

    /**
     * Only the network prefix may leave the request: the stored and forwarded
     * alert never carries the raw address.
     */
    private function maskedNetwork(string $ipAddress): ?string
    {
        $ipAddress = trim($ipAddress);

        if (filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $octets = explode('.', $ipAddress);

            return $octets[0].'.'.$octets[1].'.'.$octets[2].'.x';
        }

        if (filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }

        $packed = inet_pton($ipAddress);

        if ($packed === false) {
            return null;
        }

        $groups = unpack('n*', $packed);

        if ($groups === false) {
            return null;
        }

        return sprintf('%x:%x:%x::x', $groups[1], $groups[2], $groups[3]);
    }

    private function deviceToken(Request $request): string
    {
        $existing = $this->existingDeviceToken($request);

        if ($existing !== null) {
            return $existing;
        }

        $cookieName = (string) config('edugames.auth.known_device_cookie.name', 'edugames_known_device');

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $request->attributes->set(self::REQUEST_TOKEN_ATTRIBUTE, $token);

        Cookie::queue(cookie(
            $cookieName,
            $token,
            max(1, (int) config('edugames.auth.known_device_cookie.minutes', 525600)),
            '/',
            config('session.domain'),
            // Secure follows the transport: over plain HTTP the browser drops a
            // Secure cookie, which would re-issue a token on every sign-in and
            // make an already-trusted browser look brand new.
            $request->isSecure(),
            true,
            false,
            'lax',
        ));

        return $token;
    }

    private function existingDeviceToken(Request $request): ?string
    {
        $requestToken = trim((string) $request->attributes->get(self::REQUEST_TOKEN_ATTRIBUTE, ''));

        if ($this->isValidToken($requestToken)) {
            return $requestToken;
        }

        $cookieName = (string) config('edugames.auth.known_device_cookie.name', 'edugames_known_device');
        $cookieToken = trim((string) $request->cookie($cookieName, ''));

        if ($this->isValidToken($cookieToken)) {
            $request->attributes->set(self::REQUEST_TOKEN_ATTRIBUTE, $cookieToken);

            return $cookieToken;
        }

        return null;
    }

    private function isValidToken(string $token): bool
    {
        return strlen($token) === 43
            && preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1;
    }
}
