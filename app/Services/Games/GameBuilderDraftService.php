<?php

namespace App\Services\Games;

use App\Exceptions\GameBuilderDraftContendedException;
use App\Models\ContentSet;
use App\Models\GameBuilderDraft;
use App\Models\User;
use App\Support\DatabaseReadiness;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GameBuilderDraftService
{
    use DetectsConcurrencyErrors;

    private const MAX_PAYLOAD_BYTES = 524288;

    public const RETIRED_MARKER = '__retired_at_ms';

    public const ISSUED_PARAMETER = 'issued';

    private const LOCK_ATTEMPTS = 3;

    public function __construct(
        private readonly GameContentService $games,
    ) {}

    public function load(User $user, string $gameKey, ?ContentSet $contentSet = null): ?GameBuilderDraft
    {
        if (! $this->draftsTableAvailable()) {
            return null;
        }

        $draftKey = $this->games->draftKeyForGame($gameKey, $contentSet);

        try {
            $draft = GameBuilderDraft::query()
                ->where('user_id', $user->getKey())
                ->where('draft_key', $draftKey)
                ->first();

            if ($draft !== null && $this->retiredAtMs($draft) !== null) {
                return null;
            }

            return $draft ?? $this->adoptLegacyDraft($user, $gameKey, $draftKey, $contentSet);
        } catch (QueryException $exception) {
            if ($this->isMissingDraftsTable($exception)) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * Re-keys a draft saved before the storage-key rename so unfinished work
     * survives the change. Idempotent: the row is moved, never duplicated.
     */
    private function adoptLegacyDraft(
        User $user,
        string $gameKey,
        string $draftKey,
        ?ContentSet $contentSet,
    ): ?GameBuilderDraft {
        $legacy = GameBuilderDraft::query()
            ->where('user_id', $user->getKey())
            ->whereIn('draft_key', $this->games->legacyDraftKeysForGame($gameKey, $contentSet))
            ->latest('updated_at')
            ->first();

        if (! $legacy) {
            return null;
        }

        $legacy->forceFill(['draft_key' => $draftKey])->save();

        return $legacy;
    }

    public function syncUrl(string $locale): string
    {
        return route('games.drafts.save', [
            'locale' => $locale,
            self::ISSUED_PARAMETER => $this->nowMs(),
        ]);
    }

    /**
     * Returns null, writing nothing, when a save retired this draft after the
     * builder page that sent it was issued: that write is stale.
     */
    public function save(User $user, string $gameKey, array $payload, ?ContentSet $contentSet, int $issuedAtMs): ?GameBuilderDraft
    {
        $normalizedGameKey = $this->games->normalizeGameKey($gameKey);
        $cleanPayload = $this->sanitizePayload($payload, $normalizedGameKey);
        $draftKey = $this->games->draftKeyForGame($normalizedGameKey, $contentSet);

        if (! $this->draftsTableAvailable()) {
            return $this->buildFallbackDraft($user, $normalizedGameKey, $draftKey, $cleanPayload, $contentSet);
        }

        try {
            return DB::transaction(function () use ($user, $draftKey, $contentSet, $normalizedGameKey, $cleanPayload, $issuedAtMs): ?GameBuilderDraft {
                $draft = GameBuilderDraft::query()
                    ->where('user_id', $user->getKey())
                    ->where('draft_key', $draftKey)
                    ->lockForUpdate()
                    ->first();

                $retiredAtMs = $draft !== null ? $this->retiredAtMs($draft) : null;

                if ($retiredAtMs !== null && $issuedAtMs <= $retiredAtMs) {
                    return null;
                }

                $attributes = [
                    'content_set_id' => $contentSet?->getKey(),
                    'game_key' => $normalizedGameKey,
                    'payload' => $cleanPayload,
                ];

                if ($draft !== null) {
                    $draft->forceFill($attributes)->save();

                    return $draft;
                }

                return GameBuilderDraft::query()->create([
                    'user_id' => $user->getKey(),
                    'draft_key' => $draftKey,
                    ...$attributes,
                ]);
            }, self::LOCK_ATTEMPTS);
        } catch (UniqueConstraintViolationException|DeadlockException $exception) {
            throw new GameBuilderDraftContendedException('Draft write lost a lock race.', 0, $exception);
        } catch (QueryException $exception) {
            if ($this->isMissingDraftsTable($exception)) {
                return $this->buildFallbackDraft($user, $normalizedGameKey, $draftKey, $cleanPayload, $contentSet);
            }

            if ($this->causedByConcurrencyError($exception)) {
                throw new GameBuilderDraftContendedException('Draft write lost a lock race.', 0, $exception);
            }

            throw $exception;
        }
    }

    /**
     * Marks the draft as saved instead of deleting it, so a draft write from a
     * builder page issued before this save cannot recreate it.
     */
    public function retire(User $user, string $gameKey, ?ContentSet $contentSet = null): void
    {
        if (! $this->draftsTableAvailable()) {
            return;
        }

        $draftKey = $this->games->draftKeyForGame($gameKey, $contentSet);
        $attributes = [
            'content_set_id' => $contentSet?->getKey(),
            'game_key' => $this->games->normalizeGameKey($gameKey),
            'payload' => [self::RETIRED_MARKER => $this->nowMs()],
        ];

        try {
            DB::transaction(function () use ($user, $draftKey, $attributes): void {
                $draft = GameBuilderDraft::query()
                    ->where('user_id', $user->getKey())
                    ->where('draft_key', $draftKey)
                    ->lockForUpdate()
                    ->first();

                if ($draft !== null) {
                    $draft->forceFill($attributes)->save();

                    return;
                }

                GameBuilderDraft::query()->create([
                    'user_id' => $user->getKey(),
                    'draft_key' => $draftKey,
                    ...$attributes,
                ]);
            }, self::LOCK_ATTEMPTS);
        } catch (UniqueConstraintViolationException) {
            GameBuilderDraft::query()
                ->where('user_id', $user->getKey())
                ->where('draft_key', $draftKey)
                ->update(['payload' => json_encode($attributes['payload']), 'updated_at' => now()]);
        } catch (DeadlockException $exception) {
            report($exception);
        } catch (QueryException $exception) {
            if ($this->causedByConcurrencyError($exception)) {
                report($exception);

                return;
            }

            if (! $this->isMissingDraftsTable($exception)) {
                throw $exception;
            }
        }
    }

    private function retiredAtMs(GameBuilderDraft $draft): ?int
    {
        $payload = $draft->getAttribute('payload');

        return is_array($payload) && is_int($payload[self::RETIRED_MARKER] ?? null)
            ? $payload[self::RETIRED_MARKER]
            : null;
    }

    private function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    public function clear(User $user, string $gameKey, ?ContentSet $contentSet = null): void
    {
        if (! $this->draftsTableAvailable()) {
            return;
        }

        try {
            GameBuilderDraft::query()
                ->where('user_id', $user->getKey())
                ->where('draft_key', $this->games->draftKeyForGame($gameKey, $contentSet))
                ->delete();
        } catch (QueryException $exception) {
            if (! $this->isMissingDraftsTable($exception)) {
                throw $exception;
            }
        }
    }

    /**
     * Delete stale drafts whose last update predates the cutoff, mirroring the
     * client-side TTL so the table stays bounded. Temp media a live draft still
     * references is protected on the other side: the media prune skips uuids
     * found in draft payloads until this purge releases them.
     */
    public function purgeExpired(\DateTimeInterface $cutoff): int
    {
        if (! $this->draftsTableAvailable()) {
            return 0;
        }

        try {
            return GameBuilderDraft::query()
                ->where('updated_at', '<', $cutoff)
                ->delete();
        } catch (QueryException $exception) {
            if ($this->isMissingDraftsTable($exception)) {
                return 0;
            }

            throw $exception;
        }
    }

    private function sanitizePayload(array $payload, string $gameKey): array
    {
        $nextPayload = $payload;
        $nextPayload['gameKey'] = $gameKey;
        $nextPayload['v'] = (int) ($payload['v'] ?? 0);
        $nextPayload['updatedAt'] = is_string($payload['updatedAt'] ?? null)
            ? $payload['updatedAt']
            : now()->toIso8601String();

        $json = json_encode($nextPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($json === false || strlen($json) > self::MAX_PAYLOAD_BYTES) {
            throw ValidationException::withMessages([
                'payload' => __('games.copy_failed'),
            ]);
        }

        return $nextPayload;
    }

    private function draftsTableAvailable(): bool
    {
        static $available;

        if ($available !== null) {
            return $available;
        }

        return $available = DatabaseReadiness::table((new GameBuilderDraft)->getTable(), 'game_builder_drafts');
    }

    private function isMissingDraftsTable(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        $message = strtolower($exception->getMessage());

        return $sqlState === '42S02'
            || $driverCode === 1146
            || str_contains($message, 'no such table');
    }

    private function buildFallbackDraft(
        User $user,
        string $gameKey,
        string $draftKey,
        array $payload,
        ?ContentSet $contentSet = null,
    ): GameBuilderDraft {
        return tap(new GameBuilderDraft, function (GameBuilderDraft $draft) use ($user, $gameKey, $draftKey, $payload, $contentSet): void {
            $draft->forceFill([
                'user_id' => $user->getKey(),
                'content_set_id' => $contentSet?->getKey(),
                'game_key' => $gameKey,
                'draft_key' => $draftKey,
                'payload' => $payload,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $draft->exists = false;
        });
    }
}
