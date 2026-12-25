<?php

namespace App\Services\Analytics;

use App\Http\Middleware\RecordVisitorAnalytics;
use App\Models\ContentSet;
use App\Models\DailyActiveCountryStat;
use App\Models\DailyActiveGuestCountryStat;
use App\Models\DailyActiveGuestTotal;
use App\Models\DailyGameCountryStat;
use App\Models\DailyGameStat;
use App\Models\DailyGuestExperimentStat;
use App\Models\DailyUserActivityStat;
use App\Models\DailyUserCountryStat;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Games\GuestPlayExperiment;
use App\Services\Home\HomeCardEvents;
use App\Services\Home\HomeCardFold;
use App\Support\GuestBinding;
use App\Support\GuestNetworkExclusions;
use App\Support\RequestCountry;
use App\Support\SafeExternalFailure;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\ValidationException;

class DailyAnalyticsService
{
    public const CONTEXT_CONTENT_SET = 'content_set';

    public const CONTEXT_DEMO = 'demo';

    public const CONTEXT_FREE_GAME = 'free_game';

    /**
     * A reading passage is not a content set, so its rounds are counted against the
     * passage's public id and `daily_game_stats.content_set_id` stays null.
     */
    public const CONTEXT_READING_PASSAGE = 'reading_passage';

    /**
     * The site-wide row: one per day, holding the page-view count and the union of
     * every visitor seen that day, whatever surface they were seen on.
     */
    public const CONTEXT_PAGE = 'page';

    public const GAME_PAGE_VIEW = 'page_view';

    private const FOLD_BATCH_SIZE = 200;

    public const EVENT_CHECKOUT_START = 'checkout_start';

    public const EVENT_CHECKOUT_VIEWED = 'checkout_viewed';

    public const EVENT_CHECKOUT_REJECTED = 'checkout_rejected';

    public const EVENT_PRICING_VIEWED = 'pricing_viewed';

    public const CHECKOUT_STAGE_SUBMIT = 'submit';

    public const CHECKOUT_STAGE_CARD_REQUEST = 'card_request';

    public const CHECKOUT_STAGE_CARD_VERIFY = 'card_verify';

    public const CHECKOUT_REJECTION_FIELDS = [
        'plan_code', 'payment_method', 'promo_code', 'accept_renewal_terms',
        'card_number', 'expire_date', 'method_id', 'sms_code', 'auto_renew',
    ];

    public const EVENT_PAYMENT_FAILED = 'payment_failed';

    public const EVENT_PAYMENT_CANCELLED = 'payment_cancelled';

    public const EVENT_PROMO_APPLIED = 'promo_applied';

    public const EVENT_SUBSCRIPTION_RENEWED = 'subscription_renewed';

    public const EVENT_CONTENT_SAVE = 'content_save';

    public const EVENT_CREATE_GATE_SHOWN = 'create_gate_shown';

    public const EVENT_CREATE_REFUSED = 'create_refused';

    public const EVENT_GAMEPLAY_START = 'gameplay_start';

    public const EVENT_GAMEPLAY_SUBMIT = 'gameplay_submit';

    public const EVENT_LOGIN_FAILURE = 'login_failure';

    public const EVENT_LOGIN_SUCCESS = 'login_success';

    public const EVENT_MATERIAL_GENERATE = 'material_generate';

    public const EVENT_ONLINE_ROOM_INVITE_OPENED = 'online_room_invite_opened';

    public const EVENT_PAYMENT_SUCCESS = 'payment_success';

    public const EVENT_PROFILE_EMAIL_CHANGE_REQUEST = 'profile_email_change_request';

    public const EVENT_PROFILE_EMAIL_CHANGE_VERIFY = 'profile_email_change_verify';

    public const EVENT_PROFILE_LOCALE_UPDATE = 'profile_locale_update';

    public const EVENT_PROFILE_PASSWORD_UPDATE = 'profile_password_update';

    public const EVENT_PROFILE_UPDATE = 'profile_update';

    public const NON_ACTIVITY_EVENTS = [
        self::EVENT_LOGIN_FAILURE,
        self::EVENT_PAYMENT_SUCCESS,
        self::EVENT_PAYMENT_FAILED,
        self::EVENT_PAYMENT_CANCELLED,
        self::EVENT_SUBSCRIPTION_RENEWED,
        self::EVENT_PROMO_APPLIED,
    ];

    /**
     * The context of EVENT_ONLINE_ROOM_INVITE_OPENED is "<mode>:<link>": the room mode the
     * link was built for, so an opened link groups the way the rooms themselves are, and
     * which of the host's two share surfaces it came from. A daily counter, so it answers
     * opens against rooms created, never which room was opened.
     */
    public const ONLINE_ROOM_MODES = ['math', 'subject'];

    public const ONLINE_ROOM_MODE_UNKNOWN = 'unknown';

    public const ONLINE_ROOM_LINKS = ['invite', 'code'];

    public const USER_COUNTRY_RETENTION_DAYS = 365;

    public const GUEST_ACTIVITY_CONTEXTS = [
        self::CONTEXT_CONTENT_SET,
        self::CONTEXT_DEMO,
        self::CONTEXT_FREE_GAME,
        self::CONTEXT_READING_PASSAGE,
    ];

    private const FOLD_VERSION_CACHE_KEY = 'analytics:fold-version';

    private const GUEST_SINCE_KEY = 'analytics:guest-capture-since';

    private bool $guestWriteReported = false;

    /**
     * Injected rather than resolved per event: the reader behind the country and ASN
     * lookups memoises per address, so one instance for the life of this service is one
     * mmdb reader for the whole request instead of one per recorded play.
     */
    public function __construct(
        private readonly RequestCountry $countries,
        private readonly GuestNetworkExclusions $exclusions,
    ) {}

    public function recordGamePlay(
        string $context,
        string $gameKey,
        ?string $subjectKey = null,
        ?int $contentSetId = null,
        int $count = 1,
    ): void {
        $this->tryRecordGamePlay($context, $gameKey, $subjectKey, $contentSetId, $count);
    }

    public function tryRecordGamePlay(
        string $context,
        string $gameKey,
        ?string $subjectKey = null,
        ?int $contentSetId = null,
        int $count = 1,
    ): bool {
        $context = trim($context);
        $game = trim($gameKey);
        $subject = $this->normalizeSubjectKey($subjectKey);

        if ($context === '' || $game === '' || $count < 1) {
            return true;
        }

        $date = $this->statsDate();
        $field = implode('|', [
            $context,
            $game,
            $subject,
            max(0, (int) $contentSetId),
        ]);

        if (! $this->incrementGameCounters($date, $field, $context, $game, $count)) {
            return false;
        }

        $this->recordActiveGuest($date, $context);

        return true;
    }

    /**
     * One HTML page view. Guarded by the caller's flag: this is the only writer of the
     * site-wide row's play count.
     */
    public function recordPageView(): void
    {
        $this->recordGamePlay(self::CONTEXT_PAGE, self::GAME_PAGE_VIEW);

        $request = $this->currentRequest();

        if ($request !== null) {
            app(HomeCardEvents::class)->recordReturn($request);
        }
    }

    public function recordUserEvent(
        string $eventKey,
        ?Authenticatable $user = null,
        ?string $contextKey = null,
        int $count = 1,
    ): void {
        $event = trim($eventKey);

        if ($event === '' || $count < 1) {
            return;
        }

        if ($user === null
            && in_array($event, [self::EVENT_GAMEPLAY_START, self::EVENT_GAMEPLAY_SUBMIT], true)
            && RecordVisitorAnalytics::isBotAgent(request()->userAgent())) {
            return;
        }

        $date = $this->statsDate();
        $userId = (int) ($user?->getAuthIdentifier() ?: 0);
        $actorKey = $userId > 0 ? 'u:'.$userId : 'guest';
        $context = $this->normalizeSubjectKey($contextKey);
        $field = implode('|', [$actorKey, $userId, $event, $context]);

        $this->incrementActivity($date, $field, $this->userCountryField($event, $userId), $count);
    }

    private function userCountryField(string $event, int $userId): ?string
    {
        if ($userId < 1 || in_array($event, self::NON_ACTIVITY_EVENTS, true)) {
            return null;
        }

        try {
            if ($this->isImpersonating()) {
                return null;
            }

            $country = $this->visitorCountry();
        } catch (\Throwable) {
            return null;
        }

        return $country === '' ? null : $userId.'|'.$country;
    }

    public function isImpersonating(): bool
    {
        $request = $this->currentRequest();

        return $request !== null
            && $request->hasSession()
            && (int) $request->session()->get(AdminImpersonationService::SESSION_IMPERSONATOR_ID, 0) > 0;
    }

    public function recordCheckoutRejection(?Authenticatable $user, string $stage, ValidationException $exception): void
    {
        $field = (string) array_key_first($exception->errors());
        $reason = in_array($field, self::CHECKOUT_REJECTION_FIELDS, true) ? $field : 'other';

        $this->recordUserEvent(self::EVENT_CHECKOUT_REJECTED, $user, $stage.':'.$reason);
    }

