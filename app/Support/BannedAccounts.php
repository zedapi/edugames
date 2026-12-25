<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final class BannedAccounts
{
    private const CACHE_KEY = 'accounts:banned-ids';

    private const CACHE_SECONDS = 60;

    /** @var list<int>|null */
    private ?array $ids = null;

    /**
     * @return list<int>
     */
    public function ids(): array
    {
        return $this->ids ??= $this->remembered() ?? $this->read();
    }

    public function has(?int $userId): bool
    {
        return $userId !== null && in_array($userId, $this->ids(), true);
    }

    public function cacheSuffix(): string
    {
        return $this->ids() === [] ? '' : ':b'.substr(sha1(implode(',', $this->ids())), 0, 12);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function exclude(Builder $query, string $ownerColumn): Builder
    {
        if ($this->ids() === []) {
            return $query;
        }

        return $query->where(fn (Builder $owner) => $owner
            ->whereNull($ownerColumn)
            ->orWhereNotIn($ownerColumn, $this->ids()));
    }

    public function forget(): void
    {
        $this->ids = null;

        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable $exception) {
            $this->logCacheFailure($exception);
        }
    }

    /**
     * @return list<int>|null
     */
    private function remembered(): ?array
    {
        try {
            return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn (): array => $this->read());
        } catch (Throwable $exception) {
            $this->logCacheFailure($exception);

            return null;
        }
    }

    /**
     * @return list<int>
     */
    private function read(): array
    {
        return User::withTrashed()->banned()->orderBy('id')->toBase()->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    private function logCacheFailure(Throwable $exception): void
    {
        Log::warning('accounts.banned_ids.cache_failed', ['exception' => $exception::class]);
    }
}
