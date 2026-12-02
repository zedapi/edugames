<?php

namespace App\Services\Games;

use App\Models\ContentSet;
use App\Models\OnlineQuizSubject;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which of an owner's sets stay editable once their allowance is spent (O-77(d)).
 *
 * Nothing is deleted and nothing stops being read, played, listed or made
 * private: an over-allowance set loses editing and nothing else. The answer is
 * derived at read time, never stored, so a purchase unfreezes instantly and no
 * batch job can half-run.
 *
 * The rank is `created_at`, not `updated_at` (owner decision 2026-09-17): a
 * recency rank that a save can reorder freezes a set the owner did not touch,
 * and unfreezing a set would require editing the very set that is frozen.
 */
class ContentFreeze
{
    /** @var array<string, list<int>> */
    private array $editableIds = [];

    /** @var array<int, bool> */
    private array $enforced = [];

    /** @var array<string, int|null> */
    private array $limits = [];

    private ?int $freeAllowance = null;

    private bool $freeAllowanceRead = false;

    public function __construct(
        private readonly GameSetQuota $quota,
        private readonly GameContentService $games,
    ) {}

    /**
     * Deleting and the visibility toggle deliberately do not call this — a lapsed
     * owner keeps control of their own work (O-75, O-77(d)) — so those paths stay
     * on `canManage()`.
     */
    public function canEdit(?User $user, ContentSet $set): bool
    {
        return $this->games->canManage($user, $set) && ! $this->frozen($user, $set);
    }

    public function subjectFrozen(?User $user, OnlineQuizSubject $subject): bool
    {
        if (! $user || (int) $subject->user_id !== (int) $user->getKey()) {
            return false;
        }

        if (! $this->isEnforced($user)) {
            return false;
        }

        $limit = $this->limitFor($user, GameSetQuota::SURFACE_ONLINE_QUIZ);

        if ($limit === null) {
            return false;
        }

        return ! in_array((int) $subject->getKey(), $this->editableSubjectIds($user, $limit), true);
    }

