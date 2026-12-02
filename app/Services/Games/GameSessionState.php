<?php

namespace App\Services\Games;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cache;

class GameSessionState
{
    public function get(Session $session, string $name): mixed
    {
        return $this->getIn($this->scope($session), $name);
    }

    public function put(Session $session, string $name, mixed $value, int $ttlSeconds): void
    {
        $this->putIn($this->scope($session), $name, $value, $ttlSeconds);
    }

    public function forget(Session $session, string $name): void
    {
        $this->forgetIn($this->scope($session), $name);
    }

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    public function exclusively(Session $session, string $name, callable $callback): mixed
    {
        return $this->exclusivelyIn($this->scope($session), $name, $callback);
    }

    public function scope(Session $session): string
    {
        $id = (string) $session->getId();

        return $id !== '' ? sha1($id) : 'none:'.bin2hex(random_bytes(16));
    }

    public function userScope(int $userId): string
    {
        return 'user:'.$userId;
    }

    public function getIn(string $scope, string $name): mixed
    {
        return Cache::get($this->key($scope, $name));
    }

    public function putIn(string $scope, string $name, mixed $value, int $ttlSeconds): void
    {
        Cache::put($this->key($scope, $name), $value, now()->addSeconds(max(1, $ttlSeconds)));
    }

    public function forgetIn(string $scope, string $name): void
    {
        Cache::forget($this->key($scope, $name));
    }

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    public function exclusivelyIn(string $scope, string $name, callable $callback): mixed
    {
        try {
            return Cache::lock($this->key($scope, $name).':lock', 5)->block(3, $callback);
        } catch (LockTimeoutException) {
            abort(response()->json(['ok' => false, 'error' => 'Too many requests'], 429));
        }
    }

    public function sessionLifetimeSeconds(): int
    {
        return max(60, (int) config('session.lifetime', 120) * 60);
    }

    private function key(string $scope, string $name): string
    {
        return 'games:session-state:'.$scope.':'.$name;
    }
}
