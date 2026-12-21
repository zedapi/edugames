<?php

namespace App\Services\Profile;

use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\FreeGameLeaderboardService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameHubCacheService;
use App\Services\Games\OnlineGameService;
use App\Services\Legal\ConsentService;
use App\Services\Media\MediaUploadService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

class AccountDeletionService
{
    public function __construct(
        private readonly MediaUploadService $mediaUploads,
        private readonly GameHubCacheService $gameHubCache,
        private readonly ConsentService $consents,
        private readonly FreeGameLeaderboardService $freeGameLeaderboards,
        private readonly DailyAnalyticsService $analytics,
    ) {}

    public function delete(User $user): void
    {
        $userId = (int) $user->getKey();

        if ($userId < 1) {
            throw ValidationException::withMessages([
                'account' => __('profile.account_delete_failed'),
            ]);
        }

        if ($user->hasAdminAccess()) {
            throw ValidationException::withMessages([
                'account' => __('profile.account_delete_admin_forbidden'),
            ]);
        }

        $email = strtolower(trim((string) $user->getAttribute('email')));
        $mediaAssetIds = $this->collectMediaAssetIds($userId);

        $rankingEntries = [];

        DB::transaction(function () use ($userId, $email, &$rankingEntries): void {
            // The analytics flush takes a shared lock on this row before writing country rows.
            User::query()->withTrashed()->whereKey($userId)->lockForUpdate()->first(['id']);

            $this->deleteOnlineQuizData($userId);
            $this->deleteOnlineGameData($userId);
            $this->deleteChessData($userId);
            $rankingEntries = $this->collectFreeGameRankingEntries($userId);
            $this->deleteUserScopedRows($userId, $email);
            $this->trashUnpublishedSets($userId);

            // The consent rows stay as the evidence that acceptance was obtained; only the
            // network identifiers are cleared. Never add `user_consents` to the purge list.
            $this->consents->scrubIdentifiers($userId);

            User::query()
                ->whereKey($userId)
                ->update(['self_erased_at' => now()]);

            $deleted = User::query()
                ->whereKey($userId)
                ->delete();

            if ((int) $deleted !== 1) {
                throw ValidationException::withMessages([
                    'account' => __('profile.account_delete_failed'),
                ]);
            }
        });

        try {
            $this->analytics->forgetUserCountries($userId);
        } catch (Throwable $e) {
            report($e);
        }

        $this->deleteMediaAssets($mediaAssetIds, $userId);

        foreach ($rankingEntries as [$slug, $identityKey]) {
            $this->freeGameLeaderboards->forgetLeaderboardEntry($slug, $identityKey);
        }

        $this->flushUserCaches($userId);
    }

    /**
     * @return array<int, array{0: string, 1: string}>
     */
    private function collectFreeGameRankingEntries(int $userId): array
    {
        if (! $this->hasColumns('free_game_rankings', ['user_id', 'game_slug', 'identity_key'])) {
            return [];
        }

        return DB::table('free_game_rankings')
            ->where('user_id', $userId)
            ->get(['game_slug', 'identity_key'])
            ->map(fn (object $row): array => [(string) $row->game_slug, (string) $row->identity_key])
            ->all();
    }

    /**
     * @return array<int, int>
     */
    private function collectMediaAssetIds(int $userId): array
    {
        $ids = collect();

        if ($this->hasColumns('media_assets', ['id', 'user_id'])) {
            $ids = $ids->merge(
                DB::table('media_assets')
                    ->where('user_id', $userId)
                    ->pluck('id')
            );
        }

        $ids = $ids
            ->merge($this->pluckColumnForUserTable('profiles', 'avatar_media_id', 'user_id', $userId))
            ->merge($this->pluckColumnForUserTable('content_sets', 'cover_media_id', 'owner_id', $userId))
            ->merge($this->pluckContentItemMediaIds($userId, 'content_items', 'media_id'))
            ->merge($this->pluckContentItemMediaIds($userId, 'content_item_options', 'media_id'))
            ->merge($this->pluckColumnForUserTable('online_quiz_subjects', 'cover_media_id', 'user_id', $userId))
            ->merge($this->pluckOnlineQuizQuestionMediaIds($userId))
            ->merge($this->pluckSupportAttachmentMediaIds($userId))
            ->merge($this->pluckColumnForUserTable('blog_posts', 'cover_image_media_id', 'author_id', $userId))
            ->merge($this->pluckColumnForUserTable('blog_categories', 'image_media_id', 'created_by_id', $userId));

        // O-131: the published sets survive the account (O-102, terms §4), so the images they show do too.
        $kept = $this->liveSetMediaIds($userId);

        return $ids
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0 && ! isset($kept[$id]))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Terms §4 keeps only what the author had already published (ARCH-12): an unpublished set
     * goes to the trash with the account, and its images are purged with the other uploads.
     */
    private function trashUnpublishedSets(int $userId): void
    {
        if (! $this->hasColumns('content_sets', ['owner_id', 'visibility', 'deleted_at'])) {
            return;
        }

        DB::table('content_sets')
            ->where('owner_id', $userId)
            ->whereNull('deleted_at')
            ->where('visibility', '!=', GameContentService::VISIBILITY_PUBLIC)
            ->update(['deleted_at' => now(), 'updated_at' => now()]);
    }

