<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\UserDevice;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class DeviceSessionService
{
    private const REVOKED_DEVICE_RETENTION_DAYS = 30;

    /**
     * Per-request memo of the current device, keyed by user id and session id, so the
     * header, the page body and the middleware do not each re-query the same row.
     * Bound `scoped` in AppServiceProvider, so the memo never outlives its request.
     *
     * @var array<string, \App\Models\UserDevice|null>
     */
    private array $currentDeviceMemo = [];

    public function __construct(
        private readonly IpLocationService $locations,
    ) {}

    public function syncCurrentSession(
        Request $request,
        ?User $user = null,
        ?bool $touchLastUsedAt = null,
        ?Carbon $signedInAt = null,
    ): ?UserDevice {
        $user ??= $request->user();
        $sessionId = $this->currentSessionId($request);

        if (! $user || $sessionId === '') {
            return null;
        }

        $userAgent = trim((string) $request->userAgent());
        $attributes = [
            'user_id' => $user->getKey(),
            'device_name' => $this->describeUserAgent($userAgent)['name'],
            'user_agent_hash' => $userAgent !== '' ? hash('sha256', $userAgent) : null,
            'ip_hash' => $request->ip() ? hash('sha256', $request->ip()) : null,
            'revoked_at' => null,
        ];

        if (($touchLastUsedAt ?? $this->requestCountsAsInteractiveActivity($request)) === true) {
            $attributes['last_used_at'] = now();
        }

        if ($signedInAt instanceof Carbon) {
            $attributes['signed_in_at'] = $signedInAt;
        }

        $device = $this->persistDevice($sessionId, $attributes);

        $this->currentDeviceMemo[$this->memoKey($user, $sessionId)] = $device;

        return $device;
    }

    public function currentDeviceForRequest(Request $request, ?User $user = null): ?UserDevice
    {
        $user ??= $request->user();

        if (! $user || ! $request->hasSession()) {
            return null;
        }

        $sessionId = $this->currentSessionId($request);

        if ($sessionId === '') {
            return null;
        }

        $key = $this->memoKey($user, $sessionId);

        if (array_key_exists($key, $this->currentDeviceMemo)) {
            return $this->currentDeviceMemo[$key];
        }

        return $this->currentDeviceMemo[$key] = UserDevice::query()
            ->where('user_id', $user->getKey())
            ->where('session_id', $sessionId)
            ->whereNull('revoked_at')
            ->first();
    }

    public function deviceNameForUserAgent(string $userAgent): string
    {
        return $this->describeUserAgent(trim($userAgent))['name'];
    }

    public function activeDeviceIdsForUser(User $user, Request $request): array
    {
        $currentSessionId = $this->currentSessionId($request);
        $activeSessions = $this->activeSessions($user);
        $devices = $this->reconcileActiveSessions($user, $activeSessions, $currentSessionId, now());

        return $activeSessions
            ->map(fn (object $session): ?int => $devices->get((string) $session->id)?->getKey())
            ->filter(fn (?int $deviceId): bool => $deviceId !== null)
            ->map(fn (int $deviceId): int => $deviceId)
            ->unique()
            ->values()
            ->all();
    }

    public function isCurrentSessionRevoked(Request $request, ?User $user = null, bool $exactSessionOnly = false): bool
    {
        $user ??= $request->user();
        $sessionId = $this->currentSessionId($request);

        if (! $user || $sessionId === '') {
            return false;
        }

        // Exact-only matching is safe solely with database sessions, where every
        // revocation path also deletes the session row server-side; on any other
        // driver the fingerprint clause stays on as the fail-closed kill switch.
        $matchFingerprint = ! ($exactSessionOnly && $this->usesDatabaseSessions());

        return UserDevice::query()
            ->where('user_id', $user->getKey())
            ->whereNotNull('revoked_at')
            ->where(function ($query) use ($request, $sessionId, $matchFingerprint): void {
                $query->where('session_id', $sessionId);

                if (! $matchFingerprint) {
                    return;
                }

                $userAgentHash = $this->requestUserAgentHash($request);
                $ipHash = $this->requestIpHash($request);

                if ($userAgentHash !== null && $ipHash !== null) {
                    $query->orWhere(function ($fingerprint) use ($sessionId, $userAgentHash, $ipHash): void {
                        $fingerprint
                            ->where('user_agent_hash', $userAgentHash)
                            ->where('ip_hash', $ipHash)
                            ->where('session_id', '!=', $sessionId);
                    });
                }
            })
            ->exists();
    }

    public function listForUser(User $user, ?Request $request = null): array
    {
        $currentSessionId = $request ? $this->currentSessionId($request) : '';
        $currentRequestAt = now();
        $activeSessions = $this->activeSessions($user);
        $this->pruneDormantDevices($user, $activeSessions, $currentSessionId);
        $deviceMap = $this->reconcileActiveSessions($user, $activeSessions, $currentSessionId, $currentRequestAt);

        $devices = $activeSessions
            ->map(function (object $session) use ($currentSessionId, $currentRequestAt, $deviceMap): array {
                $sessionId = (string) $session->id;
                $isCurrent = $currentSessionId !== '' && hash_equals($currentSessionId, $sessionId);
                $device = $deviceMap->get($sessionId);
                $sessionActivityAt = $this->sessionActivityAt($session);
                $lastUsedAt = $isCurrent
                    ? $currentRequestAt->copy()
                    : ($device?->last_used_at && $device->last_used_at->gt($sessionActivityAt)
                        ? $device->last_used_at->copy()
                        : $sessionActivityAt);

                return $this->devicePayloadFromSession(
                    $device,
                    (string) ($session->user_agent ?? ''),
                    (string) ($session->ip_address ?? ''),
                    $lastUsedAt,
                    $isCurrent,
                );
            })
            ->values();

        if ($request && $currentSessionId !== '' && ! $devices->contains(fn (array $device) => $device['isCurrent'])) {
            $device = UserDevice::query()
                ->where('user_id', $user->getKey())
                ->where('session_id', $currentSessionId)
                ->first();

            if (! $device) {
                $device = $this->syncCurrentSession($request, $user);
            }

            if ($device) {
                $devices->prepend($this->devicePayloadFromSession(
                    $device,
                    trim((string) $request->userAgent()),
                    (string) $request->ip(),
                    $device->last_used_at ?: $currentRequestAt->copy(),
                    true,
                ));
            }
        }

        return [
            'current' => $devices->firstWhere('isCurrent', true),
            'others' => $devices
                ->reject(fn (array $device) => $device['isCurrent'])
                ->values()
                ->all(),
        ];
    }

    public function revoke(User $user, int $deviceId, Request $request): void
    {
        $device = UserDevice::query()
            ->where('user_id', $user->getKey())
            ->whereNull('revoked_at')
            ->find($deviceId);

        if (! $device) {
            throw (new ModelNotFoundException)->setModel(UserDevice::class, [$deviceId]);
        }

        $currentSessionId = $this->currentSessionId($request);

        if ($currentSessionId !== '' && $device->session_id && hash_equals($currentSessionId, (string) $device->session_id)) {
            throw new DomainException('current_device');
        }

        if (! $this->usesDatabaseSessions()) {
            throw new RuntimeException('session_driver_unsupported');
        }

        if ($device->session_id) {
            $this->sessionTable()
                ->where('id', $device->session_id)
                ->where('user_id', $user->getKey())
                ->delete();
        }

        $device->forceFill([
            'revoked_at' => now(),
        ])->save();

        // Rotate the remember-me token so a stolen recaller cookie for the
        // revoked device cannot silently re-authenticate from a different IP.
        // The token is per-user, so this also drops remember-me on the user's
        // other devices; their active sessions are unaffected.
        $this->rotateRememberToken($user);
    }

    public function revokeCurrentSession(Request $request, ?User $user = null): void
    {
        $user ??= $request->user();
        $sessionId = $this->currentSessionId($request);

        if (! $user || $sessionId === '') {
            return;
        }

        UserDevice::query()
            ->where('user_id', $user->getKey())
            ->where('session_id', $sessionId)
            ->update([
                'last_used_at' => now(),
                'revoked_at' => now(),
            ]);

        $this->forgetCurrentDeviceMemo($user);

        if ($this->usesDatabaseSessions()) {
            $this->sessionTable()
                ->where('id', $sessionId)
                ->where('user_id', $user->getKey())
                ->delete();
        }
    }

    public function revokeOtherSessions(User $user, Request $request): void
    {
        $currentSessionId = $this->currentSessionId($request);

        UserDevice::query()
            ->where('user_id', $user->getKey())
            ->when(
                $currentSessionId !== '',
                fn ($query) => $query->where('session_id', '!=', $currentSessionId)
            )
            ->when(
                $currentSessionId === '',
                fn ($query) => $query->whereNotNull('session_id')
            )
            ->update([
                'revoked_at' => now(),
            ]);

        // Same reasoning as revoke(): a stolen recaller cookie on a signed-out
        // device must not re-authenticate from a different IP after the owner
        // ends every other session. Rotate before the driver check so it also
        // applies to non-database sessions; the current session keeps its cookie.
        $this->rotateRememberToken($user);

        if (! $this->usesDatabaseSessions()) {
            return;
        }

        $this->sessionTable()
            ->where('user_id', $user->getKey())
            ->when(
                $currentSessionId !== '',
                fn ($query) => $query->where('id', '!=', $currentSessionId)
            )
            ->delete();
    }

    public function revokeAllSessionsForUser(User $user): void
    {
        UserDevice::query()
            ->where('user_id', $user->getKey())
            ->update([
                'revoked_at' => now(),
            ]);

        $this->forgetCurrentDeviceMemo($user);

        $this->rotateRememberToken($user);

        if (! $this->usesDatabaseSessions()) {
            return;
        }

        $this->sessionTable()
            ->where('user_id', $user->getKey())
            ->delete();
    }

    private function rotateRememberToken(User $user): void
    {
        $user->forceFill([
            'remember_token' => Str::random(60),
        ])->save();
    }

    public function clearRevokedFingerprintForCurrentRequest(Request $request, ?User $user = null): void
    {
        $user ??= $request->user();
        $userAgentHash = $this->requestUserAgentHash($request);
        $ipHash = $this->requestIpHash($request);

        if (! $user || $userAgentHash === null || $ipHash === null) {
            return;
        }

        // Never DELETE: it cascades the alert audience snapshot away.
        UserDevice::query()
            ->where('user_id', $user->getKey())
            ->whereNotNull('revoked_at')
            ->where('user_agent_hash', $userAgentHash)
            ->where('ip_hash', $ipHash)
            ->update([
                'user_agent_hash' => null,
                'ip_hash' => null,
            ]);
    }

    private function activeSessions(User $user): Collection
    {
        if (! $this->usesDatabaseSessions()) {
            return collect();
        }

        $cutoff = now()
            ->subMinutes(max(1, (int) config('session.lifetime', 120)))
            ->timestamp;

        return $this->sessionTable()
            ->where('user_id', $user->getKey())
            ->where('last_activity', '>=', $cutoff)
            ->orderByDesc('last_activity')
            ->get([
                'id',
                'ip_address',
                'user_agent',
                'last_activity',
            ]);
    }

    private function reconcileActiveSessions(
        User $user,
        Collection $activeSessions,
        string $currentSessionId = '',
        ?Carbon $currentRequestAt = null,
    ): Collection {
        if ($activeSessions->isEmpty()) {
            return collect();
        }

        $currentRequestAt ??= now();

        $sessionIds = $activeSessions
            ->pluck('id')
            ->filter()
            ->map(fn ($id) => (string) $id)
            ->values();

        $devices = UserDevice::query()
            ->where('user_id', $user->getKey())
            ->whereIn('session_id', $sessionIds)
            ->get()
            ->keyBy(fn (UserDevice $device) => (string) $device->session_id);

        foreach ($activeSessions as $session) {
            $userAgent = trim((string) ($session->user_agent ?? ''));
            $sessionId = (string) $session->id;
            $isCurrent = $currentSessionId !== '' && hash_equals($currentSessionId, $sessionId);
            $attributes = [
                'user_id' => $user->getKey(),
                'device_name' => $this->describeUserAgent($userAgent)['name'],
                'user_agent_hash' => $userAgent !== '' ? hash('sha256', $userAgent) : null,
                'ip_hash' => $session->ip_address ? hash('sha256', (string) $session->ip_address) : null,
                'revoked_at' => null,
            ];
            $existing = $devices->get($sessionId);

            if ($isCurrent) {
                $attributes['last_used_at'] = $currentRequestAt->copy();
            } elseif (! $existing?->last_used_at) {
                $attributes['last_used_at'] = $this->sessionActivityAt($session);
            }

            if ($existing && ! $this->deviceNeedsSync($existing, $attributes, $isCurrent)) {
                continue;
            }

            $device = $this->persistDevice($sessionId, $attributes);

            $devices->put($sessionId, $device);
        }

        return $devices;
    }

    private function pruneDormantDevices(User $user, Collection $activeSessions, string $currentSessionId = ''): void
    {
        $activeSessionIds = $activeSessions
            ->pluck('id')
            ->filter()
            ->map(fn ($id) => (string) $id)
            ->when(
                $currentSessionId !== '',
                fn (Collection $collection) => $collection->push($currentSessionId),
            )
            ->unique()
            ->values()
            ->all();

        $cutoff = now()->subMinutes(max(30, (int) config('session.lifetime', 120) + 30));
        $revokedCutoff = now()->subDays(self::REVOKED_DEVICE_RETENTION_DAYS);

        // Expired sessions are closed, not deleted. Deleting the row cascades
        // into the notification audience snapshot and nulls the login audit
        // link, which silently erases history the owner is entitled to see.
        UserDevice::query()
            ->where('user_id', $user->getKey())
            ->when(
                $activeSessionIds !== [],
                fn ($query) => $query->whereNotIn('session_id', $activeSessionIds),
            )
            ->whereNull('revoked_at')
            ->where('last_used_at', '<', $cutoff)
            ->update([
                'revoked_at' => now(),
            ]);

        UserDevice::query()
            ->where('user_id', $user->getKey())
            ->when(
                $activeSessionIds !== [],
                fn ($query) => $query->whereNotIn('session_id', $activeSessionIds),
            )
            ->whereNotNull('revoked_at')
            ->where('revoked_at', '<', $revokedCutoff)
            ->delete();
    }

    private function devicePayloadFromSession(
        UserDevice $device,
        string $userAgent,
        string $ipAddress,
        Carbon $lastUsedAt,
        bool $isCurrent,
    ): array {
        $details = $this->describeUserAgent($userAgent);
        $name = $details['name'];

        if ($details['browserLabel'] === null && $details['platformLabel'] === null && $device->device_name) {
            $name = $device->device_name;
        }

        return [
            'id' => (int) $device->getKey(),
            'name' => $name,
            'platform' => $details['platform'],
            'platformLabel' => $details['platformLabel'],
            'browser' => $details['browser'],
            'browserLabel' => $details['browserLabel'],
            'type' => $details['type'],
            'isCurrent' => $isCurrent,
            'signedInAt' => $device->signed_in_at?->toIso8601String(),
            'signedInLabel' => $device->signed_in_at?->format('d.m.Y H:i'),
            'lastUsedAt' => $lastUsedAt->toIso8601String(),
            'lastUsedLabel' => $lastUsedAt->format('d.m.Y H:i'),
            'lastSeenLabel' => $this->lastSeenLabel($lastUsedAt),
            'locationLabel' => $this->locations->label($ipAddress),
            'ipAddress' => $this->presentIp($ipAddress),
        ];
    }

    private function describeUserAgent(string $userAgent): array
    {
        $normalized = Str::lower(trim($userAgent));

        if ($normalized === '') {
            return [
                'name' => __('profile.unknown_device'),
                'platform' => null,
                'platformLabel' => null,
                'browser' => null,
                'browserLabel' => null,
                'type' => 'desktop',
            ];
        }

        [$platform, $platformVersion] = $this->platformDetails($normalized);
        [$browser, $browserVersion] = $this->browserDetails($normalized);

        $type = match (true) {
            str_contains($normalized, 'ipad'), str_contains($normalized, 'tablet') => 'tablet',
            str_contains($normalized, 'mobile'), str_contains($normalized, 'iphone'), str_contains($normalized, 'android') => 'mobile',
            default => 'desktop',
        };

        $platformLabel = trim(implode(' ', array_filter([$platform, $platformVersion])));
        $browserLabel = trim(implode(' ', array_filter([$browser, $browserVersion])));
        $name = match (true) {
            $browserLabel !== '' && $platformLabel !== '' => __('profile.device_name_with_platform', [
                'browser' => $browserLabel,
                'platform' => $platformLabel,
            ]),
            $browserLabel !== '' => $browserLabel,
            $platformLabel !== '' => $platformLabel,
            default => __('profile.unknown_device'),
        };

        return [
            'name' => $name,
            'platform' => $platform,
            'platformLabel' => $platformLabel !== '' ? $platformLabel : null,
            'browser' => $browser,
            'browserLabel' => $browserLabel !== '' ? $browserLabel : null,
            'type' => $type,
        ];
    }

    private function platformDetails(string $normalized): array
    {
        return match (true) {
            preg_match('/iphone os ([0-9_]+)/', $normalized, $matches) === 1 => ['iOS', str_replace('_', '.', $matches[1])],
            preg_match('/ipad; cpu os ([0-9_]+)/', $normalized, $matches) === 1 => ['iPadOS', str_replace('_', '.', $matches[1])],
            preg_match('/android ([0-9.]+)/', $normalized, $matches) === 1 => ['Android', $matches[1]],
            preg_match('/windows nt ([0-9.]+)/', $normalized, $matches) === 1 => ['Windows', $this->windowsVersion($matches[1])],
            preg_match('/mac os x ([0-9_]+)/', $normalized, $matches) === 1 => ['macOS', str_replace('_', '.', $matches[1])],
            str_contains($normalized, 'macintosh') => ['macOS', null],
            str_contains($normalized, 'linux') => ['Linux', null],
            default => [null, null],
        };
    }

    private function browserDetails(string $normalized): array
    {
        return match (true) {
            preg_match('/edg\\/([0-9.]+)/', $normalized, $matches) === 1 => ['Edge', $this->majorMinorVersion($matches[1])],
            preg_match('/opr\\/([0-9.]+)/', $normalized, $matches) === 1 => ['Opera', $this->majorMinorVersion($matches[1])],
            preg_match('/chrome\\/([0-9.]+)/', $normalized, $matches) === 1 && ! str_contains($normalized, 'edg/') && ! str_contains($normalized, 'opr/') => ['Chrome', $this->majorMinorVersion($matches[1])],
            preg_match('/firefox\\/([0-9.]+)/', $normalized, $matches) === 1 => ['Firefox', $this->majorMinorVersion($matches[1])],
            preg_match('/version\\/([0-9.]+).*safari\\//', $normalized, $matches) === 1 && ! str_contains($normalized, 'chrome/') => ['Safari', $this->majorMinorVersion($matches[1])],
            default => [null, null],
        };
    }

    private function windowsVersion(string $version): ?string
    {
        return match ($version) {
            '10.0' => null,
            '6.3' => '8.1',
            '6.2' => '8',
            '6.1' => '7',
            default => null,
        };
    }

    private function majorMinorVersion(string $version): ?string
    {
        $version = trim($version);

        if ($version === '') {
            return null;
        }

        $parts = array_slice(explode('.', $version), 0, 2);

        return implode('.', $parts);
    }

    /**
     * The account owner sees their own session addresses in full, the way
     * GitHub, Google, and Telegram present them: a masked address cannot be
     * matched against a network the owner recognises. Stored audit rows and
     * outgoing notifications keep hashing or omitting the address.
     */
    private function presentIp(string $ipAddress): ?string
    {
        $ipAddress = trim($ipAddress);

        if ($ipAddress === '' || ! filter_var($ipAddress, FILTER_VALIDATE_IP)) {
            return null;
        }

        return $ipAddress;
    }

    private function memoKey(User $user, string $sessionId): string
    {
        return $user->getKey().'|'.$sessionId;
    }

    /**
     * Revoking the current session must not leave the memo answering with the row it
     * just revoked: an absent device is the safe answer, a stale present one is not.
     */
    private function forgetCurrentDeviceMemo(User $user): void
    {
        $prefix = $user->getKey().'|';

        foreach (array_keys($this->currentDeviceMemo) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->currentDeviceMemo[$key]);
            }
        }
    }

    private function currentSessionId(Request $request): string
    {
        // A route outside the session stack can still authenticate from the remember
        // cookie, and dereferencing the store there is a 500 rather than a denial.
        if (! $request->hasSession()) {
            return '';
        }

        return trim((string) $request->session()->getId());
    }

    private function requestCountsAsInteractiveActivity(Request $request): bool
    {
        $method = strtoupper((string) $request->getMethod());
        $xhr = strtolower((string) $request->headers->get('X-Requested-With', ''));
        $fetchMode = strtolower((string) $request->headers->get('Sec-Fetch-Mode', ''));

        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return true;
        }

        if (in_array($method, ['GET', 'HEAD'], true) && ($xhr === 'xmlhttprequest' || $request->expectsJson())) {
            return false;
        }

        if ($fetchMode !== '' && $fetchMode !== 'navigate' && in_array($method, ['GET', 'HEAD'], true)) {
            return false;
        }

        return true;
    }

    private function requestUserAgentHash(Request $request): ?string
    {
        $userAgent = trim((string) $request->userAgent());

        return $userAgent !== '' ? hash('sha256', $userAgent) : null;
    }

    private function requestIpHash(Request $request): ?string
    {
        $ipAddress = trim((string) ($request->ip() ?: ''));

        return $ipAddress !== '' ? hash('sha256', $ipAddress) : null;
    }

    private function sessionActivityAt(object $session): Carbon
    {
        return Carbon::createFromTimestamp((int) $session->last_activity, date_default_timezone_get());
    }

    private function lastSeenLabel(Carbon $lastUsedAt): string
    {
        $seconds = max(0, (int) $lastUsedAt->diffInSeconds(now()));

        if ($seconds < 60) {
            return __('profile.just_now');
        }

        if ($seconds < 3600) {
            return trans_choice('profile.minutes_ago', intdiv($seconds, 60), ['count' => intdiv($seconds, 60)]);
        }

        if ($seconds < 86400) {
            return trans_choice('profile.hours_ago', intdiv($seconds, 3600), ['count' => intdiv($seconds, 3600)]);
        }

        if ($seconds < 2592000) {
            return trans_choice('profile.days_ago', intdiv($seconds, 86400), ['count' => intdiv($seconds, 86400)]);
        }

        if ($seconds < 31536000) {
            return trans_choice('profile.months_ago', max(1, intdiv($seconds, 2592000)), ['count' => max(1, intdiv($seconds, 2592000))]);
        }

        return trans_choice('profile.years_ago', max(1, intdiv($seconds, 31536000)), ['count' => max(1, intdiv($seconds, 31536000))]);
    }

    private function persistDevice(string $sessionId, array $attributes): UserDevice
    {
        $device = UserDevice::query()->firstOrNew([
            'session_id' => $sessionId,
        ]);

        try {
            $device->forceFill($attributes)->save();

            return $device;
        } catch (QueryException) {
            $device = UserDevice::query()
                ->where('session_id', $sessionId)
                ->firstOrFail();

            $device->forceFill($attributes)->save();

            return $device;
        }
    }

    private function deviceNeedsSync(UserDevice $device, array $attributes, bool $isCurrent): bool
    {
        if ($device->user_id !== $attributes['user_id']) {
            return true;
        }

        if ($device->device_name !== $attributes['device_name']) {
            return true;
        }

        if ($device->user_agent_hash !== $attributes['user_agent_hash']) {
            return true;
        }

        if ($device->ip_hash !== $attributes['ip_hash']) {
            return true;
        }

        if ($device->revoked_at !== null) {
            return true;
        }

        if (! array_key_exists('last_used_at', $attributes)) {
            return false;
        }

        $expectedLastUsedAt = $attributes['last_used_at'];
        $actualLastUsedAt = $device->last_used_at;

        if (! $actualLastUsedAt) {
            return true;
        }

        if ($isCurrent) {
            return false;
        }

        return $actualLastUsedAt->getTimestamp() !== $expectedLastUsedAt->getTimestamp();
    }

    private function usesDatabaseSessions(): bool
    {
        return config('session.driver') === 'database';
    }

    private function sessionTable(): Builder
    {
        return DB::connection(config('session.connection'))
            ->table((string) config('session.table', 'sessions'));
    }
}