    /**
     * @param  array<int, int>  $contentSetIds
     * @return array<int, int>
     */
    public function pendingContentSetCounts(array $contentSetIds, string $gameKey): array
    {
        $fields = [];

        foreach ($contentSetIds as $contentSetId) {
            $setId = max(0, (int) $contentSetId);

            if ($setId <= 0) {
                continue;
            }

            $fields[$setId] = implode('|', [
                self::CONTEXT_CONTENT_SET,
                trim($gameKey),
                (string) $setId,
                $setId,
            ]);
        }

        return $this->readPendingFields($fields);
    }

    /**
     * Not-yet-flushed demo plays, keyed by demo slug.
     *
     * The hash holds the running daily total, so callers must combine it with
     * the persisted row for today using max(), never a sum.
     *
     * @param  array<int, string>  $demoSlugs
     * @return array<string, int>
     */
    public function pendingDemoCounts(array $demoSlugs, string $gameKey, string $context = self::CONTEXT_DEMO): array
    {
        $fields = [];

        foreach ($demoSlugs as $demoSlug) {
            $slug = $this->normalizeSubjectKey((string) $demoSlug);

            if ($slug === '' || isset($fields[$slug])) {
                continue;
            }

            $fields[$slug] = implode('|', [
                $context,
                trim($gameKey),
                $slug,
                0,
            ]);
        }

        return $this->readPendingFields($fields);
    }

    /**
     * Not-yet-flushed plays of the admin free-game widget, keyed by pending date.
     *
     * One hGetAll per pending day covers both the free-game fields and every subject
     * of the extra game across its contexts, so one read failure drops the whole
     * live layer instead of leaving a partial day. Each day stays its own bucket:
     * the hash holds that day's running total, which callers reconcile with the
     * persisted row of the same date using max(), never a sum.
     *
     * @param  array<int, string>  $gameKeys
     * @param  array<int, string>  $extraContexts
     * @return array{available: bool, days: array<string, int>}
     */
    public function pendingFreeGamePlaysByDate(array $gameKeys, string $extraGameKey = '', array $extraContexts = []): array
    {
        $freeFields = [];

        foreach ($gameKeys as $gameKey) {
            $freeFields[implode('|', [self::CONTEXT_FREE_GAME, trim((string) $gameKey), $this->normalizeSubjectKey(null), 0])] = true;
        }

        $extraGame = trim($extraGameKey);
        $wanted = array_fill_keys(array_map(static fn (string $context): string => trim($context), $extraContexts), true);
        $days = [];

        foreach ($this->pendingDates() as $date) {
            try {
                $values = Redis::hGetAll($this->gameHashKey($date));
            } catch (\Throwable) {
                return ['available' => false, 'days' => []];
            }

            $total = 0;

            foreach (is_array($values) ? $values : [] as $field => $count) {
                [$context, $fieldGame] = array_pad(explode('|', (string) $field, 3), 2, '');

                if (isset($freeFields[(string) $field]) || ($fieldGame === $extraGame && isset($wanted[$context]))) {
                    $total += max(0, (int) $count);
                }
            }

            $days[$date->toDateString()] = $total;
        }

        return ['available' => true, 'days' => $days];
    }

    /**
     * @return array{game_stats:int,user_activities:int,country_stats:int,user_countries:int,guest_countries:int,guest_experiments:int}
     */
    public function flush(?CarbonInterface $date = null): array
    {
        $targetDate = $date ? CarbonImmutable::instance($date)->startOfDay() : CarbonImmutable::yesterday();
        $callback = function () use ($targetDate): array {
            try {
                return [
                    'game_stats' => $this->flushGameStats($targetDate),
                    'user_activities' => $this->flushUserActivities($targetDate),
                    'country_stats' => $this->flushCountryStats($targetDate),
                    'user_countries' => $this->flushUserCountries($targetDate),
                    'guest_countries' => $this->flushGuestCountries($targetDate),
                    'guest_experiments' => $this->flushGuestExperiments($targetDate),
                ];
            } finally {
                // The day now has persisted rows, so the pending readers must stop adding its
                // Redis hash on top of them; without this they double count for the cache window.
                $this->forgetFlushedFlag($targetDate);
            }
        };

        try {
            // The lock has to outlive the whole fold, not the first statement of it:
            // a lease shorter than the run expires under the holder and hands a second
            // worker the day that is still being written.
            $result = Cache::store((string) config('games.stats.store', config('cache.default')))
                ->lock($this->flushLockKey($targetDate), $this->flushLockSeconds())
                ->block(5, $callback);
        } catch (LockTimeoutException) {
            // Another flush holds the day. Running the callback anyway would be the
            // second concurrent flush the lock exists to prevent, and the hashes live
            // eight days, so skipping costs nothing the next run cannot recover.
            Log::warning('analytics.flush_lock_timeout', ['date' => $targetDate->toDateString()]);

            return ['game_stats' => 0, 'user_activities' => 0, 'country_stats' => 0, 'user_countries' => 0, 'guest_countries' => 0, 'guest_experiments' => 0];
        }

        return $result;
    }

    /**
     * @return array{date:string,as_of:string,available:bool,has_data:bool,plays:int|null,page_views:int|null,unique_visitors:int|null,unique_logins:int|null,active_user_ids:array<int, int>}
     */
    public function snapshotFor(CarbonInterface $date): array
    {
        $day = CarbonImmutable::instance($date)->startOfDay();
        $snapshot = [
            'date' => $day->toDateString(),
            'as_of' => now()->toIso8601String(),
            'available' => false,
            'has_data' => false,
            'plays' => null,
            'page_views' => null,
            'unique_visitors' => null,
            'unique_logins' => null,
            'active_user_ids' => [],
        ];

        try {
            $games = Redis::hGetAll($this->gameHashKey($day));
            $visitors = Redis::pfCount($this->gameVisitorKey($day, $this->siteVisitorField()));
            $activities = Redis::hGetAll($this->activityHashKey($day));
        } catch (\Throwable $e) {
            report($e);

            return $snapshot;
        }

        if (! is_array($games) || ! is_array($activities) || ! is_numeric($visitors)) {
            report(new \RuntimeException('Analytics snapshot read returned an unexpected Redis reply.'));

            return $snapshot;
        }

        $plays = 0;
        $pageViews = 0;

        foreach ($games as $field => $count) {
            $context = explode('|', (string) $field, 2)[0];

            if ((string) $field === $this->siteVisitorField()) {
                $pageViews = max(0, (int) $count);
            } elseif ($context !== self::CONTEXT_PAGE) {
                $plays += max(0, (int) $count);
            }
        }

        $active = [];
        $logins = [];

        foreach ($activities as $field => $count) {
            [, $userId, $event] = array_pad(explode('|', (string) $field, 4), 3, '');
            $userId = (int) $userId;

            if ($userId < 1 || (int) $count < 1) {
                continue;
            }

            if (! in_array($event, self::NON_ACTIVITY_EVENTS, true)) {
                $active[$userId] = true;
            }

            if ($event === self::EVENT_LOGIN_SUCCESS) {
                $logins[$userId] = true;
            }
        }

        return [
            ...$snapshot,
            'available' => true,
            'has_data' => $games !== [] || $activities !== [],
            'plays' => $plays,
            'page_views' => $pageViews,
            'unique_visitors' => max(0, (int) $visitors),
            'unique_logins' => count($logins),
            'active_user_ids' => array_keys($active),
        ];
    }

    /**
     * @return array{game_stats:int,user_activities:int,country_stats:int,user_countries:int,guest_countries:int,guest_experiments:int,home_cards:int}
     */
    public function flushRecent(?CarbonInterface $throughDate = null, int $days = 7): array
    {
        $through = $throughDate ? CarbonImmutable::instance($throughDate)->startOfDay() : CarbonImmutable::yesterday();
        $window = max(1, $days);
        $totals = ['game_stats' => 0, 'user_activities' => 0, 'country_stats' => 0, 'user_countries' => 0, 'guest_countries' => 0, 'guest_experiments' => 0];

        for ($offset = 0; $offset < $window; $offset++) {
            $date = $through->subDays($offset);

            try {
                $result = $this->flush($date);
            } catch (\Throwable $e) {
                // One unfoldable day must not abandon the six older ones behind it: the
                // recovery window is the whole point of the loop. The date is named so
                // the run can be repeated for exactly that day.
                report($e::class === \RuntimeException::class && str_starts_with($e->getMessage(), 'analytics.')
                    ? $e
                    : new \RuntimeException('analytics.flush_day_failed: '.$e::class));
                Log::error('analytics.flush_day_failed', [
                    'date' => $date->toDateString(),
                    ...SafeExternalFailure::context($e),
                ]);

                continue;
            }

            $totals['game_stats'] += $result['game_stats'];
            $totals['user_activities'] += $result['user_activities'];
            $totals['country_stats'] += $result['country_stats'];
            $totals['user_countries'] += $result['user_countries'];
            $totals['guest_countries'] += $result['guest_countries'];
            $totals['guest_experiments'] += $result['guest_experiments'];
        }

        return [...$totals, 'home_cards' => $this->foldHomeCards()];
    }