    /**
     * @return array<int, true>
     */
    private function liveSetMediaIds(int $userId): array
    {
        if (! $this->hasColumns('content_sets', ['id', 'owner_id', 'cover_media_id', 'visibility', 'deleted_at'])) {
            return [];
        }

        $live = fn () => DB::table('content_sets')
            ->where('content_sets.owner_id', $userId)
            ->where('content_sets.visibility', GameContentService::VISIBILITY_PUBLIC)
            ->whereNull('content_sets.deleted_at');

        $ids = $live()->pluck('content_sets.cover_media_id');

        if ($this->hasColumns('content_items', ['id', 'set_id', 'media_id'])) {
            $ids = $ids->merge(
                $live()->join('content_items', 'content_items.set_id', '=', 'content_sets.id')
                    ->pluck('content_items.media_id')
            );

            if ($this->hasColumns('content_item_options', ['item_id', 'media_id'])) {
                $ids = $ids->merge(
                    $live()->join('content_items', 'content_items.set_id', '=', 'content_sets.id')
                        ->join('content_item_options', 'content_item_options.item_id', '=', 'content_items.id')
                        ->pluck('content_item_options.media_id')
                );
            }
        }

        return array_fill_keys($ids
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->all(), true);
    }

    private function deleteOnlineQuizData(int $userId): void
    {
        if (! $this->hasColumns('online_quiz_subjects', ['id', 'user_id'])) {
            return;
        }

        $subjectIds = DB::table('online_quiz_subjects')
            ->where('user_id', $userId)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->filter()
            ->values()
            ->all();

        $questionIds = $this->hasColumns('online_quiz_questions', ['id', 'subject_id'])
            ? DB::table('online_quiz_questions')
                ->whereIn('subject_id', $subjectIds ?: [0])
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->filter()
                ->values()
                ->all()
            : [];

        $roomIds = [];
        if ($this->hasColumns('online_quiz_rooms', ['id', 'host_user_id', 'subject_id'])) {
            $roomQuery = DB::table('online_quiz_rooms')
                ->where('host_user_id', $userId);

            if ($subjectIds !== []) {
                $roomQuery->orWhereIn('subject_id', $subjectIds);
            }

            $roomIds = $roomQuery
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->filter()
                ->values()
                ->all();
        }

        $playerRows = $this->hasColumns('online_quiz_room_players', ['room_id', 'participant_id', 'user_id'])
            ? DB::table('online_quiz_room_players')
                ->where('user_id', $userId)
                ->get(['room_id', 'participant_id'])
            : collect();

        if ($this->hasColumns('online_quiz_answers', ['room_id', 'participant_id'])) {
            $playerRows->each(function (object $row): void {
                DB::table('online_quiz_answers')
                    ->where('room_id', (int) $row->room_id)
                    ->where('participant_id', (string) $row->participant_id)
                    ->delete();
            });

            $this->deleteByIds('online_quiz_answers', 'room_id', $roomIds);
        }

        if ($this->hasColumns('online_quiz_answers', ['question_id']) && $questionIds !== []) {
            $this->deleteByIds('online_quiz_answers', 'question_id', $questionIds);
        }

        if ($this->hasColumns('online_quiz_room_question_stats', ['room_id'])) {
            $this->deleteByIds('online_quiz_room_question_stats', 'room_id', $roomIds);
        }

        if ($this->hasColumns('online_quiz_room_question_stats', ['question_id']) && $questionIds !== []) {
            $this->deleteByIds('online_quiz_room_question_stats', 'question_id', $questionIds);
        }

        if ($this->hasColumns('online_quiz_room_players', ['room_id'])) {
            $this->deleteByIds('online_quiz_room_players', 'room_id', $roomIds);
        }

        if ($this->hasColumns('online_quiz_room_players', ['user_id'])) {
            DB::table('online_quiz_room_players')->where('user_id', $userId)->delete();
        }

        $this->deleteByIds('online_quiz_rooms', 'id', $roomIds);
        $this->deleteByIds('online_quiz_questions', 'subject_id', $subjectIds);
        $this->deleteByIds('online_quiz_subjects', 'id', $subjectIds);
    }