    /**
     * @return list<int>
     */
    private function editableSubjectIds(User $user, int $limit): array
    {
        $key = $user->getKey().'|'.GameSetQuota::SURFACE_ONLINE_QUIZ.'|'.$limit;

        return $this->editableIds[$key] ??= OnlineQuizSubject::query()
            ->where('user_id', $user->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(0, $limit))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    public function frozen(?User $user, ContentSet $set): bool
    {
        if (! $user || (int) $set->owner_id !== (int) $user->getKey()) {
            return false;
        }

        // The flag resolves before any query: a plan that lifts the meter, and a
        // `legacy_unlimited_game_sets` grandfather, cost nothing per request.
        if (! $this->isEnforced($user)) {
            return false;
        }

        $surface = $this->surfaceOf($set);
        $limit = $this->limitFor($user, $surface);

        if ($limit === null) {
            return false;
        }

        return ! in_array(
            (int) $set->getKey(),
            $this->editableIds($user, $surface, $limit),
            true,
        );
    }

    /**
     * `id` breaks the tie so two sets created in the same second cannot swap
     * places between two reads of the same page.
     *
     * @return list<int>
     */
    private function editableIds(User $user, string $surface, int $limit): array
    {
        $key = $user->getKey().'|'.$surface.'|'.$limit;

        return $this->editableIds[$key] ??= ContentSet::query()
            ->where('type', GameContentService::SET_TYPE)
            ->where('owner_id', $user->getKey())
            ->where(fn (Builder $builder): Builder => $this->scopeToSurface($builder, $surface))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(0, $limit))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * `config->supported_games` says where a set can be played and is deliberately
     * not read here: the quota charged one surface at creation, so counting a set
     * against a second one would freeze it twice over.
     */
    private function surfaceOf(ContentSet $set): string
    {
        return $this->games->normalizeGameKey((string) data_get($set->config, 'game_key'));
    }

    private function scopeToSurface(Builder $builder, string $surface): Builder
    {
        $builder->where('config->game_key', $surface);

        // Rows that predate the key are tug-of-war sets, the same reading the hub
        // listing uses.
        if ($surface === GameContentService::GAME_TUG_OF_WAR) {
            $builder->orWhereNull('config->game_key');
        }

        return $builder;
    }

    /**
     * Used by the expiry warnings, which run while the paid period is still live,
     * so `frozen()` cannot answer it.
     */
    public function wouldFreezeCount(array $userIds): int
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));

        if ($userIds === []) {
            return 0;
        }

        $limit = $this->freeAllowance();

        if ($limit === null) {
            return 0;
        }

        $over = static fn (iterable $rows): int => array_sum(
            array_map(static fn (object $row): int => max(0, (int) $row->total - $limit), iterator_to_array($rows, false)),
        );

        $sets = ContentSet::query()
            ->selectRaw('owner_id, '.$this->gameKeyExpression().' as surface, count(*) as total')
            ->where('type', GameContentService::SET_TYPE)
            ->whereIn('owner_id', $userIds)
            ->groupBy('owner_id', 'surface')
            ->get();

        $subjects = OnlineQuizSubject::query()
            ->selectRaw('user_id, count(*) as total')
            ->whereIn('user_id', $userIds)
            ->groupBy('user_id')
            ->get();

        return $over($sets) + $over($subjects);
    }

    /**
     * `null` means the free tier does not meter, and nothing would freeze.
     */
    private function freeAllowance(): ?int
    {
        // The expiry sweep asks once per subscription in a chunked loop, so a fresh
        // pair of queries per call would scale with the batch rather than with the
        // one plan row it reads.
        if ($this->freeAllowanceRead) {
            return $this->freeAllowance;
        }

        $this->freeAllowanceRead = true;

        $planId = Plan::query()->where('code', FreeSubscriptionService::PLAN_CODE)->value('id');

        $feature = $planId === null ? null : PlanFeature::query()
            ->where('plan_id', $planId)
            ->where('feature_key', GameSetQuota::FEATURE)
            ->first();

        if ($feature !== null) {
            return $this->freeAllowance = $feature->unlimited
                ? null
                : max(0, (int) $feature->limit_value);
        }

        // The absent row meters as this fallback, so the warning matches the freeze.
        $fallback = config('plans.free_fallback_limits.'.GameSetQuota::FEATURE);

        return $this->freeAllowance = is_array($fallback)
            ? max(0, (int) ($fallback['limit'] ?? 0))
            : null;
    }

    private function gameKeyExpression(): string
    {
        $default = GameContentService::GAME_TUG_OF_WAR;

        return match (DB::connection()->getDriverName()) {
            'sqlite' => "COALESCE(json_extract(content_sets.config, '$.game_key'), '{$default}')",
            'pgsql' => "COALESCE(content_sets.config ->> 'game_key', '{$default}')",
            default => "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(content_sets.config, '$.game_key')), '{$default}')",
        };
    }

    /**
     * The read-only state is the free fallback (O-77(c)/(d)): a paid plan's per-period
     * allowance meters creation and never freezes what the plan already holds.
     */
    private function isEnforced(User $user): bool
    {
        return $this->enforced[$user->getKey()] ??= $this->quota->enforced($user)
            && $this->quota->onFreePlan($user);
    }

    /**
     * `null` means the surface is unmetered, which is a real answer and not a miss,
     * so the memo is keyed on presence rather than on the value.
     */
    private function limitFor(User $user, string $surface): ?int
    {
        $key = $user->getKey().'|'.$surface;

        if (! array_key_exists($key, $this->limits)) {
            $limit = $this->quota->snapshot($user, $surface)['limit'];
            $this->limits[$key] = $limit === null ? null : (int) $limit;
        }

        return $this->limits[$key];
    }
}
