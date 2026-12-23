<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class AuthRateLimiterService
{
    public function __construct(private readonly LoginUserResolver $loginUsers) {}

    /**
     * IP-independent budget for one account. The two per-IP login limits are burned by a
     * spray from rotating addresses, and counting *requests* there would let a third party
     * lock the owner out — so this bucket counts failed credential checks only.
     */
    private const ACCOUNT_FAILURE_DECAY_SECONDS = 900;

    private const ACCOUNT_FAILURE_LIMIT = 20;

    /**
     * One account is one budget: the bucket is keyed on the row the login resolves to, so a
     * username, an e-mail and every spelling the login lookup folds onto that row share it.
     * An identifier that matches no row keeps its own bucket, on the normalized string.
     */
    public function accountFailureKey(string $login): string
    {
        return 'login.account|'.$this->loginUsers->bucketKey($login);
    }

    public function accountIsLockedOut(string $login): bool
    {
        return RateLimiter::tooManyAttempts($this->accountFailureKey($login), self::ACCOUNT_FAILURE_LIMIT);
    }

    public function recordFailedLogin(string $login): void
    {
        RateLimiter::hit($this->accountFailureKey($login), self::ACCOUNT_FAILURE_DECAY_SECONDS);
    }

    public function clearLogin(Request $request, ?User $user = null, ?string $login = null): void
    {
        $ip = $this->ipKey($request);

        // Never `login.ip`: it is the only cross-account ceiling, so clearing it on a
        // success lets one guess per account run without bound.
        $this->clearLimiterBuckets('auth.login', [
            $this->loginUserKey($ip, $login),
            $user ? 'login.user|'.$ip.'|user:'.$user->getKey() : null,
        ]);

        $this->clearKeys([
            $login !== null && trim($login) !== '' ? $this->accountFailureKey($login) : null,
            $user ? 'login.account|user:'.$user->getKey() : null,
        ]);

        $this->clearThrottleFlash($request);
    }

    public function clearRegister(Request $request, ?User $user = null): void
    {
        $ip = $this->ipKey($request);

        // Never `register.ip`: clearing it on each sign-up makes account creation from
        // one address unbounded.
        $this->clearLimiterBuckets('auth.register', [
            $user ? 'register.email|'.strtolower(trim((string) $user->email)) : null,
        ]);

        if ($user) {
            $this->clearLimiterBuckets('auth.register.verify', ['register.verify|'.$ip.'|'.$user->getKey()]);
            $this->clearLimiterBuckets('auth.register.resend', ['register.resend|'.$ip.'|'.$user->getKey()]);
        }

        $this->clearThrottleFlash($request);
    }

    public function clearPasswordReset(Request $request, ?User $user = null): void
    {
        $ip = $this->ipKey($request);
        // Never `password-reset.ip`, for the reason the two clears above carry.
        $requestKeys = [];

        if ($user) {
            $requestKeys[] = 'password-reset.user|'.$ip.'|'.strtolower(trim((string) $user->username));
            $requestKeys[] = 'password-reset.user|'.$ip.'|'.strtolower(trim((string) $user->email));

            $addressKey = hash('sha256', strtolower(trim((string) $user->email)));

            $this->clearLimiterBuckets('auth.password-reset.verify', [
                'password-reset.verify|'.$ip.'|'.$user->getKey(),
                'password-reset.verify|'.$ip.'|'.$addressKey,
            ]);
            $this->clearLimiterBuckets('auth.password-reset.resend', [
                'password-reset.resend|'.$ip.'|'.$user->getKey(),
                'password-reset.resend|'.$ip.'|'.$addressKey,
            ]);
            $this->clearLimiterBuckets('auth.password-reset.update', ['password-reset.update|'.$ip.'|'.$user->getKey()]);
        }

        $this->clearLimiterBuckets('auth.password-reset.request', $requestKeys);
        $this->clearThrottleFlash($request);
    }

    /**
     * ThrottleRequests stores a named limiter's counter under md5(limiter.key), so the raw
     * key that built the Limit clears nothing.
     *
     * @param  array<int, string|null>  $keys
     */
    private function clearLimiterBuckets(string $limiter, array $keys): void
    {
        $this->clearKeys(array_map(
            static fn (string $key): string => md5($limiter.$key),
            array_filter($keys),
        ));
    }

    /**
     * @param  array<int, string|null>  $keys
     */
    private function clearKeys(array $keys): void
    {
        foreach (array_unique(array_filter($keys)) as $key) {
            RateLimiter::clear($key);
        }
    }

    private function clearThrottleFlash(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $request->session()->forget('auth_throttle_until');
    }

    private function ipKey(Request $request): string
    {
        return $request->ip() ?: 'unknown';
    }

    private function loginUserKey(string $ip, ?string $login): ?string
    {
        $bucket = $this->loginUsers->bucketKey((string) $login);

        return $bucket !== '' ? 'login.user|'.$ip.'|'.$bucket : null;
    }
}