    private function deleteOnlineGameData(int $userId): void
    {
        if ($this->hasColumns('online_game_rooms', ['host_user_id', 'guest_user_id'])) {
            DB::table('online_game_rooms')
                ->where('host_user_id', $userId)
                ->orWhere('guest_user_id', $userId)
                ->delete();
        }

        if ($this->hasColumns('online_game_results', ['host_user_id', 'guest_user_id'])) {
            DB::table('online_game_results')
                ->where('host_user_id', $userId)
                ->orWhere('guest_user_id', $userId)
                ->delete();
        }
    }

    private function deleteChessData(int $userId): void
    {
        if ($this->hasColumns('chess_games', ['white_user_id', 'black_user_id'])) {
            DB::table('chess_games')->where('white_user_id', $userId)->update(['white_user_id' => null]);
            DB::table('chess_games')->where('black_user_id', $userId)->update(['black_user_id' => null]);
        }

        if ($this->hasColumns('chess_reports', ['reporter_user_id', 'reported_user_id'])) {
            DB::table('chess_reports')
                ->where('reporter_user_id', $userId)
                ->orWhere('reported_user_id', $userId)
                ->delete();
        }

        if ($this->hasColumns('chess_blocks', ['user_id', 'blocked_user_id'])) {
            DB::table('chess_blocks')
                ->where('user_id', $userId)
                ->orWhere('blocked_user_id', $userId)
                ->delete();
        }

        foreach (['chess_arena_players', 'chess_ratings', 'chess_lesson_progress'] as $table) {
            if ($this->hasColumns($table, ['user_id'])) {
                DB::table($table)->where('user_id', $userId)->delete();
            }
        }

        $this->deleteRejectedChessResults($userId);
    }

    private function deleteRejectedChessResults(int $userId): void
    {
        try {
            $redis = Redis::connection('chess');
            $stale = [];

            foreach ((array) $redis->hgetall('chess:v1:results:rejected') as $gameId => $raw) {
                $payload = json_decode((string) $raw, true)['payload'] ?? null;

                if (! is_array($payload)) {
                    continue;
                }

                if ((int) ($payload['white_user_id'] ?? 0) === $userId || (int) ($payload['black_user_id'] ?? 0) === $userId) {
                    $stale[] = (string) $gameId;
                }
            }

            if ($stale !== []) {
                $redis->hdel('chess:v1:results:rejected', ...$stale);
            }
        } catch (Throwable $exception) {
            Log::warning('Account deletion could not clear rejected chess results.', ['exception' => $exception::class]);
        }
    }

    private function deleteUserScopedRows(int $userId, string $email): void
    {
        if ($this->hasColumns('sessions', ['user_id'])) {
            DB::table('sessions')->where('user_id', $userId)->delete();
        }

        if ($this->hasColumns('login_events', ['user_id', 'email'])) {
            $loginEvents = DB::table('login_events')->where('user_id', $userId);

            if ($email !== '') {
                $loginEvents->orWhere('email', $email);

                if ($this->hasColumns('login_events', ['login_identifier_hash'])) {
                    $loginEvents->orWhere('login_identifier_hash', hash('sha256', strtolower($email)));
                }
            }

            $loginEvents->delete();
        }

        if ($email !== '' && $this->hasColumns('password_reset_tokens', ['email'])) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();
        }

