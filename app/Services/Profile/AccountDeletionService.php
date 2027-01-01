<?php

namespace App\Services\Profile;

use App\Jobs\DeleteSpeechRecording;
use App\Models\MediaAsset;
use App\Models\Organization;
use App\Models\OrganizationJoinRequest;
use App\Models\OrganizationMember;
use App\Models\PaymentMethod;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\ProviderCancellationService;
use App\Services\Billing\Providers\ClickCardTokenGateway;
use App\Services\Games\FreeGameLeaderboardService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameHubCacheService;
use App\Services\Games\OnlineGameService;
use App\Services\Legal\ConsentService;
use App\Services\Media\MediaUploadService;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\SeatService;
use App\Support\AccountDeletionWindow;
use App\Support\MediaAssetReferences;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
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
    /**
     * Public exposure, analytics and cool-downs: they end when the account closes, whether or
     * not the restore window is live, and a restore never brings them back.
     *
     * `search_documents` is the account's own index rows; a restore re-indexes what survives.
     * `library_book_events` and the quiz-deletion log are activity logs with their own
     * retention. `premium_offer_suppressions` keeps its offer row (owner, 2026-12-04): the
     * payments it is the discount evidence for are kept too. `user_attributions` is marketing
     * attribution of this account, not evidence of anything the platform owes. Every row here
     * outlives the soft-deleted account with its id attached unless it is deleted, because the
     * foreign-key cascade never fires on a soft delete. `user_audit_logs` is deliberately
     * absent: the row proving the holder asked for the deletion is written just before this
     * service runs, and O-163's backfill reads it as that proof.
     *
     * @var array<string, string>
     */
    private const CLOSE_PURGE_TABLES = [
        'daily_user_activity_stats' => 'user_id',
        'daily_user_country_stats' => 'user_id',
        'free_game_rankings' => 'user_id',
        'search_documents' => 'owner_id',
        'social_accounts' => 'user_id',
        'telegram_connections' => 'user_id',
        'telegram_link_challenges' => 'user_id',
        'library_book_events' => 'user_id',
        'online_quiz_subject_deletions' => 'user_id',
        'premium_offer_suppressions' => 'user_id',
        'user_attributions' => 'user_id',
        'announcement_dismissals' => 'user_id',
    ];

    /**
     * The account's own settings, entitlements and progress. With the restore window live they
     * wait for the erasure sweep, because deleting the preference rows at close and then
     * restoring the account would re-subscribe someone who had opted out, and because the
     * referral credits are an entitlement a restored account still holds.
     *
     * `library_book_*` rows are deleted, never nulled: `identity_key` holds `u:<id>` and no
     * foreign key reaches it, so nulling `user_id` leaves the row attributable anyway.
     * `referrals` and `referral_rewards` are never here: they record what another account
     * earned, and the unique key on `invitee_user_id` is what stops one mailbox being referred
     * twice.
     *
     * @var array<string, string>
     */
    private const ERASURE_PURGE_TABLES = [
        'user_email_preferences' => 'user_id',
        'email_verification_reminders' => 'user_id',
        'library_book_saves' => 'user_id',
        'library_reading_progress' => 'user_id',
        'feature_credits' => 'user_id',
        'education_user_topics' => 'user_id',
        'reading_probes' => 'user_id',
        'baraban_rosters' => 'user_id',
        'blog_post_reactions' => 'user_id',
        'ai_material_attempts' => 'user_id',
        'education_topics' => 'user_id',
        'lesson_ratings' => 'user_id',
    ];

    public function __construct(
        private readonly MediaUploadService $mediaUploads,
        private readonly GameHubCacheService $gameHubCache,
        private readonly ConsentService $consents,
        private readonly FreeGameLeaderboardService $freeGameLeaderboards,
        private readonly DailyAnalyticsService $analytics,
        private readonly ClickCardTokenGateway $cardTokens,
        private readonly SeatService $seats,
        private readonly InviteService $invites,
        private readonly ProviderCancellationService $providerCancellations,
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

        $this->assertOwnsNoOrganization($userId);

        $email = strtolower(trim((string) $user->getAttribute('email')));

        // O-134: while the window is live the account is closed, not emptied — what only the
        // account itself could see waits for the erasure sweep, so a restore inside the window
        // returns a usable account. With the flag off the close purges what it always purged.
        $defer = AccountDeletionWindow::enabled();
        $closedAt = now();

        $mediaAssetIds = $defer ? [] : $this->collectMediaAssetIds($userId);

        // Before the transaction, because `SeatService::release()` opens its own and takes the
        // invite/licence/member locks in an order this transaction must not sit inside. The seat
        // is released, never deleted: it is the organization's own record, and the lifecycle it
        // belongs to owns the paused plan behind it.
        $this->releaseOrganizationSeats($userId);

        if ($user->email_verified_at !== null) {
            $this->withdrawOrganizationInvites($email);
        }

        $rankingEntries = [];
        $cardTokens = [];

        app(CheckoutService::class)->expireOrdersFor($userId);

        DB::transaction(function () use ($userId, $email, $defer, $closedAt, &$rankingEntries, &$cardTokens): void {
            // The analytics flush takes a shared lock on this row before writing country rows.
            User::query()->withTrashed()->whereKey($userId)->lockForUpdate()->first(['id']);

            $this->deleteOnlineQuizData($userId, includeContent: ! $defer);
            $this->deleteOnlineGameData($userId, $defer);
            $this->deleteChessData($userId, $defer);
            $rankingEntries = $this->collectFreeGameRankingEntries($userId);

            if (! $defer) {
                $this->queueRecordingDeletes($userId);
            }

            $this->deleteUserScopedRows($userId, $email, $defer);
            $cardTokens = $this->closeExposureAndCredentials($userId, $email, $closedAt);
            $this->trashUnpublishedSets($userId, $closedAt);
            $this->providerCancellations->request($userId);

            // The consent rows stay as the evidence that acceptance was obtained; only the
            // network identifiers are cleared. Never add `user_consents` to the purge list.
            $this->consents->scrubIdentifiers($userId);

            User::query()
                ->whereKey($userId)
                ->update(['self_erased_at' => $closedAt, 'remember_token' => null]);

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

        $this->forgetCardTokens($cardTokens, $userId);
        $this->deleteMediaAssets($mediaAssetIds, $userId);

        foreach ($rankingEntries as [$slug, $identityKey]) {
            $this->freeGameLeaderboards->forgetLeaderboardEntry($slug, $identityKey);
        }

        $this->flushUserCaches($userId);
    }

    private function queueRecordingDeletes(int $userId): void
    {
        if (! DeleteSpeechRecording::configured() || ! $this->hasColumns('reading_probes', ['user_id', 'speech_request_id'])) {
            return;
        }

        $requestIds = DB::table('reading_probes')
            ->where('user_id', $userId)
            ->whereNotNull('speech_request_id')
            ->distinct()
            ->pluck('speech_request_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->filter(fn (string $id): bool => preg_match('/^[0-9a-f]{32}$/', $id) === 1)
            ->all();

        DB::afterCommit(function () use ($requestIds): void {
            foreach ($requestIds as $requestId) {
                try {
                    DeleteSpeechRecording::dispatch($requestId);
                } catch (Throwable $exception) {
                    Log::error('speech.record_delete_not_completed', [
                        'request_id' => $requestId,
                        'exception' => $exception::class,
                    ]);
                }
            }
        });
    }

    public function isOpen(User $user): bool
    {
        return rescue(fn (): bool => User::query()->whereKey($user->getKey())->exists(), true);
    }

    public function ownsOrganization(int $userId): bool
    {
        return $this->hasColumns('organizations', ['owner_user_id', 'status', 'deleted_at'])
            && Organization::query()
                ->where('owner_user_id', $userId)
                ->where('status', '!=', Organization::STATUS_CLOSED)
                ->exists();
    }

    private function assertOwnsNoOrganization(int $userId): void
    {
        if ($this->ownsOrganization($userId)) {
            throw ValidationException::withMessages([
                'account' => __('profile.account_delete_organization_owner'),
            ]);
        }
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
            ->map(fn (mixed $id): int => (int) $id);

        // O-131: the published sets survive the account (O-102, terms §4), so the images they show do too.
        $kept = $this->liveSetMediaIds($userId)
            + $this->publicPassageMediaIds($userId)
            + array_fill_keys(MediaAssetReferences::editorialReferencedIds($ids->all()), true);

        return $ids
            ->filter(fn (int $id): bool => $id > 0 && ! isset($kept[$id]))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Terms §4 keeps only what the author had already published (ARCH-12): an unpublished set
     * goes to the trash with the account, and its images are purged with the other uploads.
     */
    private function trashUnpublishedSets(int $userId, Carbon $closedAt): void
    {
        if (! $this->hasColumns('content_sets', ['owner_id', 'visibility', 'deleted_at'])) {
            return;
        }

        DB::table('content_sets')
            ->where('owner_id', $userId)
            ->whereNull('deleted_at')
            ->where('visibility', '!=', GameContentService::VISIBILITY_PUBLIC)
            // Stamped with the account's own close time: a restore un-trashes only rows carrying
            // it, so a set the author had deleted weeks earlier stays deleted.
            ->update(['deleted_at' => $closedAt, 'updated_at' => $closedAt]);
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

    /**
     * @return array<int, true>
     */
    private function publicPassageMediaIds(int $userId): array
    {
        if (! $this->hasColumns('reading_passages', ['user_id', 'cover_media_id', 'visibility', 'deleted_at'])) {
            return [];
        }

        return array_fill_keys(DB::table('reading_passages')
            ->where('user_id', $userId)
            ->where('visibility', 'public')
            ->whereNull('deleted_at')
            ->whereNotNull('cover_media_id')
            ->pluck('cover_media_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all(), true);
    }

    private function deleteOnlineQuizData(int $userId, bool $includeContent): void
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
                $roomQuery->orWhere(fn (QueryBuilder $rooms) => $rooms
                    ->whereNull('host_user_id')
                    ->whereIn('subject_id', $subjectIds));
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

        if ($this->hasColumns('online_quiz_room_question_stats', ['room_id'])) {
            $this->deleteByIds('online_quiz_room_question_stats', 'room_id', $roomIds);
        }

        if ($this->hasColumns('online_quiz_room_players', ['room_id'])) {
            $this->deleteByIds('online_quiz_room_players', 'room_id', $roomIds);
        }

        if ($this->hasColumns('online_quiz_room_players', ['user_id'])) {
            DB::table('online_quiz_room_players')->where('user_id', $userId)->delete();
        }

        $this->deleteByIds('online_quiz_rooms', 'id', $roomIds);

        // The subject and its questions are teacher content: a live room ends with the close,
        // the material it was built from waits for the erasure.
        if ($includeContent) {
            $this->deleteRoomlessQuizRows('online_quiz_answers', $questionIds);
            $this->deleteRoomlessQuizRows('online_quiz_room_question_stats', $questionIds);
            $this->deleteByIds('online_quiz_questions', 'subject_id', $subjectIds);
            $this->deleteByIds('online_quiz_subjects', 'id', $subjectIds);
        }
    }

    /**
     * @param  array<int, int>  $questionIds
     */
    private function deleteRoomlessQuizRows(string $table, array $questionIds): void
    {
        if ($questionIds === []
            || ! $this->hasColumns($table, ['room_id', 'question_id'])
            || ! $this->hasColumns('online_quiz_rooms', ['id'])) {
            return;
        }

        foreach (array_chunk($questionIds, 500) as $chunk) {
            DB::table($table)
                ->whereIn('question_id', $chunk)
                ->whereNotExists(fn (QueryBuilder $rooms) => $rooms
                    ->from('online_quiz_rooms')
                    ->whereColumn('online_quiz_rooms.id', $table.'.room_id'))
                ->delete();
        }
    }

    private function deleteOnlineGameData(int $userId, bool $defer): void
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

        $this->deleteOnlineGameReports($userId, 'reporter_user_id');

        if (! $defer) {
            $this->deleteOnlineGameReports($userId, 'reported_user_id');
        }
    }

    private function deleteOnlineGameReports(int $userId, string $column): void
    {
        if ($this->hasColumns('online_game_room_reports', ['reporter_user_id', 'reported_user_id'])) {
            DB::table('online_game_room_reports')
                ->where($column, $userId)
                ->delete();
        }
    }

    private function deleteChessData(int $userId, bool $defer): void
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

        // An arena seat is a live competition and ends at once; the rating and the lesson
        // progress are the player's own record and wait for the erasure.
        $tables = $defer
            ? ['chess_arena_players']
            : ['chess_arena_players', 'chess_ratings', 'chess_lesson_progress'];

        foreach ($tables as $table) {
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

    private function deleteUserScopedRows(int $userId, string $email, bool $defer): void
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

        $tables = self::CLOSE_PURGE_TABLES;

        if (! $defer) {
            $tables = array_merge($tables, self::ERASURE_PURGE_TABLES);
        }

        foreach ($tables as $table => $column) {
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

    private function releaseOrganizationSeats(int $userId): void
    {
        if (! $this->hasColumns('organization_members', ['user_id', 'seat_status'])) {
            return;
        }

        // SEC-05: the member row is released below, but a request still `pending` can never be
        // decided afterwards — `SeatService::activate()` resolves the member through a
        // soft-delete-scoped lookup and the approval rolls back as a bare failure.
        if ($this->hasColumns('organization_join_requests', ['user_id', 'status', 'decided_at'])) {
            DB::table('organization_join_requests')
                ->where('user_id', $userId)
                ->where('status', OrganizationJoinRequest::STATUS_PENDING)
                ->update([
                    'status' => OrganizationJoinRequest::STATUS_WITHDRAWN,
                    'decided_at' => now(),
                    'updated_at' => now(),
                ]);
        }

        OrganizationMember::query()
            ->where('user_id', $userId)
            ->get()
            ->each(function (OrganizationMember $member): void {
                try {
                    $this->seats->release($member, OrganizationMember::RELEASE_MEMBER_LEFT);
                } catch (Throwable $exception) {
                    Log::warning('profile.account_close_seat_release_failed', [
                        'member_id' => (int) $member->getKey(),
                        'exception' => $exception::class,
                    ]);
                }
            });
    }

    private function withdrawOrganizationInvites(string $email): void
    {
        if (! $this->hasColumns('organization_invites', ['email', 'status'])) {
            return;
        }

        try {
            $this->invites->withdrawAddress($email);
        } catch (Throwable $exception) {
            Log::warning('profile.account_close_invite_withdrawal_failed', [
                'organization_ids' => rescue(fn (): array => $this->invites->schoolsInviting($email), [], false),
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * The content the close deferred, purged when the restore window ends. Runs inside the
     * caller's transaction and returns the media ids to delete from disk after it commits; the
     * keep-list is re-derived here, because an administrator may have unpublished a set while
     * the account was closed.
     *
     * @return array<int, int>
     */
    public function purgeDeferredContent(int $userId): array
    {
        $mediaAssetIds = $this->collectMediaAssetIds($userId);

        $this->queueRecordingDeletes($userId);
        $this->deleteOnlineQuizData($userId, includeContent: true);
        $this->deleteOnlineGameReports($userId, 'reported_user_id');

        $tables = self::ERASURE_PURGE_TABLES + [
            'chess_ratings' => 'user_id',
            'chess_lesson_progress' => 'user_id',
            'game_builder_drafts' => 'user_id',
            'notification_recipients' => 'user_id',
        ];

        foreach ($tables as $table => $column) {
            if ($this->hasColumns($table, [$column])) {
                DB::table($table)->where($column, $userId)->delete();
            }
        }

        $this->purgeTrashedSets($userId);
        $this->purgePrivateReadingPassages($userId);
        $this->blankTrashedPublicPassages($userId);

        if ($this->hasColumns('saved_items', ['user_id'])) {
            DB::table('saved_items')->where('user_id', $userId)->delete();
        }

        if ($this->hasColumns('profiles', ['user_id'])) {
            DB::table('profiles')->where('user_id', $userId)->update([
                'display_name' => null,
                'bio' => null,
                'avatar_media_id' => null,
                'avatar_crop' => null,
                'country_id' => null,
            ]);
        }

        // The old handle builds public redirect paths, so it is retired with the username it
        // redirects to.
        if ($this->hasColumns('legacy_usernames', ['user_id'])) {
            DB::table('legacy_usernames')->where('user_id', $userId)->delete();
        }

        return $mediaAssetIds;
    }

    /**
     * A private passage is an unpublished draft and goes with the account's other content; a
     * published one is kept, exactly as a published set is. The probes cascade from the passage,
     * and another reader's probe on a private passage cannot exist.
     */
    private function purgePrivateReadingPassages(int $userId): void
    {
        if (! $this->hasColumns('reading_passages', ['id', 'user_id', 'visibility'])) {
            return;
        }

        $passageIds = DB::table('reading_passages')
            ->where('user_id', $userId)
            ->where('visibility', '!=', 'public')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->filter()
            ->values()
            ->all();

        if ($passageIds === []) {
            return;
        }

        if ($this->hasColumns('reading_probes', ['reading_passage_id'])) {
            $this->deleteByIds('reading_probes', 'reading_passage_id', $passageIds);
        }

        $this->deleteByIds('reading_passages', 'id', $passageIds);
    }

    // The row stays: other readers' results cascade from it.
    private function blankTrashedPublicPassages(int $userId): void
    {
        if (! $this->hasColumns('reading_passages', ['user_id', 'visibility', 'title', 'body', 'cover_media_id', 'deleted_at'])) {
            return;
        }

        DB::table('reading_passages')
            ->where('user_id', $userId)
            ->where('visibility', 'public')
            ->whereNotNull('deleted_at')
            ->update(['title' => '', 'body' => '', 'cover_media_id' => null]);
    }

    /**
     * @param  array<int, int>  $mediaAssetIds
     */
    public function purgeMediaAssets(array $mediaAssetIds, int $userId): void
    {
        $this->deleteMediaAssets($mediaAssetIds, $userId);
    }

    public function flushCaches(int $userId): void
    {
        $this->flushUserCaches($userId);
    }

    /**
     * The sets the close trashed go for good, child rows first: `content_items` and
     * `content_item_options` cascade, but the cascade never fires on a soft-deleted parent and
     * `game_builder_drafts.content_set_id` is `SET NULL`, so the rows are deleted explicitly.
     */
    private function purgeTrashedSets(int $userId): void
    {
        if (! $this->hasColumns('content_sets', ['id', 'owner_id', 'deleted_at'])) {
            return;
        }

        $setIds = DB::table('content_sets')
            ->where('owner_id', $userId)
            ->whereNotNull('deleted_at')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->filter()
            ->values()
            ->all();

        if ($setIds === []) {
            return;
        }

        if ($this->hasColumns('content_items', ['id', 'set_id'])) {
            $itemIds = DB::table('content_items')
                ->whereIn('set_id', $setIds)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->filter()
                ->values()
                ->all();

            if ($this->hasColumns('content_item_options', ['item_id'])) {
                $this->deleteByIds('content_item_options', 'item_id', $itemIds);
            }

            $this->deleteByIds('content_items', 'set_id', $setIds);
        }

        $this->deleteByIds('content_sets', 'id', $setIds);
    }

    /**
     * What a closed account must stop being: a public page, a live credential and an outbound
     * channel. `saved_items` is the exposure the public feed and the share links read without
     * ever looking at the owner's state, so the rows are trashed with the account's own close
     * time and a restore reverses exactly those. Returns the card tokens to delete at the
     * provider after the transaction commits.
     *
     * @return array<int, string>
     */
    private function closeExposureAndCredentials(int $userId, string $email, Carbon $closedAt): array
    {
        if ($this->hasColumns('saved_items', ['user_id', 'deleted_at'])) {
            DB::table('saved_items')
                ->where('user_id', $userId)
                ->whereNull('deleted_at')
                ->update(['deleted_at' => $closedAt, 'updated_at' => $closedAt]);
        }

        // `user_known_devices` before `user_devices`: it points at the device row it last saw.
        foreach ([
            'saved_item_share_links' => 'user_id',
            'auth_verification_codes' => 'user_id',
            'browser_push_subscriptions' => 'user_id',
            'user_recent_searches' => 'user_id',
            'user_known_devices' => 'user_id',
            'user_devices' => 'user_id',
        ] as $table => $column) {
            if ($this->hasColumns($table, [$column])) {
                DB::table($table)->where($column, $userId)->delete();
            }
        }

        if ($email !== '' && $this->hasColumns('auth_verification_codes', ['email'])) {
            DB::table('auth_verification_codes')->where('email', $email)->delete();
        }

        return $this->closeSavedCards($userId);
    }

    /**
     * The removal sequence `CardTokenController::destroy()` uses, per card: a provider-managed
     * subscription keeps its flags, because clearing them drops it out of the provider-renewal
     * query and reopens the ARCH-31 double purchase.
     *
     * @return array<int, string>
     */
    private function closeSavedCards(int $userId): array
    {
        if (! $this->hasColumns('payment_methods', ['user_id', 'status', 'card_token'])) {
            return [];
        }

        $methods = PaymentMethod::query()->where('user_id', $userId)->get();

        if ($methods->isEmpty()) {
            return [];
        }

        Subscription::query()
            ->whereIn('payment_method_id', $methods->modelKeys())
            ->whereNot(fn (Builder $providerManaged) => $providerManaged->providerManaged())
            ->update(['auto_renew' => false, 'payment_method_id' => null]);

        $tokens = [];

        foreach ($methods as $method) {
            $token = (string) $method->card_token;

            if ($token !== '') {
                $tokens[] = $token;
            }

            $method->forceFill(['status' => PaymentMethod::STATUS_REMOVED])->save();
            $method->delete();
        }

        return $tokens;
    }

    /**
     * @param  array<int, string>  $tokens
     */
    private function forgetCardTokens(array $tokens, int $userId): void
    {
        foreach ($tokens as $token) {
            try {
                $deleted = $this->cardTokens->deleteToken($token);
            } catch (Throwable) {
                $deleted = false;
            }

            if (! $deleted) {
                Log::warning('billing.payment_method.provider_delete_failed', [
                    'user_id' => $userId,
                    'reason' => 'account_closed',
                ]);
            }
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
