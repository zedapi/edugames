<?php

namespace App\Services\Auth;

use App\Models\User;

class LoginUserResolver
{
    public function __construct(private readonly UsernameService $usernames) {}

    public function resolve(string $login): ?User
    {
        $login = $this->clean($login);

        if ($login === '') {
            return null;
        }

        if (str_contains($login, '@')) {
            return User::query()->where('email', $login)->first();
        }

        $user = User::query()->where('username', $login)->first();

        if ($user !== null) {
            return $user;
        }

        $normalized = $this->usernames->normalize($login);

        return $normalized !== '' && $normalized !== $login
            ? User::query()->where('username', $normalized)->first()
            : null;
    }

    /**
     * O-134: the same lookup over closed accounts only. Separate from `resolve()` on purpose —
     * every live path must keep seeing a closed account as absent.
     */
    public function resolveClosed(string $login): ?User
    {
        $login = $this->clean($login);

        if ($login === '') {
            return null;
        }

        if (str_contains($login, '@')) {
            return User::onlyTrashed()->where('email', $login)->first();
        }

        $user = User::onlyTrashed()->where('username', $login)->first();

        if ($user !== null) {
            return $user;
        }

        $normalized = $this->usernames->normalize($login);

        return $normalized !== '' && $normalized !== $login
            ? User::onlyTrashed()->where('username', $normalized)->first()
            : null;
    }

    public function bucketKey(string $login): string
    {
        $user = $this->resolve($login);

        if ($user !== null) {
            return 'user:'.$user->getKey();
        }

        $login = $this->clean($login);

        if ($login === '' || str_contains($login, '@')) {
            return $login;
        }

        return $this->usernames->normalize($login) ?: $login;
    }

    private function clean(string $login): string
    {
        $login = strtolower(trim($login));

        if (str_starts_with($login, '@') && substr_count($login, '@') === 1) {
            $login = ltrim(substr($login, 1));
        }

        return $login;
    }
}