    private function foldHomeCards(): int
    {
        try {
            return app(HomeCardFold::class)->run();
        } catch (\Throwable $e) {
            Log::error('home_cards.fold_step_failed', SafeExternalFailure::context($e));

            return 0;
        }
    }

    /**
     * Fold the guest experiment's Redis counters and sketches without turning an
     * unavailable Redis read into a row of zeros.
     */
    private function flushGuestExperiments(CarbonImmutable $date): int
    {
        $experiment = app(GuestPlayExperiment::class);
        $id = $experiment->id();

        if ($id === '' || ! $experiment->enabled()) {
            return 0;
        }

        try {
            $counters = Redis::hGetAll($experiment->counterKey($date));
            $rows = [];

            foreach ([GuestPlayExperiment::CONTROL, GuestPlayExperiment::SOFT, GuestPlayExperiment::HARD] as $variant) {
                $dailyGuestsKey = $experiment->sketchKey($date, $variant, GuestPlayExperiment::SKETCH_BUCKETED);
                $dailyExposedKey = $experiment->sketchKey($date, $variant, GuestPlayExperiment::SKETCH_EXPOSED);
                $cumulativeGuestsKey = $this->guestExperimentCumulativeKey($id, $variant, GuestPlayExperiment::SKETCH_BUCKETED);
                $cumulativeExposedKey = $this->guestExperimentCumulativeKey($id, $variant, GuestPlayExperiment::SKETCH_EXPOSED);

                // phpredis takes the source keys as one array, never as further arguments.
                Redis::command('pfmerge', [$cumulativeGuestsKey, [$cumulativeGuestsKey, $dailyGuestsKey]]);
                Redis::command('pfmerge', [$cumulativeExposedKey, [$cumulativeExposedKey, $dailyExposedKey]]);
                Redis::expire($cumulativeGuestsKey, 60 * 60 * 24 * 40);
                Redis::expire($cumulativeExposedKey, 60 * 60 * 24 * 40);

                $rows[$variant] = [
                    'guests_count' => max(0, (int) Redis::pfCount($dailyGuestsKey)),
                    'exposed_count' => max(0, (int) Redis::pfCount($dailyExposedKey)),
                    'cumulative_guests_count' => max(0, (int) Redis::pfCount($cumulativeGuestsKey)),
                    'cumulative_exposed_count' => max(0, (int) Redis::pfCount($cumulativeExposedKey)),
                ];

                foreach ([
                    GuestPlayExperiment::COUNTER_PLAY_PAGE_VIEWS,
                    GuestPlayExperiment::COUNTER_ROUND_STARTS,
                    GuestPlayExperiment::COUNTER_LIMIT_REACHED,
                    GuestPlayExperiment::COUNTER_REFUSALS,
                    GuestPlayExperiment::COUNTER_MODAL_MARKED,
                    GuestPlayExperiment::COUNTER_MODAL_DELIVERED,
                    GuestPlayExperiment::COUNTER_REGISTRATIONS,
                    GuestPlayExperiment::COUNTER_REGISTRATIONS_EXPOSED,
                    GuestPlayExperiment::COUNTER_UNBOUND_STARTS,
                    GuestPlayExperiment::COUNTER_EXEMPT_STARTS,
                ] as $counter) {
                    $rows[$variant][$counter] = max(0, (int) ($counters[$id.'|'.$variant.'|'.$counter] ?? 0));
                }

                foreach (['google', 'register', 'login'] as $destination) {
                    $counter = GuestPlayExperiment::COUNTER_GATE_CLICK_PREFIX.$destination;
                    $rows[$variant]['gate_clicks_'.$destination] = max(0, (int) ($counters[$id.'|'.$variant.'|'.$counter] ?? 0));
                }

                $rows[$variant]['stat_date'] = $date;
                $rows[$variant]['experiment'] = $id;
                $rows[$variant]['variant'] = $variant;
            }

            $this->backfillGuestExperimentReturnRate($date, $id);
        } catch (\Throwable $exception) {
            report($exception);
            Log::warning('analytics.guest_experiment_write_failed', [
                'date' => $date->toDateString(),
                'exception' => $exception::class,
            ]);

            return 0;
        }

        $written = 0;

        DB::transaction(function () use ($rows, &$written): void {
            foreach ($rows as $values) {
                $row = DailyGuestExperimentStat::query()
                    ->where('stat_date', $values['stat_date'])
                    ->where('experiment', $values['experiment'])
                    ->where('variant', $values['variant'])
                    ->lockForUpdate()
                    ->first();

                $payload = [...$values, 'completed_at' => now()];

                if ($row === null) {
                    DailyGuestExperimentStat::query()->create($payload);
                    $written++;

                    continue;
                }

                $changed = false;

                foreach (array_keys($values) as $column) {
                    if ($column === 'stat_date' || $column === 'experiment' || $column === 'variant') {
                        continue;
                    }

                    $next = max((int) $row->{$column}, (int) $values[$column]);

                    if ($next > (int) $row->{$column}) {
                        $row->{$column} = $next;
                        $changed = true;
                    }
                }

                if ($changed) {
                    $row->completed_at = now();
                    $row->save();
                    $written++;
                }
            }
        });

        return $written;
    }

    private function guestExperimentCumulativeKey(string $experiment, string $variant, string $sketch): string
    {
        return sprintf('guest-exp-hll-cumulative:%s:%s:%s', $experiment, $variant, $sketch);
    }

    private function backfillGuestExperimentReturnRate(CarbonImmutable $date, string $experiment): void
    {
        $previous = $date->subDay();
        $experimentService = app(GuestPlayExperiment::class);

        foreach ([GuestPlayExperiment::CONTROL, GuestPlayExperiment::SOFT, GuestPlayExperiment::HARD] as $variant) {
            $previousKey = $experimentService->sketchKey($previous, $variant, GuestPlayExperiment::SKETCH_BUCKETED);
            $currentKey = $experimentService->sketchKey($date, $variant, GuestPlayExperiment::SKETCH_BUCKETED);
            $previousCount = (int) Redis::pfCount($previousKey);

            if ($previousCount === 0) {
                continue;
            }

            $currentCount = (int) Redis::pfCount($currentKey);
            $union = max(0, (int) Redis::command('pfcount', [[$previousKey, $currentKey]]));
            $returned = max(0, $previousCount + $currentCount - $union);

            DailyGuestExperimentStat::query()
                ->where('stat_date', $previous)
                ->where('experiment', $experiment)
                ->where('variant', $variant)
                ->update(['returned_next_day' => $returned]);
        }
    }

    private function flushGameStats(CarbonImmutable $date): int
    {
        $hashKey = $this->gameHashKey($date);
        $fields = $this->readHashAll($hashKey);

        if ($fields === []) {
            return 0;
        }

        // The site-wide sketch is written by every recorded event, but its play count is
        // written only by the page-view counter. Without this the day's visitor union
        // would never be folded while that counter is disabled.
        $fields += [$this->siteVisitorField() => '0'];

        // Every sketch is read in one round trip before the transaction opens: a PFCOUNT
        // per field inside it would hold the ContentSet row locks for the length of a
        // network call each.
        $visitorKeys = [];

        foreach (array_keys($fields) as $field) {
            $visitorKeys[$field] = $this->gameVisitorKey($date, (string) $field);
        }

        $visitors = $this->uniqueVisitorCounts($visitorKeys);
        $processed = 0;

        foreach (array_chunk($fields, self::FOLD_BATCH_SIZE, preserve_keys: true) as $batch) {
            $processed += DB::transaction(function () use ($batch, $visitors, $date): int {
                $folded = 0;

                $liveContentSetIds = $this->existingIds('content_sets', array_map(
                    fn (string $field): int => (int) (explode('|', $field, 4)[3] ?? 0),
                    array_map('strval', array_keys($batch)),
                ));

                foreach ($batch as $field => $rawCount) {
                    $count = max(0, (int) $rawCount);
                    $uniqueVisitors = (int) ($visitors[$field] ?? 0);

                    if ($count === 0 && $uniqueVisitors === 0) {
                        continue;
                    }

                    [$context, $gameKey, $subjectKey, $contentSetId] = array_pad(explode('|', (string) $field, 4), 4, '');

                    $contentSetId = isset($liveContentSetIds[(int) $contentSetId]) ? (int) $contentSetId : 0;
                    $subjectKey = $this->normalizeSubjectKey($subjectKey);

                    // The four columns of the identity unique key, and stat_date bound as a
                    // Carbon: the date cast stores 'Y-m-d H:i:s', so a bare 'Y-m-d' matches
                    // nothing on a text-affinity column and the re-flush inserts a duplicate.
                    $row = DailyGameStat::query()
                        ->where('game_context', $context)
                        ->where('game_key', $gameKey)
                        ->where('subject_key', $subjectKey)
                        ->where('stat_date', $date)
                        ->lockForUpdate()
                        ->first();

                    $existingCount = $row === null ? 0 : (int) $row->plays_count;
                    $existingVisitors = $row === null ? 0 : (int) $row->unique_visitors;
                    $delta = max(0, $count - $existingCount);

                    if (! $row) {
                        DailyGameStat::query()->create([
                            'game_context' => $context,
                            'game_key' => $gameKey,
                            'subject_key' => $subjectKey,
                            'content_set_id' => $contentSetId > 0 ? $contentSetId : null,
                            'stat_date' => $date,
                            'plays_count' => $count,
                            'unique_visitors' => $uniqueVisitors,
                        ]);
                    } elseif ($count > $existingCount || $uniqueVisitors > $existingVisitors) {
                        // Both counters carry the same max() semantics as the play total:
                        // a sketch only grows through the day, so a later flush must never
                        // lower a figure an earlier one already wrote.
                        $row->forceFill([
                            'content_set_id' => $contentSetId > 0 ? $contentSetId : $row->content_set_id,
                            'plays_count' => max($existingCount, $count),
                            'unique_visitors' => max($existingVisitors, $uniqueVisitors),
                        ])->save();
                    }

                    if ($delta > 0 && $context === self::CONTEXT_CONTENT_SET && $contentSetId > 0) {
                        ContentSet::query()->whereKey($contentSetId)->toBase()->increment('plays_count', $delta);
                    }

                    $folded += $delta;
                }

                return $folded;
            }, 3);
        }

        return $processed;
    }

