<?php

namespace App\Services\Games;

use App\Models\ContentSet;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Billing\PaidSubscription;
use App\Services\Materials\MaterialUsageService;
use App\Services\Media\CdnTimeBudget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class GameSetQuota
{
    public const FEATURE = 'game_set';

    /**
     * Online-quiz subjects are the one creation surface that is not a game key,
     * so they carry their own scope beside the eight in games.supported_games.
     */
    public const SURFACE_ONLINE_QUIZ = 'online_quiz';

    public const FAIR_USE_DEFAULT_LIMIT = 100;

    public const FAIR_USE_DEFAULT_WINDOW_DAYS = 30;

    public const TOMBSTONE_DEFAULT_RETENTION_DAYS = 90;

    public const TOMBSTONE_MIN_RETENTION_DAYS = 30;

    public function __construct(
        private readonly MaterialUsageService $usage,
        private readonly FreeSubscriptionService $freeSubscriptions,
    ) {}

    /**
     * Every creation surface the allowance covers. This is the partition: a
     * scoped plan counts one bucket per entry here, so a key missing from it
     * would silently merge two surfaces into one bucket.
     *
     * @return list<string>
     */
    public function surfaces(): array
    {
        return [
            ...array_keys((array) config('games.supported_games', [])),
            self::SURFACE_ONLINE_QUIZ,
        ];
    }

    /**
     * Whether this user's plan counts the allowance once per surface rather
     * than from one shared pool. Absent plan, absent code and an unlisted plan
     * all read as the shared pool, which is the narrower grant.
     */
    public function scoped(User $user): bool
    {
        $code = $user->loadMissing('activeSubscription.plan')->activeSubscription?->plan?->code;

        if (! is_string($code) || $code === '') {
            return false;
        }

        return in_array(self::FEATURE, (array) config('plans.scoped_features.'.$code, []), true);
    }

    public function renewsMonthly(User $user): bool
    {
        $feature = $user->loadMissing('activeSubscription.plan.features')
            ->activeSubscription?->plan?->features?->firstWhere('feature_key', self::FEATURE);

        return $feature !== null && $feature->period === 'monthly';
    }

    /**
     * @return array{allowed: bool, limit: int|null, remaining: int|null, used: int, unlimited: bool, subscription: array{status: string, plan: array{code: string, name: string}|null, current_period_ends_at: string|null}|null, feature: string}
     */
    public function snapshot(User $user, string $surface): array
    {
        return $this->usage->snapshot($user, self::FEATURE, $this->scopeFor($user, $surface));
    }

    /**
     * Whether creation must be metered for this user. Only an explicit
     * unlimited feature row lifts the meter; an absent row denies — a user with
     * no active subscription and a subscribed plan that omits the row are both
     * metered, and consume() then fails closed.
     */
    public function enforced(User $user): bool
    {
        $this->freeSubscriptions->ensure($user);

        if (! $user->activeSubscription()->exists()) {
            return true;
        }

        if (! config('plans.game_set_enforced')) {
            return false;
        }

        if ($this->grandfathered($user)) {
            return false;
        }

        return ! $this->usage->unlimited($user, self::FEATURE);
    }

    public function creationGate(User $user, string $surface, bool $withOffers = true): CreationGate
    {
        if ($this->enforced($user)) {
            $snapshot = $this->snapshot($user, $surface);
            $renewsAt = $this->renewsMonthly($user) ? $this->monthlyResetAt($user) : null;

            if ($snapshot['allowed']) {
                return $this->gate($user, $surface, true, true, null, $snapshot['remaining'], $renewsAt, false);
            }

            return $this->gate($user, $surface, false, true, $this->exhaustedReason($user), 0, $renewsAt, $withOffers);
        }

        if ($this->fairUseReached($user)) {
            return $this->gate($user, $surface, false, false, CreationGate::REASON_FAIR_USE, 0, null, $withOffers);
        }

        return $this->gate($user, $surface, true, false, null, null, null, false);
    }

    public function exhaustedReason(User $user): string
    {
        return match (true) {
            $this->scoped($user) => CreationGate::REASON_FREE_SCOPED_USED,
            $this->renewsMonthly($user) => CreationGate::REASON_MONTHLY_EXHAUSTED,
            default => CreationGate::REASON_PLAN_EXHAUSTED,
        };
    }

    public function planCode(User $user): ?string
    {
        $code = $user->loadMissing('activeSubscription.plan')->activeSubscription?->plan?->code;

        return is_string($code) && $code !== '' ? $code : null;
    }

    public function fairUseReached(User $user): bool
    {
        if ($this->onFreePlan($user)) {
            return false;
        }

        return $this->fairUseCreatedCount($user) >= $this->fairUseLimit();
    }

    public function fairUseCreatedCount(User $user): int
    {
        $since = now()->subDays($this->fairUseWindowDays());

        $sets = ContentSet::withTrashed()
            ->where('owner_id', $user->getKey())
            ->where('type', GameContentService::SET_TYPE)
            ->where('created_at', '>=', $since)
            ->count();

        $subjects = OnlineQuizSubject::query()
            ->where('user_id', $user->getKey())
            ->where('created_at', '>=', $since)
            ->count();

        $deletedSubjects = DB::table('online_quiz_subject_deletions')
            ->where('user_id', $user->getKey())
            ->where('subject_created_at', '>=', $since)
            ->count();

        return $sets + $subjects + $deletedSubjects;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function serializedCreation(User $user, callable $callback): mixed
    {
        return Cache::lock('game-set-create:'.$user->getKey(), 30 + CdnTimeBudget::webSeconds())->block(10, $callback);
    }

    public function fairUseLimit(): int
    {
        return $this->positiveSetting('plans.game_set_fair_use.limit', self::FAIR_USE_DEFAULT_LIMIT);
    }

    public function fairUseWindowDays(): int
    {
        return $this->positiveSetting('plans.game_set_fair_use.window_days', self::FAIR_USE_DEFAULT_WINDOW_DAYS);
    }

    public function tombstoneRetentionDays(): int
    {
        return max(
            self::TOMBSTONE_MIN_RETENTION_DAYS,
            $this->fairUseWindowDays(),
            $this->positiveSetting('plans.game_set_fair_use.tombstone_retention_days', self::TOMBSTONE_DEFAULT_RETENTION_DAYS),
        );
    }

    public function consume(User $user, string $surface): void
    {
        $this->usage->consume($user, self::FEATURE, $this->scopeFor($user, $surface));
    }

    public function rollback(User $user, string $surface): void
    {
        $this->usage->rollback($user, self::FEATURE, $this->scopeFor($user, $surface));
    }

    /**
     * Plan tier behind the per-set question ceiling, which is a plan rule
     * rather than a quota one and therefore survives the enforcement flag.
     */
    public function onFreePlan(User $user): bool
    {
        $this->freeSubscriptions->ensure($user);

        // Absent entitlement fails closed to the free tier: a spent free grant, a
        // lapsed paid plan, or a released seat mirror must never read as paid.
        return ! PaidSubscription::held($user);
    }

    /**
     * How many questions one set on this surface may hold: the free tier at
     * games.questions.free_max, every other plan at games.questions.paid_max.
     * It never falls below the smallest set the surface can publish, and never
     * below a set's current size, so an oversized legacy set can still be
     * trimmed but never grown.
     */
    public function questionCeiling(User $user, string $surface, int $existingCount = 0): int
    {
        $cap = $this->onFreePlan($user)
            ? (int) config('games.questions.free_max', 10)
            : (int) config('games.questions.paid_max', 60);

        return max($cap, $this->publishableFloor($surface), $existingCount);
    }

    public function questionLimitReached(User $user, string $surface, int $count): ?int
    {
        // Below the lowest cap no plan can refuse, so the plan lookup stays off the
        // happy path of a set that is nowhere near its ceiling.
        if ($count < min((int) config('games.questions.free_max', 10), (int) config('games.questions.paid_max', 60))) {
            return null;
        }

        $max = $this->questionCeiling($user, $surface);

        return $count < $max ? null : $max;
    }

    /**
     * The smallest set this surface can hold that may still go public. Only
     * jeopardy differs: its items exist as categories x rows, and the smallest
     * legal board at or above the public minimum is 3 x 4, so a flat ceiling of
     * 10 would leave every free board permanently private.
     */
    private function publishableFloor(string $surface): int
    {
        if ($surface !== GameContentService::GAME_JEOPARDY) {
            return GameContentService::PUBLIC_MIN_ITEMS;
        }

        $boards = [];

        foreach (range((int) config('games.jeopardy.min_categories', 3), (int) config('games.jeopardy.max_categories', 5)) as $categories) {
            foreach (range((int) config('games.jeopardy.min_rows', 3), (int) config('games.jeopardy.max_rows', 6)) as $rows) {
                $cells = (int) $categories * (int) $rows;

                if ($cells >= GameContentService::PUBLIC_MIN_ITEMS) {
                    $boards[] = $cells;
                }
            }
        }

        return $boards === [] ? GameContentService::PUBLIC_MIN_ITEMS : min($boards);
    }

    /**
     * The bucket key. A shared-pool plan always uses '' so every surface spends
     * the one pool. A scoped plan must name a surface this quota knows: an
     * unknown or empty one would merge every game into a single bucket and hand
     * back the other eight allowances, so it throws rather than defaulting.
     */
    private function scopeFor(User $user, string $surface): string
    {
        if (! $this->scoped($user)) {
            return '';
        }

        if (! in_array($surface, $this->surfaces(), true)) {
            throw new InvalidArgumentException('Unknown game-set surface ['.$surface.']; a scoped plan cannot be metered without one.');
        }

        return $surface;
    }

    private function gate(User $user, string $surface, bool $allowed, bool $metered, ?string $reason, ?int $remaining, ?Carbon $renewsAt, bool $withOffers): CreationGate
    {
        return new CreationGate(
            surface: $surface,
            allowed: $allowed,
            metered: $metered,
            reason: $reason,
            remaining: $remaining,
            renewsAt: $renewsAt,
            existingSet: $withOffers ? $this->latestOnSurface($user, $surface) : null,
            freeSurfacesLeft: $withOffers && $reason === CreationGate::REASON_FREE_SCOPED_USED
                ? $this->freeSurfacesLeft($user, $surface)
                : [],
            planCode: $this->planCode($user),
            renewsWithPlan: $renewsAt !== null && $this->nextMonthlyWindowAt($user) === null,
        );
    }

    private function monthlyResetAt(User $user): ?Carbon
    {
        $subscription = $user->loadMissing('activeSubscription')->activeSubscription;

        return $subscription === null ? null : $this->usage->monthlyResetAt($subscription);
    }

    private function nextMonthlyWindowAt(User $user): ?Carbon
    {
        $subscription = $user->loadMissing('activeSubscription')->activeSubscription;

        return $subscription === null ? null : $this->usage->nextMonthlyWindowAt($subscription);
    }

    private function latestOnSurface(User $user, string $surface): ContentSet|OnlineQuizSubject|null
    {
        if ($surface === self::SURFACE_ONLINE_QUIZ) {
            return OnlineQuizSubject::query()
                ->where('user_id', $user->getKey())
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();
        }

        return ContentSet::query()
            ->where('type', GameContentService::SET_TYPE)
            ->where('owner_id', $user->getKey())
            ->where(function (Builder $builder) use ($surface): void {
                $builder->where('config->game_key', $surface);

                if ($surface === GameContentService::GAME_TUG_OF_WAR) {
                    $builder->orWhereNull('config->game_key');
                }
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return list<string>
     */
    private function freeSurfacesLeft(User $user, string $surface): array
    {
        if (! $this->scoped($user)) {
            return [];
        }

        return array_values(array_filter(
            $this->surfaces(),
            fn (string $candidate): bool => $candidate !== $surface && $this->snapshot($user, $candidate)['allowed'],
        ));
    }

    private function positiveSetting(string $key, int $default): int
    {
        $raw = config($key);

        if (! is_int($raw) && ! is_string($raw)) {
            return $default;
        }

        $value = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $value === false ? $default : $value;
    }

    private function grandfathered(User $user): bool
    {
        return (bool) $user->loadMissing('activeSubscription')
            ->activeSubscription?->legacy_unlimited_game_sets;
    }
}
