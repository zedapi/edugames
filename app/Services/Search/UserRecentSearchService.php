<?php

namespace App\Services\Search;

use App\Models\User;
use App\Models\UserRecentSearch;
use App\Support\Localization;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class UserRecentSearchService
{
    public const DEFAULT_LIMIT = 5;

    public const MAX_LIMIT = 10;

    public const MAX_ENTRIES = 20;

    /**
     * @return array<int, string>
     */
    public function list(User $user, string $locale, int $limit = self::DEFAULT_LIMIT): array
    {
        try {
            return UserRecentSearch::query()
                ->where('user_id', $user->getKey())
                ->where('locale', $this->normalizeLocale($locale))
                ->orderByDesc('last_used_at')
                ->orderByDesc('id')
                ->limit($this->normalizeLimit($limit))
                ->pluck('query')
                ->map(fn (mixed $query): string => (string) $query)
                ->all();
        } catch (QueryException $exception) {
            if ($this->isMissingRecentSearchTable($exception)) {
                return [];
            }

            throw $exception;
        }
    }

    /**
     * @return array<int, string>
     */
    public function remember(User $user, ?string $query, string $locale): array
    {
        $normalizedQuery = $this->normalizeQuery($query);
        $normalizedLocale = $this->normalizeLocale($locale);

        if ($normalizedQuery === null) {
            return $this->list($user, $normalizedLocale);
        }

        $timestamp = now();
        $queryHash = sha1(mb_strtolower($normalizedQuery));

        try {
            DB::transaction(function () use ($user, $normalizedLocale, $normalizedQuery, $queryHash, $timestamp): void {
                UserRecentSearch::query()
                    ->where('user_id', $user->getKey())
                    ->where('locale', $normalizedLocale)
                    ->where('query_hash', $queryHash)
                    ->delete();

                UserRecentSearch::query()->create([
                    'user_id' => $user->getKey(),
                    'locale' => $normalizedLocale,
                    'query' => $normalizedQuery,
                    'query_hash' => $queryHash,
                    'last_used_at' => $timestamp,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);
            });

            $this->trimOverflow($user, $normalizedLocale);
        } catch (QueryException $exception) {
            if ($this->isMissingRecentSearchTable($exception)) {
                return [];
            }

            throw $exception;
        }

        return $this->list($user, $normalizedLocale);
    }

    /**
     * @return array<int, string>
     */
    public function forget(User $user, ?string $query, string $locale): array
    {
        $normalizedQuery = $this->normalizeQuery($query);
        $normalizedLocale = $this->normalizeLocale($locale);

        if ($normalizedQuery === null) {
            return $this->list($user, $normalizedLocale);
        }

        try {
            UserRecentSearch::query()
                ->where('user_id', $user->getKey())
                ->where('locale', $normalizedLocale)
                ->where('query_hash', sha1(mb_strtolower($normalizedQuery)))
                ->delete();
        } catch (QueryException $exception) {
            if ($this->isMissingRecentSearchTable($exception)) {
                return [];
            }

            throw $exception;
        }

        return $this->list($user, $normalizedLocale);
    }

    private function trimOverflow(User $user, string $locale): void
    {
        $total = UserRecentSearch::query()
            ->where('user_id', $user->getKey())
            ->where('locale', $locale)
            ->count();

        if ($total <= self::MAX_ENTRIES) {
            return;
        }

        $overflowIds = UserRecentSearch::query()
            ->where('user_id', $user->getKey())
            ->where('locale', $locale)
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->limit(max(0, $total - self::MAX_ENTRIES))
            ->skip(self::MAX_ENTRIES)
            ->pluck('id');

        if ($overflowIds->isEmpty()) {
            return;
        }

        UserRecentSearch::query()
            ->whereIn('id', $overflowIds->all())
            ->delete();
    }

    private function normalizeQuery(?string $query): ?string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim((string) $query)) ?? '';

        if (mb_strlen($normalized) < 2) {
            return null;
        }

        return mb_substr($normalized, 0, 100);
    }

    private function normalizeLocale(string $locale): string
    {
        return Localization::normalize($locale) ?? Localization::defaultLocale();
    }

    private function normalizeLimit(int $limit): int
    {
        return max(1, min(self::MAX_LIMIT, $limit));
    }

    private function isMissingRecentSearchTable(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return $exception->getCode() === '42S02'
            || str_contains($message, 'user_recent_searches')
                && (
                    str_contains($message, 'base table or view not found')
                    || str_contains($message, 'no such table')
                );
    }
}
