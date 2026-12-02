<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Cookie\QueueingFactory as CookieJar;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

class RememberCookieLifetime
{
    private const VERSION = 1;

    private const DEFAULT_GUARD = 'web';

    public function __construct(
        private readonly CookieJar $cookies,
    ) {}

    public function issue(SessionGuard $guard, User $user, int $minutes): bool
    {
        $recaller = $this->queuedRecaller($guard);

        if (! $recaller instanceof Cookie) {
            return false;
        }

        $issuedAt = now()->timestamp;
        $payload = json_encode([
            'version' => self::VERSION,
            'user_id' => (string) $user->getAuthIdentifier(),
            'issued_at' => $issuedAt,
            'expires_at' => $issuedAt + ($minutes * 60),
            'recaller_fingerprint' => $this->fingerprint($recaller->getValue()),
        ]);

        if (! is_string($payload)) {
            return false;
        }

        $this->cookies->queue($this->cookies->make(
            $this->markerName($guard),
            $payload,
            $minutes,
            $recaller->getPath(),
            $recaller->getDomain(),
            $recaller->isSecure(),
            true,
            false,
            $recaller->getSameSite(),
        ));

        return true;
    }

    public function rejectInvalid(Request $request, SessionGuard $guard): void
    {
        $recallerName = $guard->getRecallerName();
        $markerName = $this->markerName($guard);
        $recaller = trim((string) $request->cookies->get($recallerName, ''));

        if ($recaller === '' || $this->validMarker($request, $recaller, $markerName)) {
            return;
        }

        $request->cookies->remove($recallerName);
        $request->cookies->remove($markerName);
        $this->cookies->queue($this->cookies->forget(
            $recallerName,
            (string) config('session.path', '/'),
            config('session.domain'),
        ));
        $this->cookies->queue($this->cookies->forget(
            $markerName,
            (string) config('session.path', '/'),
            config('session.domain'),
        ));
    }

    public function requestFingerprint(Request $request, SessionGuard $guard): ?string
    {
        $recaller = trim((string) $request->cookies->get($guard->getRecallerName(), ''));

        return $recaller !== '' ? $this->fingerprint($recaller) : null;
    }

    public function markerName(SessionGuard $guard): string
    {
        $base = (string) config('edugames.auth.remember_lifetime_cookie', 'edugames_remember_lifetime');

        return $guard->name === self::DEFAULT_GUARD ? $base : $base.'_'.$guard->name;
    }

    private function validMarker(Request $request, string $recaller, string $markerName): bool
    {
        $marker = json_decode((string) $request->cookies->get($markerName, ''), true);

        if (! is_array($marker)) {
            return false;
        }

        $issuedAt = filter_var($marker['issued_at'] ?? null, FILTER_VALIDATE_INT);
        $expiresAt = filter_var($marker['expires_at'] ?? null, FILTER_VALIDATE_INT);
        $userId = (string) ($marker['user_id'] ?? '');
        $fingerprint = (string) ($marker['recaller_fingerprint'] ?? '');
        $recallerUserId = explode('|', $recaller, 2)[0];
        $maximumLifetime = max(1, (int) config('edugames.security.remember_me_days', 30)) * 86400;
        $now = now()->timestamp;

        return ($marker['version'] ?? null) === self::VERSION
            && is_int($issuedAt)
            && is_int($expiresAt)
            && $issuedAt > 0
            && $issuedAt <= $now + 60
            && $expiresAt >= $issuedAt
            && $expiresAt >= $now
            && $expiresAt - $issuedAt <= $maximumLifetime
            && $userId !== ''
            && hash_equals($userId, $recallerUserId)
            && $fingerprint !== ''
            && hash_equals($fingerprint, $this->fingerprint($recaller));
    }

    private function queuedRecaller(SessionGuard $guard): ?Cookie
    {
        foreach (array_reverse($this->cookies->getQueuedCookies()) as $cookie) {
            if ($cookie->getName() === $guard->getRecallerName()) {
                return $cookie;
            }
        }

        return null;
    }

    private function fingerprint(string $recaller): string
    {
        return hash_hmac('sha256', $recaller, (string) config('app.key'));
    }
}