    private function flushCountryStats(CarbonImmutable $date): int
    {
        $fields = $this->readHashAll($this->countryHashKey($date));

        if ($fields === []) {
            return 0;
        }

        $visitorKeys = [];

        foreach (array_keys($fields) as $field) {
            $visitorKeys[$field] = $this->countryVisitorKey($date, (string) $field);
        }

        $visitors = $this->uniqueVisitorCounts($visitorKeys);
        $processed = 0;

        foreach (array_chunk($fields, self::FOLD_BATCH_SIZE, preserve_keys: true) as $batch) {
            $processed += DB::transaction(function () use ($batch, $visitors, $date): int {
                $folded = 0;

                foreach ($batch as $field => $rawCount) {
                    $count = max(0, (int) $rawCount);

                    if ($count === 0) {
                        continue;
                    }

                    [$context, $gameKey, $countryCode] = array_pad(explode('|', (string) $field, 3), 3, '');
                    $context = trim($context);
                    $gameKey = trim($gameKey);

                    if ($context === '' || $gameKey === '') {
                        continue;
                    }

                    $countryCode = $this->normalizeCountryCode($countryCode);
                    $uniqueVisitors = (int) ($visitors[$field] ?? 0);

                    $row = DailyGameCountryStat::query()
                        ->where('stat_date', $date)
                        ->where('game_context', $context)
                        ->where('game_key', $gameKey)
                        ->where('country_code', $countryCode)
                        ->lockForUpdate()
                        ->first();

                    $existingCount = $row === null ? 0 : (int) $row->plays_count;
                    $existingVisitors = $row === null ? 0 : (int) $row->unique_visitors;
                    $delta = max(0, $count - $existingCount);

                    if (! $row) {
                        DailyGameCountryStat::query()->create([
                            'stat_date' => $date,
                            'game_context' => $context,
                            'game_key' => $gameKey,
                            'country_code' => $countryCode,
                            'plays_count' => $count,
                            'unique_visitors' => $uniqueVisitors,
                        ]);
                    } elseif ($count > $existingCount || $uniqueVisitors > $existingVisitors) {
                        $row->forceFill([
                            'plays_count' => max($existingCount, $count),
                            'unique_visitors' => max($existingVisitors, $uniqueVisitors),
                        ])->save();
                    }

                    $folded += $delta;
                }

                return $folded;
            }, 3);
        }

        return $processed;
    }

    private function flushUserActivities(CarbonImmutable $date): int
    {
        $hashKey = $this->activityHashKey($date);
        $fields = $this->readHashOrFail($hashKey);

        if ($fields === []) {
            return 0;
        }

        $processed = 0;

        foreach (array_chunk($fields, self::FOLD_BATCH_SIZE, preserve_keys: true) as $batch) {
            $processed += DB::transaction(function () use ($batch, $date): int {
                $folded = 0;

                $liveUserIds = $this->existingIds('users', array_map(
                    fn (string $field): int => (int) (explode('|', $field, 4)[1] ?? 0),
                    array_map('strval', array_keys($batch)),
                ));

                foreach ($batch as $field => $rawCount) {
                    $count = max(0, (int) $rawCount);

                    if ($count === 0) {
                        continue;
                    }

                    [$actorKey, $userId, $eventKey, $contextKey] = array_pad(explode('|', (string) $field, 4), 4, '');
                    $userId = isset($liveUserIds[(int) $userId]) ? (int) $userId : 0;
                    $contextKey = $this->normalizeSubjectKey($contextKey);

                    $row = DailyUserActivityStat::query()
                        ->where('stat_date', $date)
                        ->where('actor_key', $actorKey)
                        ->where('event_key', $eventKey)
                        ->where('context_key', $contextKey)
                        ->lockForUpdate()
                        ->first();

                    $existingCount = (int) ($row?->total_count ?? 0);
                    $delta = max(0, $count - $existingCount);

                    if (! $row) {
                        DailyUserActivityStat::query()->create([
                            'stat_date' => $date,
                            'actor_key' => $actorKey,
                            'user_id' => $userId > 0 ? $userId : null,
                            'event_key' => $eventKey,
                            'context_key' => $contextKey,
                            'total_count' => $count,
                        ]);
                    } elseif ($count > $existingCount) {
                        $row->forceFill([
                            'user_id' => $userId > 0 ? $userId : $row->user_id,
                            'total_count' => $count,
                        ])->save();
                    }

                    $folded += $delta;
                }

                return $folded;
            }, 3);
        }

        return $processed;
    }

    /**
     * Rethrown without the original: a QueryException message carries the user id and country.
     */
    private function flushUserCountries(CarbonImmutable $date): int
    {
        try {
            $written = $this->foldUserCountries($date);
            $this->writeActiveCountryAggregate($date);

            return $written;
        } catch (\Throwable $e) {
            throw new \RuntimeException('analytics.user_countries_step_failed: '.$e::class);
        }
    }

    private function foldUserCountries(CarbonImmutable $date): int
    {
        $counts = $this->parseUserCountryFields($this->readHashOrFail($this->userCountryHashKey($date)));

        if ($counts === []) {
            return 0;
        }

        $written = 0;

        DB::transaction(function () use ($counts, $date, &$written): void {
            $written = 0;
            $eligible = $this->eligibleUserIds(array_keys($counts), lock: true);

            foreach ($counts as $userId => $countries) {
                if (! isset($eligible[$userId])) {
                    continue;
                }

                foreach ($countries as $code => $count) {
                    $row = DailyUserCountryStat::query()
                        ->where('stat_date', $date)
                        ->where('user_id', $userId)
                        ->where('country_code', $code)
                        ->lockForUpdate()
                        ->first();

                    if (! $row) {
                        DailyUserCountryStat::query()->create([
                            'stat_date' => $date,
                            'user_id' => $userId,
                            'country_code' => $code,
                            'events_count' => $count,
                        ]);
                        $written++;
                    } elseif ($count > (int) $row->events_count) {
                        $row->forceFill(['events_count' => $count])->save();
                        $written++;
                    }
                }
            }
        }, 3);

        return $written;
    }