        foreach ([
            'daily_user_activity_stats' => 'user_id',
            'daily_user_country_stats' => 'user_id',
            'free_game_rankings' => 'user_id',
            'search_documents' => 'owner_id',
            'social_accounts' => 'user_id',
            'telegram_connections' => 'user_id',
            'telegram_link_challenges' => 'user_id',
            // Account settings, not evidence: they go with the account. The
            // account is soft-deleted, so the foreign key cascade never fires
            // and these rows would otherwise outlive it with the id attached.
            'user_email_preferences' => 'user_id',
            'email_verification_reminders' => 'user_id',
            // Deleted, never nulled: `identity_key` holds `u:<id>` and no foreign key
            // reaches it, so nulling `user_id` leaves the row attributable anyway.
            'library_book_events' => 'user_id',
            'library_book_saves' => 'user_id',
            'library_reading_progress' => 'user_id',
            'online_quiz_subject_deletions' => 'user_id',
            // The cooldown is settings and goes with the account; the foreign key never fires
            // because the account is soft-deleted. The offer row itself is kept (owner,
            // 2026-12-04): the payments and intents it is the discount evidence for are kept
            // too, and it is the only record of which stage sold them.
            'premium_offer_suppressions' => 'user_id',
            // Marketing attribution of this account, not evidence of anything the platform
            // owes: it goes with the account. The account is soft-deleted, so the foreign
            // key cascade never fires and the row would otherwise outlive it with the id
            // attached.
            'user_attributions' => 'user_id',
            // A live entitlement of this account, so it goes with it. `referrals` and
            // `referral_rewards` stay: they are the record of what another account earned, and
            // the unique key on `invitee_user_id` is what stops one mailbox being referred
            // twice. The account is soft-deleted, so that key keeps holding.
            'feature_credits' => 'user_id',
        ] as $table => $column) {
            if ($this->hasColumns($table, [$column])) {
                DB::table($table)->where($column, $userId)->delete();
            }
        }

        // The event log is evidence, not settings: it is declared append-only and
        // mirrors `user_consents`, which is kept and only scrubbed. Deleting it
        // destroyed the record of who opted this account in and on what basis, at
        // the moment the account can no longer be asked. Only the subject's own
        // network and locale traces are cleared; `recorded_by_id` and `note` stay,
        // because they answer "on what basis was this address mailed" and are the
        // operator's record rather than the deleted subject's personal data.
        if ($this->hasColumns('user_email_preference_events', ['user_id'])) {
            DB::table('user_email_preference_events')
                ->where('user_id', $userId)
                ->update(['ip_hash' => null, 'locale' => null]);
        }

        // The suppression itself must survive — a bounced or complained-about
        // address may never be mailed again — but it keeps only the hash, which
        // is what the published wording and the table comment both describe.
        if ($this->hasColumns('email_suppressions', ['user_id'])) {
            DB::table('email_suppressions')
                ->where('user_id', $userId)
                // The note carries a mailbox provider's free text. Addresses are already
                // stripped on write, but the rest is unbounded provider prose about a
                // person who no longer has an account, so it goes with the link.
                ->update(['user_id' => null, 'note' => null]);
        }

        $this->deletePermissionPivots($userId);