    private function writeActiveCountryAggregate(CarbonImmutable $date): void
    {
        $since = $this->userCountrySince();

        if ($since === null
            || $date->lt($since)
            || $date->lt($this->statsDate()->subDays($this->userCountryRetentionDays()))) {
            return;
        }

        $dateKey = $date->toDateString();
        $countries = $this->persistedUserCountries($date, $date)[$dateKey] ?? [];
        $users = ['' => 0];

        foreach ($this->activeUserIdsByDay([$date])[$dateKey] ?? [] as $userId) {
            $code = self::dominantCountry($countries[$userId] ?? []) ?? '';
            $users[$code] = ($users[$code] ?? 0) + 1;
        }

        $completedAt = now();

        DB::transaction(function () use ($date, $users, $completedAt): void {
            $existing = DailyActiveCountryStat::query()
                ->where('stat_date', $date)
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (DailyActiveCountryStat $row): string => (string) $row->country_code);

            foreach ($existing->keys() as $code) {
                $users[(string) $code] ??= 0;
            }

            foreach ($users as $code => $count) {
                $row = $existing->get((string) $code);

                if ($row === null) {
                    DailyActiveCountryStat::query()->create([
                        'stat_date' => $date,
                        'country_code' => (string) $code,
                        'users_count' => $count,
                        'completed_at' => $completedAt,
                    ]);
                } else {
                    $row->forceFill(['users_count' => $count, 'completed_at' => $completedAt])->save();
                }
            }
        }, 3);
    }

    /**
     * @param  array<int, CarbonInterface>  $days
     * @return array<string, list<int>>
     */
    public function activeUserIdsByDay(array $days): array
    {
        $wanted = [];

        foreach ($days as $day) {
            $start = CarbonImmutable::instance($day)->startOfDay();
            $wanted[$start->toDateString()] = $start;
        }

        if ($wanted === []) {
            return [];
        }

        ksort($wanted);
        $ids = array_fill_keys(array_keys($wanted), []);

        DailyUserActivityStat::query()
            ->toBase()
            ->select(['stat_date', 'user_id'])
            ->whereNotNull('user_id')
            ->whereNotIn('event_key', self::NON_ACTIVITY_EVENTS)
            ->whereBetween('stat_date', [reset($wanted), end($wanted)->endOfDay()])
            ->whereExists(fn ($users) => $users
                ->selectRaw('1')
                ->from('users')
                ->whereColumn('users.id', 'daily_user_activity_stats.user_id')
                ->whereNull('users.self_erased_at'))
            ->distinct()
            ->get()
            ->each(function (object $row) use (&$ids): void {
                $date = CarbonImmutable::parse((string) $row->stat_date)->toDateString();

                if (isset($ids[$date])) {
                    $ids[$date][(int) $row->user_id] = true;
                }
            });

        return array_map(static fn (array $set): array => array_keys($set), $ids);
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, true>
     */
    public function eligibleUserIds(array $ids, bool $lock = false): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id): bool => $id > 0)));
        $eligible = [];

        foreach (array_chunk($ids, 1000) as $chunk) {
            $query = DB::table('users')->whereIn('id', $chunk)->whereNull('self_erased_at');

            if ($lock) {
                $query->sharedLock();
            }

            foreach ($query->pluck('id') as $id) {
                $eligible[(int) $id] = true;
            }
        }

        return $eligible;
    }

    /**
     * @return array<string, array<int, array<string, int>>> date => user id => code => events
     */
    public function persistedUserCountries(CarbonInterface $from, CarbonInterface $through): array
    {
        $rows = [];

        DailyUserCountryStat::query()
            ->toBase()
            ->select(['stat_date', 'user_id', 'country_code', 'events_count'])
            ->whereBetween('stat_date', [
                CarbonImmutable::instance($from)->startOfDay(),
                CarbonImmutable::instance($through)->endOfDay(),
            ])
            ->get()
            ->each(function (object $row) use (&$rows): void {
                $date = CarbonImmutable::parse((string) $row->stat_date)->toDateString();
                $rows[$date][(int) $row->user_id][(string) $row->country_code] = max(0, (int) $row->events_count);
            });

        return $rows;
    }

    /**
     * @return array{available: bool, user_countries: array<int, array<string, int>>}
     */
    public function userCountriesFor(CarbonInterface $date): array
    {
        $unavailable = ['available' => false, 'user_countries' => []];

        try {
            $values = Redis::hGetAll($this->userCountryHashKey($date));
        } catch (\Throwable $e) {
            report($e);

            return $unavailable;
        }

        if (! is_array($values)) {
            report(new \RuntimeException('Analytics user-country read returned an unexpected Redis reply.'));

            return $unavailable;
        }

        return ['available' => true, 'user_countries' => $this->parseUserCountryFields($values)];
    }

    public function userCountrySince(): ?CarbonImmutable
    {
        $first = DailyUserCountryStat::query()->min('stat_date');

        return $first === null ? null : CarbonImmutable::parse((string) $first)->startOfDay()->addDay();
    }

    public function userCountryRetentionDays(): int
    {
        return max(
            self::USER_COUNTRY_RETENTION_DAYS,
            (int) config('edugames.analytics.user_country_retention_days', self::USER_COUNTRY_RETENTION_DAYS),
        );
    }

    /**
     * @param  array<string, int>  $countries
     */
    public static function dominantCountry(array $countries): ?string
    {
        $best = null;
        $bestEvents = 0;

        foreach ($countries as $code => $events) {
            $code = (string) $code;
            $events = (int) $events;

            if ($code === '' || $events < 1) {
                continue;
            }

            if ($best === null || $events > $bestEvents || ($events === $bestEvents && strcmp($code, $best) < 0)) {
                $best = $code;
                $bestEvents = $events;
            }
        }

        return $best;
    }

    public function forgetUserCountries(int $userId): void
    {
        if ($userId < 1) {
            return;
        }

        $prefix = $userId.'|';
        $today = $this->statsDate();

        for ($offset = 0; $offset <= 8; $offset++) {
            $key = $this->userCountryHashKey($today->subDays($offset));
            $fields = Redis::hKeys($key);
            $mine = array_values(array_filter(
                is_array($fields) ? array_map('strval', $fields) : [],
                fn (string $field): bool => str_starts_with($field, $prefix),
            ));

            if ($mine !== []) {
                Redis::hDel($key, ...$mine);
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<int, array<string, int>>
     */
    private function parseUserCountryFields(array $values): array
    {
        $counts = [];

        foreach ($values as $field => $raw) {
            [$userId, $code] = array_pad(explode('|', (string) $field, 2), 2, '');
            $userId = (int) $userId;
            $code = $this->normalizeCountryCode($code);
            $count = max(0, (int) $raw);

            if ($userId < 1 || $code === '' || $count === 0) {
                continue;
            }

            $counts[$userId][$code] = $count;
        }

        return $counts;
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, true>
     */
    private function existingIds(string $table, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $existing = [];

        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::table($table)->whereIn('id', $chunk)->sharedLock()->pluck('id') as $id) {
                $existing[(int) $id] = true;
            }
        }

        return $existing;
    }

    /**
     * One round trip per unflushed day instead of one HGET per subject.
     *
     * @param  array<array-key, string>  $fields  keyed by the caller's own subject key
     * @return array<array-key, int>
     */
    private function readPendingFields(array $fields): array
    {
        if ($fields === []) {
            return [];
        }

        $counts = array_fill_keys(array_keys($fields), 0);

        foreach ($this->pendingDates() as $date) {
            try {
                $values = Redis::hMget($this->gameHashKey($date), array_values($fields));
            } catch (\Throwable) {
                return array_fill_keys(array_keys($fields), 0);
            }

            $index = 0;

            foreach (array_keys($fields) as $key) {
                $counts[$key] += max(0, (int) ($values[$index] ?? 0));
                $index++;
            }
        }

        return $counts;
    }

    /**
     * Today's hash, plus yesterday's while it is still unflushed.
     *
     * The flush runs at 00:10 for the previous day, so between midnight and that run —
     * and all day whenever it failed — yesterday's plays exist only in Redis and a
     * today-only pending read reports them as zero. Once the day is folded the persisted
     * row carries it, so the hash must drop out or the same plays are counted twice.
     *
     * @return array<int, CarbonImmutable>
     */
    private function pendingDates(): array
    {
        $today = $this->statsDate();
        $yesterday = $today->subDay();

        return $this->isFlushed($yesterday) ? [$today] : [$today, $yesterday];
    }

    private function isFlushed(CarbonImmutable $date): bool
    {
        try {
            return (bool) Cache::remember(
                $this->flushedCacheKey($date),
                60,
                fn (): bool => DailyGameStat::query()
                    ->whereBetween('stat_date', [$date, $date->endOfDay()])
                    ->exists(),
            );
        } catch (\Throwable) {
            // Unknown reads as flushed: understating a public counter by one day is
            // recoverable, double counting every play of that day is not.
            return true;
        }
    }

    private function forgetFlushedFlag(CarbonImmutable $date): void
    {
        try {
            Cache::forget($this->flushedCacheKey($date));

            // The public counters cache the persisted/pending split for minutes. Once a
            // day is folded neither half of that cached pair carries it any more, so the
            // namespace has to move with the fold or the counter dips for the window.
            Cache::add(self::FOLD_VERSION_CACHE_KEY, 0);
            Cache::increment(self::FOLD_VERSION_CACHE_KEY);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function flushedCacheKey(CarbonInterface $date): string
    {
        return 'analytics:flushed:'.$date->format('Ymd');
    }

    /**
     * Namespace generation for readers that cache a persisted/pending split of their
     * own. It moves on every fold, so a cached pair from before the fold is never read
     * again; an unreadable counter only costs the reader its existing TTL.
     */
    public function foldVersion(): int
    {
        try {
            return max(0, (int) Cache::get(self::FOLD_VERSION_CACHE_KEY, 0));
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * The lease must outlast a whole fold, not its first statement: the default is sized
     * for a day of rows plus the per-row lockForUpdate, not for the happy path.
     */
    private function flushLockSeconds(): int
    {
        return max(120, (int) config('games.stats.lock_seconds', 120));
    }

    /**
     * Plays, the per-country plays, and the three visitor sketches in one round trip.
     *
     * A visitor with no identity is counted as a play and left out of every sketch:
     * folding anonymous events into one shared member would report a single visitor
     * for the whole day, which reads as real data rather than as missing data.
     */
    private function incrementGameCounters(
        CarbonImmutable $date,
        string $field,
        string $context,
        string $gameKey,
        int $count,
    ): bool {
        $ttlSeconds = $this->redisTtlSeconds();
        $gameHashKey = $this->gameHashKey($date);
        $countryHashKey = $this->countryHashKey($date);
        // The context is part of the country identity too: without it the site-wide
        // page_view row would share a key with the play rows of a game of that name.
        $countryField = implode('|', [$context, $gameKey, $this->visitorCountry()]);
        $visitor = $this->visitorKey();

        $sketchKeys = $visitor === null ? [] : array_values(array_unique([
            $this->gameVisitorKey($date, $field),
            $this->gameVisitorKey($date, $this->siteVisitorField()),
            $this->countryVisitorKey($date, $countryField),
        ]));

        $replies = $this->pipeline(function ($pipe) use (
            $gameHashKey,
            $countryHashKey,
            $field,
            $countryField,
            $count,
            $ttlSeconds,
            $sketchKeys,
            $visitor,
        ): void {
            $pipe->hIncrBy($gameHashKey, $field, $count);
            $pipe->expire($gameHashKey, $ttlSeconds);
            $pipe->hIncrBy($countryHashKey, $countryField, $count);
            $pipe->expire($countryHashKey, $ttlSeconds);

            foreach ($sketchKeys as $sketchKey) {
                $pipe->pfAdd($sketchKey, [$visitor]);
                $pipe->expire($sketchKey, $ttlSeconds);
            }
        });

        return is_array($replies) && ! in_array(false, $replies, true);
    }

    /**
     * The signed-in account, else the durable free-game binding this browser already
     * carries. A browser with neither has no identity here: none is minted, because a
     * per-request identity would count one visitor per request.
     */
    private function visitorKey(): ?string
    {
        $userId = (int) (Auth::id() ?: 0);

        if ($userId > 0) {
            return 'u:'.$userId;
        }

        $request = $this->currentRequest();
        $hash = GuestBinding::existingHash(
            $request !== null && $request->hasSession() ? $request->session() : null,
        );

        return $hash === null ? null : 'g:'.$hash;
    }

    /**
     * Two-letter ISO code, or '' when the address resolves to nothing. An unresolved
     * address never borrows the platform's own country: that would report the whole
     * unresolved tail as Uzbek traffic.
     */
    private function visitorCountry(): string
    {
        return $this->countries->forRequest($this->currentRequest());
    }

    private function currentRequest(): ?Request
    {
        return app()->bound('request') ? request() : null;
    }

    /**
     * @param  array<array-key, string>  $keys  keyed by the caller's own field
     * @return array<array-key, int>
     */
    private function uniqueVisitorCounts(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $values = $this->pipeline(function ($pipe) use ($keys): void {
            foreach ($keys as $key) {
                $pipe->pfCount($key);
            }
        });

        if (! is_array($values)) {
            // An unreadable sketch is no visitors, never the play count.
            return array_fill_keys(array_keys($keys), 0);
        }

        $counts = [];
        $index = 0;

        foreach (array_keys($keys) as $field) {
            $counts[$field] = max(0, (int) ($values[$index] ?? 0));
            $index++;
        }

        return $counts;
    }

    private function incrementActivity(CarbonImmutable $date, string $field, ?string $countryField, int $count): void
    {
        $activityKey = $this->activityHashKey($date);
        $countryKey = $this->userCountryHashKey($date);
        $ttlSeconds = $this->redisTtlSeconds();

        $this->pipeline(function ($pipe) use ($activityKey, $countryKey, $field, $countryField, $count, $ttlSeconds): void {
            $pipe->hIncrBy($activityKey, $field, $count);
            $pipe->expire($activityKey, $ttlSeconds);

            if ($countryField !== null) {
                $pipe->hIncrBy($countryKey, $countryField, $count);
                $pipe->expire($countryKey, $ttlSeconds);
            }
        });
    }

    /**
     * Analytics never fails a request: an unreachable Redis costs the counter, not the
     * page. The single pipeline call site keeps that guarantee in one place.
     */
    private function pipeline(\Closure $commands, bool $report = true): mixed
    {
        try {
            return Redis::pipeline($commands);
        } catch (\Throwable $e) {
            if ($report) {
                report($e);
            }

            return null;
        }
    }

    /**
     * @return array<string, string>
     */
    private function readHashAll(string $hashKey): array
    {
        try {
            $values = Redis::hGetAll($hashKey);

            return is_array($values) ? $values : [];
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * @return array<string, string>
     */
    private function readHashOrFail(string $hashKey): array
    {
        $values = Redis::hGetAll($hashKey);

        if (! is_array($values)) {
            throw new \RuntimeException('analytics.hash_read_failed');
        }

        return $values;
    }

    /**
     * @param  list<CarbonImmutable>  $days
     * @return array{counts:array<string,int>,unknown:int,total:int,unavailable_days:int}
     */
    public function countryPlays(array $days): array
    {
        $result = ['counts' => [], 'unknown' => 0, 'total' => 0, 'unavailable_days' => 0];

        if ($days === []) {
            return $result;
        }

        $fields = [];

        DailyGameCountryStat::query()
            ->toBase()
            ->where('game_context', '<>', self::CONTEXT_PAGE)
            ->whereBetween('stat_date', [min($days), max($days)->endOfDay()])
            ->get(['stat_date', 'game_context', 'game_key', 'country_code', 'plays_count'])
            ->each(function (object $row) use (&$fields): void {
                $date = CarbonImmutable::parse((string) $row->stat_date)->toDateString();
                $field = implode('|', [(string) $row->game_context, (string) $row->game_key, $this->normalizeCountryCode((string) $row->country_code)]);
                $fields[$date][$field] = max($fields[$date][$field] ?? 0, (int) $row->plays_count);
            });

        $hashes = $this->pipeline(function ($pipe) use ($days): void {
            foreach ($days as $day) {
                $pipe->hgetall($this->countryHashKey($day));
            }
        });

        foreach ($days as $index => $day) {
            $date = $day->toDateString();
            $live = is_array($hashes) && is_array($hashes[$index] ?? null) ? $hashes[$index] : null;

            if ($live === null) {
                if (! isset($fields[$date])) {
                    $result['unavailable_days']++;
                }

                continue;
            }

            foreach ($live as $field => $count) {
                [$context, $gameKey, $countryCode] = array_pad(explode('|', (string) $field, 3), 3, '');
                $context = trim($context);

                if ($context === '' || $context === self::CONTEXT_PAGE) {
                    continue;
                }

                $key = implode('|', [$context, trim($gameKey), $this->normalizeCountryCode($countryCode)]);
                $fields[$date][$key] = max($fields[$date][$key] ?? 0, (int) $count);
            }
        }

        foreach ($fields as $byField) {
            foreach ($byField as $field => $count) {
                $code = (string) (explode('|', (string) $field)[2] ?? '');
                $result['total'] += $count;

                if ($code === '') {
                    $result['unknown'] += $count;
                } else {
                    $result['counts'][$code] = ($result['counts'][$code] ?? 0) + $count;
                }
            }
        }

        return $result;
    }

    /**
     * Plays and page views of each day on its own, per country, combining the persisted rows
     * with the day's live hash by max per context|game|country — never a sum, because the hash
     * holds that day's running total. A day with neither source answers `null`, so a day that
     * cannot be read is not reported as a day without plays.
     *
     * @param  list<CarbonImmutable>  $days
     * @return array<string, array<string, array{plays:int,page_views:int}>|null>
     */
    public function countryPlaysByDay(array $days): array
    {
        if ($days === []) {
            return [];
        }

        // Before the first per-country row there was nothing to count, so those days are unknown
        // rather than days without plays (`2026-11-01-code-review-02.md` CR-02). An empty hash is
        // not evidence: a missing Redis key answers `[]` exactly as a quiet day does.
        $since = $this->countryPlaysSince();
        $fields = [];

        DailyGameCountryStat::query()
            ->toBase()
            ->whereBetween('stat_date', [min($days), max($days)->endOfDay()])
            ->get(['stat_date', 'game_context', 'game_key', 'country_code', 'plays_count'])
            ->each(function (object $row) use (&$fields): void {
                $date = CarbonImmutable::parse((string) $row->stat_date)->toDateString();
                $field = implode('|', [(string) $row->game_context, (string) $row->game_key, $this->normalizeCountryCode((string) $row->country_code)]);
                $fields[$date][$field] = max($fields[$date][$field] ?? 0, (int) $row->plays_count);
            });

        $hashes = $this->pipeline(function ($pipe) use ($days): void {
            foreach ($days as $day) {
                $pipe->hgetall($this->countryHashKey($day));
            }
        });

        $byDay = [];

        foreach ($days as $index => $day) {
            $date = $day->toDateString();
            $live = is_array($hashes) && is_array($hashes[$index] ?? null) ? $hashes[$index] : null;

            if (($live === null && ! isset($fields[$date]))
                || ($since === null || $day->lt($since))) {
                $byDay[$date] = null;

                continue;
            }

            foreach ($live ?? [] as $field => $count) {
                [$context, $gameKey, $countryCode] = array_pad(explode('|', (string) $field, 3), 3, '');
                $context = trim($context);

                if ($context === '') {
                    continue;
                }

                $key = implode('|', [$context, trim($gameKey), $this->normalizeCountryCode($countryCode)]);
                $fields[$date][$key] = max($fields[$date][$key] ?? 0, (int) $count);
            }

            $counts = [];

            foreach ($fields[$date] ?? [] as $field => $count) {
                [$context, , $code] = array_pad(explode('|', (string) $field, 3), 3, '');
                $counts[$code] ??= ['plays' => 0, 'page_views' => 0];
                $counts[$code][$context === self::CONTEXT_PAGE ? 'page_views' : 'plays'] += (int) $count;
            }

            $byDay[$date] = $counts;
        }

        return $byDay;
    }

    /**
     * The first day the per-country play rows cover. `null` while the table is empty.
     */
    public function countryPlaysSince(): ?CarbonImmutable
    {
        $first = DailyGameCountryStat::query()
            ->where('game_context', '<>', self::CONTEXT_PAGE)
            ->min('stat_date');

        return $first === null ? null : CarbonImmutable::parse((string) $first)->startOfDay();
    }

    /**
     * Distinct active guests of each day per country. A guest seen in two countries counts in
     * each, as the country card already reports, so these do not add up to the day's total.
     *
     * @param  list<CarbonImmutable>  $days
     * @return array<string, array<string, int>|null>
     */
    public function activeGuestCountsByDay(array $days): array
    {
        if ($days === []) {
            return [];
        }

        $states = $this->guestDayStates($days);
        $persisted = [];

        DailyActiveGuestCountryStat::query()
            ->toBase()
            ->whereBetween('stat_date', [min($days), max($days)->endOfDay()])
            ->get(['stat_date', 'country_code', 'guests_count'])
            ->each(function (object $row) use (&$persisted, $states): void {
                $date = CarbonImmutable::parse((string) $row->stat_date)->toDateString();

                if (isset($states['completed'][$date])) {
                    $persisted[$date][$this->normalizeCountryCode((string) $row->country_code)] = max(0, (int) $row->guests_count);
                }
            });

        $live = [];

        if ($states['live'] !== []) {
            $sets = $this->pipeline(function ($pipe) use ($states): void {
                foreach ($states['live'] as $day) {
                    $pipe->smembers($this->guestCountriesKey($day));
                }
            });

            $wanted = [];
            $readable = [];

            foreach ($states['live'] as $index => $day) {
                if (! is_array($sets) || ! is_array($sets[$index] ?? null)) {
                    // The day's country set could not be read, so it stays unknown rather than
                    // reading as a day without guests (CR-03).
                    continue;
                }

                $readable[] = $day;

                foreach ($sets[$index] as $code) {
                    $wanted[] = [$day, $this->normalizeCountryCode((string) $code)];
                }
            }

            foreach ($readable as $day) {
                $live[$day->toDateString()] = [];
            }

            if ($wanted !== []) {
                $replies = $this->pipeline(function ($pipe) use ($wanted): void {
                    foreach ($wanted as [$day, $code]) {
                        $pipe->pfcount($this->guestCountryKey($day, $code));
                    }
                });

                if (! is_array($replies)) {
                    // The counts themselves could not be read: every day whose set was read is
                    // put back to unknown rather than reported as empty.
                    foreach ($readable as $day) {
                        unset($live[$day->toDateString()]);
                    }
                } else {
                    foreach ($wanted as $index => [$day, $code]) {
                        if (! is_numeric($replies[$index] ?? null)) {
                            // One unreadable count makes the day unknown: a country silently left
                            // at zero reads as a country without guests.
                            unset($live[$day->toDateString()]);

                            continue;
                        }

                        if (array_key_exists($day->toDateString(), $live)) {
                            $live[$day->toDateString()][$code] = max(0, (int) $replies[$index]);
                        }
                    }
                }
            }
        }

        $counts = [];

        foreach ($days as $day) {
            $date = $day->toDateString();

            if (! isset($live[$date]) && ! isset($persisted[$date])) {
                $counts[$date] = isset($states['completed'][$date]) ? [] : null;

                continue;
            }

            $merged = $persisted[$date] ?? [];

            foreach ($live[$date] ?? [] as $code => $value) {
                $merged[$code] = max($merged[$code] ?? 0, $value);
            }

            $counts[$date] = $merged;
        }

        return $counts;
    }

    public function guestCaptureEnabled(): bool
    {
        return (bool) config('edugames.analytics.visitor_cookie_enabled', false);
    }

    public function guestCaptureDate(): ?CarbonImmutable
    {
        try {
            $value = Redis::get(self::GUEST_SINCE_KEY);
        } catch (\Throwable) {
            $value = null;
        }

        $dates = [];

        if (is_string($value) && preg_match('/^\d{8}$/', $value) === 1) {
            $dates[] = CarbonImmutable::createFromFormat('Ymd', $value, (string) config('app.timezone'))->startOfDay();
        }

        $first = DailyActiveGuestTotal::query()->where('guests_count', '>', 0)->min('stat_date');

        if ($first !== null) {
            $dates[] = CarbonImmutable::parse((string) $first)->startOfDay();
        }

        return $dates === [] ? null : min($dates);
    }

    public function guestCountrySince(): ?CarbonImmutable
    {
        return $this->guestCaptureDate()?->addDay();
    }

    /**
     * @param  list<CarbonImmutable>  $days
     * @return array{live:list<CarbonImmutable>,persisted:list<CarbonImmutable>,unavailable:list<CarbonImmutable>,completed:array<string,CarbonImmutable>}
     */
    public function guestDayStates(array $days): array
    {
        $states = ['live' => [], 'persisted' => [], 'unavailable' => [], 'completed' => []];

        if ($days === []) {
            return $states;
        }

        $dates = array_map(fn (CarbonImmutable $day): string => $day->toDateString(), $days);

        DailyActiveGuestTotal::query()
            ->toBase()
            ->whereNotNull('completed_at')
            ->whereBetween('stat_date', [min($days), max($days)->endOfDay()])
            ->get(['stat_date', 'completed_at'])
            ->each(function (object $row) use (&$states): void {
                $date = CarbonImmutable::parse((string) $row->stat_date);
                $completedAt = CarbonImmutable::parse((string) $row->completed_at);

                if ($completedAt->gt($date->endOfDay())) {
                    $states['completed'][$date->toDateString()] = $completedAt;
                }
            });

        $replies = $this->pipeline(function ($pipe) use ($days): void {
            foreach ($days as $day) {
                $pipe->exists($this->guestAllKey($day));
            }
        });

        foreach ($days as $index => $day) {
            if (is_array($replies) && (int) ($replies[$index] ?? 0) > 0) {
                $states['live'][] = $day;
            } elseif (isset($states['completed'][$dates[$index]])) {
                $states['persisted'][] = $day;
            } else {
                $states['unavailable'][] = $day;
            }
        }

        return $states;
    }

    /**
     * @param  list<CarbonImmutable>  $days
     * @return array{counts:array<string,int>,total:int}
     */
    public function liveGuestCounts(array $days): array
    {
        if ($days === []) {
            return ['counts' => [], 'total' => 0];
        }

        $sets = $this->pipeline(function ($pipe) use ($days): void {
            foreach ($days as $day) {
                $pipe->smembers($this->guestCountriesKey($day));
            }
        });

        if (! is_array($sets)) {
            throw new \RuntimeException('analytics.guest_counts_unreadable');
        }

        $codes = [];

        foreach ($sets as $members) {
            foreach (is_array($members) ? $members : [] as $code) {
                $codes[$this->normalizeCountryCode((string) $code)] = true;
            }
        }

        $codes = array_map('strval', array_keys($codes));
        sort($codes);

        $replies = $this->pipeline(function ($pipe) use ($days, $codes): void {
            foreach ($codes as $code) {
                $pipe->pfcount($this->guestCountryKeys($days, $code));
            }

            $pipe->pfcount(array_map(fn (CarbonImmutable $day): string => $this->guestAllKey($day), $days));
        });

        if (! is_array($replies) || count($replies) !== count($codes) + 1) {
            throw new \RuntimeException('analytics.guest_counts_unreadable');
        }

        $counts = [];

        foreach ($codes as $index => $code) {
            $counts[$code] = max(0, (int) $replies[$index]);
        }

        return ['counts' => $counts, 'total' => max(0, (int) $replies[count($codes)])];
    }

    /**
     * @param  list<CarbonImmutable>  $days
     * @param  list<string>  $codes
     */
    public function liveGuestUnion(array $days, array $codes): int
    {
        if ($days === [] || $codes === []) {
            return 0;
        }

        $keys = [];

        foreach ($codes as $code) {
            array_push($keys, ...$this->guestCountryKeys($days, $code));
        }

        return max(0, (int) Redis::pfcount($keys));
    }

    /**
     * The distinct active guests of each day on its own, never a union across days: the daily
     * traffic table reads one day per row. A day answers `null` when neither a complete row nor
     * a live sketch can answer it, so a missing day is never read as a day without guests.
     *
     * @param  list<CarbonImmutable>  $days
     * @return array<string, int|null>
     */
    public function activeGuestTotalsByDay(array $days): array
    {
        if ($days === []) {
            return [];
        }

        $states = $this->guestDayStates($days);
        $persisted = [];

        DailyActiveGuestTotal::query()
            ->toBase()
            ->whereBetween('stat_date', [min($days), max($days)->endOfDay()])
            ->get(['stat_date', 'guests_count'])
            ->each(function (object $row) use (&$persisted, $states): void {
                $date = CarbonImmutable::parse((string) $row->stat_date)->toDateString();

                if (isset($states['completed'][$date])) {
                    $persisted[$date] = max(0, (int) $row->guests_count);
                }
            });

        $live = [];

        if ($states['live'] !== []) {
            $replies = $this->pipeline(function ($pipe) use ($states): void {
                foreach ($states['live'] as $day) {
                    $pipe->pfcount($this->guestAllKey($day));
                }
            });

            foreach ($states['live'] as $index => $day) {
                if (is_array($replies) && is_numeric($replies[$index] ?? null)) {
                    $live[$day->toDateString()] = max(0, (int) $replies[$index]);
                }
            }
        }

        $totals = [];

        foreach ($days as $day) {
            $date = $day->toDateString();
            $known = array_values(array_filter(
                [$live[$date] ?? null, $persisted[$date] ?? null],
                static fn (?int $value): bool => $value !== null,
            ));

            $totals[$date] = $known === [] ? null : max($known);
        }

        return $totals;
    }

    /**
     * @return array{counts:array<string,int>,total:int}
     */
    public function persistedGuestCounts(CarbonImmutable $day): array
    {
        $counts = DailyActiveGuestCountryStat::query()
            ->toBase()
            ->whereBetween('stat_date', [$day, $day->endOfDay()])
            ->pluck('guests_count', 'country_code')
            ->mapWithKeys(fn ($count, $code): array => [(string) $code => (int) $count])
            ->all();
        $total = (int) DailyActiveGuestTotal::query()
            ->whereBetween('stat_date', [$day, $day->endOfDay()])
            ->value('guests_count');

        return ['counts' => $counts, 'total' => $total];
    }

    private function recordActiveGuest(CarbonImmutable $date, string $context): void
    {
        if (! $this->guestCaptureEnabled()
            || ! in_array($context, self::GUEST_ACTIVITY_CONTEXTS, true)
            || $this->isImpersonating()) {
            return;
        }

        $visitor = $this->visitorKey();

        if (! str_starts_with((string) $visitor, 'g:')) {
            return;
        }

        $request = $this->currentRequest();

        if (RecordVisitorAnalytics::isBotAgent($request?->userAgent()) || $this->exclusions->excludes($request)) {
            return;
        }

        $country = $this->visitorCountry();
        $ttlSeconds = $this->redisTtlSeconds();
        $countryKey = $this->guestCountryKey($date, $country);
        $allKey = $this->guestAllKey($date);
        $setKey = $this->guestCountriesKey($date);

        $replies = $this->pipeline(function ($pipe) use ($countryKey, $allKey, $setKey, $visitor, $country, $ttlSeconds, $date): void {
            $pipe->pfadd($countryKey, [$visitor]);
            $pipe->pfadd($allKey, [$visitor]);
            $pipe->sadd($setKey, $country);
            $pipe->set(self::GUEST_SINCE_KEY, $date->format('Ymd'), ['NX']);
            $pipe->expire($countryKey, $ttlSeconds);
            $pipe->expire($allKey, $ttlSeconds);
            $pipe->expire($setKey, $ttlSeconds);
        }, report: false);

        if ($replies === null && ! $this->guestWriteReported) {
            $this->guestWriteReported = true;
            Log::warning('analytics.guest_write_failed');
        }
    }

    private function flushGuestCountries(CarbonImmutable $date): int
    {
        if (! $this->guestCaptureEnabled()) {
            return 0;
        }

        $captureDate = $this->guestCaptureDate();

        if ($captureDate === null || $date->lt($captureDate)) {
            return 0;
        }

        try {
            if ((int) Redis::exists($this->guestAllKey($date)) === 0
                || (int) Redis::exists($this->guestCountriesKey($date)) === 0) {
                return 0;
            }

            $live = $this->liveGuestCounts([$date]);
        } catch (\Throwable $e) {
            throw new \RuntimeException('analytics.guest_countries_step_failed: '.$e::class);
        }

        $completedAt = now();
        $written = 0;

        DB::transaction(function () use ($date, $live, $completedAt, &$written): void {
            $written = 0;
            $existing = DailyActiveGuestCountryStat::query()
                ->where('stat_date', $date)
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (DailyActiveGuestCountryStat $row): string => (string) $row->country_code);

            foreach ($live['counts'] as $code => $count) {
                $row = $existing->get((string) $code);

                if ($row === null) {
                    DailyActiveGuestCountryStat::query()->create([
                        'stat_date' => $date,
                        'country_code' => (string) $code,
                        'guests_count' => $count,
                    ]);
                    $written++;
                } elseif ($count > (int) $row->guests_count) {
                    $row->forceFill(['guests_count' => $count])->save();
                    $written++;
                }
            }

            $total = DailyActiveGuestTotal::query()->where('stat_date', $date)->lockForUpdate()->first();

            if ($total === null) {
                DailyActiveGuestTotal::query()->create([
                    'stat_date' => $date,
                    'guests_count' => $live['total'],
                    'completed_at' => $completedAt,
                ]);
            } else {
                $total->forceFill([
                    'guests_count' => max((int) $total->guests_count, $live['total']),
                    'completed_at' => $completedAt,
                ])->save();
            }
        }, 3);

        return $written;
    }

    /**
     * @param  list<CarbonImmutable>  $days
     * @return list<string>
     */
    private function guestCountryKeys(array $days, string $code): array
    {
        return array_map(fn (CarbonImmutable $day): string => $this->guestCountryKey($day, $code), $days);
    }

    private function guestCountryKey(CarbonInterface $date, string $code): string
    {
        return sprintf('analytics:daily-active-guests:%s:%s', $date->format('Ymd'), $code);
    }

    private function guestAllKey(CarbonInterface $date): string
    {
        return sprintf('analytics:daily-active-guests:%s:all', $date->format('Ymd'));
    }

    private function guestCountriesKey(CarbonInterface $date): string
    {
        return sprintf('analytics:daily-active-guest-countries:%s', $date->format('Ymd'));
    }

    private function statsDate(): CarbonImmutable
    {
        return now()->toImmutable()->startOfDay();
    }

    private function redisTtlSeconds(): int
    {
        return 60 * 60 * 24 * 8;
    }

    private function gameHashKey(CarbonInterface $date): string
    {
        return sprintf('analytics:daily-game:%s', $date->format('Ymd'));
    }

    private function activityHashKey(CarbonInterface $date): string
    {
        return sprintf('analytics:user-activity:%s', $date->format('Ymd'));
    }

    private function userCountryHashKey(CarbonInterface $date): string
    {
        return sprintf('analytics:user-country:%s', $date->format('Ymd'));
    }

    private function countryHashKey(CarbonInterface $date): string
    {
        return sprintf('analytics:daily-country:%s', $date->format('Ymd'));
    }

    private function gameVisitorKey(CarbonInterface $date, string $field): string
    {
        return sprintf('analytics:daily-visitors:%s:%s', $date->format('Ymd'), $field);
    }

    private function countryVisitorKey(CarbonInterface $date, string $field): string
    {
        return sprintf('analytics:daily-country-visitors:%s:%s', $date->format('Ymd'), $field);
    }

    /**
     * The play-hash field of the site-wide row, so the day's visitor union is stored
     * under the very key the flush folds into that row. One sketch, one writer.
     */
    private function siteVisitorField(): string
    {
        return implode('|', [self::CONTEXT_PAGE, self::GAME_PAGE_VIEW, '', 0]);
    }

    private function flushLockKey(CarbonInterface $date): string
    {
        return sprintf('analytics:flush:%s', $date->format('Ymd'));
    }

    private function normalizeSubjectKey(?string $subjectKey): string
    {
        return trim((string) $subjectKey);
    }

    private function normalizeCountryCode(?string $countryCode): string
    {
        $code = strtoupper(trim((string) $countryCode));

        return preg_match('/^[A-Z]{2}$/', $code) === 1 ? $code : '';
    }
}