        if ($this->hasColumns('notifications', ['sender_type', 'sender_id'])) {
            DB::table('notifications')
                ->where('sender_type', User::class)
                ->where('sender_id', $userId)
                ->delete();
        }
    }

    private function deletePermissionPivots(int $userId): void
    {
        $tableNames = (array) config('permission.table_names', []);
        $columnNames = (array) config('permission.column_names', []);
        $modelKey = (string) ($columnNames['model_morph_key'] ?? 'model_id');

        foreach ([
            (string) ($tableNames['model_has_roles'] ?? 'model_has_roles'),
            (string) ($tableNames['model_has_permissions'] ?? 'model_has_permissions'),
        ] as $table) {
            if (! $this->hasColumns($table, [$modelKey, 'model_type'])) {
                continue;
            }

            DB::table($table)
                ->where($modelKey, $userId)
                ->where('model_type', User::class)
                ->delete();
        }
    }

    /**
     * @param  array<int, int>  $mediaAssetIds
     */
    private function deleteMediaAssets(array $mediaAssetIds, int $userId): void
    {
        if ($mediaAssetIds === []) {
            return;
        }

        if (! $this->hasColumns('media_assets', ['id'])) {
            return;
        }

        $prototype = new MediaAsset;

        foreach (array_chunk($mediaAssetIds, 100) as $chunk) {
            $records = DB::table('media_assets')
                ->whereIn('id', $chunk)
                ->get()
                ->map(fn (object $row): array => (array) $row)
                ->all();

            foreach ($records as $record) {
                $asset = $prototype->newFromBuilder($record);

                try {
                    $this->mediaUploads->deleteAssetFile($asset, keepBlocked: false);
                    $asset->forceDelete();
                } catch (Throwable $e) {
                    Log::warning('account deletion media cleanup failed', [
                        'media_id' => (int) $asset->getKey(),
                        'user_id' => $userId,
                        'exception' => $e::class,
                    ]);
                }
            }
        }
    }

    private function flushUserCaches(int $userId): void
    {
        Cache::forget(OnlineGameService::catalogCacheKey($userId, false));
        Cache::forget(OnlineGameService::catalogCacheKey($userId, true));
        Cache::forget(sprintf('online-quiz:subjects:user:%d:v2', $userId));

        foreach ($this->gameKeys() as $gameKey) {
            $this->gameHubCache->invalidateForMutation(
                $gameKey,
                $userId,
                GameContentService::VISIBILITY_PUBLIC,
                $userId,
                GameContentService::VISIBILITY_PRIVATE,
            );
        }
    }

    /**
     * @return array<int, string>
     */
    private function gameKeys(): array
    {
        $keys = array_keys((array) config('games.supported_games', []));

        if ($keys === []) {
            $keys = [
                GameContentService::GAME_TUG_OF_WAR,
                GameContentService::GAME_BARABAN,
                GameContentService::GAME_MATCH_PAIRS,
                GameContentService::GAME_JEOPARDY,
            ];
        }

        return collect($keys)
            ->map(fn (mixed $key): string => trim((string) $key))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function pluckColumnForUserTable(string $table, string $column, string $userColumn, int $userId): Collection
    {
        if (! $this->hasColumns($table, [$column, $userColumn])) {
            return collect();
        }

        return DB::table($table)
            ->where($userColumn, $userId)
            ->whereNotNull($column)
            ->pluck($column);
    }

    private function pluckContentItemMediaIds(int $userId, string $table, string $column): Collection
    {
        if (! $this->hasColumns('content_sets', ['id', 'owner_id']) || ! $this->hasColumns($table, [$column])) {
            return collect();
        }

        $query = DB::table($table)
            ->whereNotNull($table.'.'.$column);

        if ($table === 'content_items') {
            if (! $this->hasColumns('content_items', ['set_id'])) {
                return collect();
            }

            $query
                ->join('content_sets', 'content_sets.id', '=', 'content_items.set_id')
                ->where('content_sets.owner_id', $userId);
        } else {
            if (! $this->hasColumns('content_item_options', ['item_id']) || ! $this->hasColumns('content_items', ['id', 'set_id'])) {
                return collect();
            }

            $query
                ->join('content_items', 'content_items.id', '=', 'content_item_options.item_id')
                ->join('content_sets', 'content_sets.id', '=', 'content_items.set_id')
                ->where('content_sets.owner_id', $userId);
        }

        return $query->pluck($table.'.'.$column);
    }

    private function pluckOnlineQuizQuestionMediaIds(int $userId): Collection
    {
        if (
            ! $this->hasColumns('online_quiz_subjects', ['id', 'user_id'])
            || ! $this->hasColumns('online_quiz_questions', ['subject_id', 'image_media_id'])
        ) {
            return collect();
        }

        return DB::table('online_quiz_questions')
            ->join('online_quiz_subjects', 'online_quiz_subjects.id', '=', 'online_quiz_questions.subject_id')
            ->where('online_quiz_subjects.user_id', $userId)
            ->whereNotNull('online_quiz_questions.image_media_id')
            ->pluck('online_quiz_questions.image_media_id');
    }

    private function pluckSupportAttachmentMediaIds(int $userId): Collection
    {
        if (
            ! $this->hasColumns('support_tickets', ['id', 'user_id'])
            || ! $this->hasColumns('support_messages', ['id', 'ticket_id'])
            || ! $this->hasColumns('support_attachments', ['message_id', 'media_id'])
        ) {
            return collect();
        }

        return DB::table('support_attachments')
            ->join('support_messages', 'support_messages.id', '=', 'support_attachments.message_id')
            ->join('support_tickets', 'support_tickets.id', '=', 'support_messages.ticket_id')
            ->where('support_tickets.user_id', $userId)
            ->pluck('support_attachments.media_id');
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function deleteByIds(string $table, string $column, array $ids): void
    {
        if ($ids === [] || ! $this->hasColumns($table, [$column])) {
            return;
        }

        foreach (array_chunk($ids, 500) as $chunk) {
            DB::table($table)
                ->whereIn($column, $chunk)
                ->delete();
        }
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function hasColumns(string $table, array $columns): bool
    {
        static $cache = [];

        $table = trim($table);
        if ($table === '') {
            return false;
        }

        if (! array_key_exists($table, $cache)) {
            $cache[$table] = Schema::hasTable($table);
        }

        if (! $cache[$table]) {
            return false;
        }

        foreach ($columns as $column) {
            $key = $table.'.'.$column;

            if (! array_key_exists($key, $cache)) {
                $cache[$key] = Schema::hasColumn($table, $column);
            }

            if (! $cache[$key]) {
                return false;
            }
        }

        return true;
    }
}
