<?php

namespace App\Services\Admin;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\DailyActiveCountryStat;
use App\Models\DailyGameStat;
use App\Models\DailyUserActivityStat;
use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\Subscription;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\UserAttribution;
use App\Models\Withdrawal;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Billing\AdminPaymentAnalyticsService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Services\Games\GameContentService;
use App\Support\DateLocale;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Read-only metric definitions for the admin dashboard.
 *
 * Every public method takes an explicit actor. The Filament resource query
 * builders resolve their actor from the auth guard and fail open when none is
 * present, so this service never relies on them for its visibility boundary.
 */
class AdminDashboardAnalyticsService
{
    /**
     * Bump when a metric definition changes so cached values from the previous
     * definition can never be served.
     */
    public const METRIC_VERSION = 'v10';

    public const CACHE_TTL_SECONDS = 120;

    public const CACHE_STALE_TTL_SECONDS = 600;

    public const LIVE_CACHE_TTL_SECONDS = 60;

    public const PLAN_FREE = FreeSubscriptionService::PLAN_CODE;

    public const PLAN_GIFT = 'gift';

    /**
     * Plan codes rendered as their own segment in the plan breakdown. Any other
     * non-free code falls into the "other" residual and raises a partial-data
     * flag rather than being silently folded into an unrelated segment.
     */
    public const BREAKDOWN_PLAN_CODES = ['free', 'plus', 'premium', 'vip', 'gift'];

    public const FREE_GAME_RANGES = ['daily', 'weekly', 'monthly'];

    public const FREE_GAME_ALL = 'all';

    public const FREE_GAME_TUG_OF_WAR = 'tug_of_war';

    public const FREE_GAME_CHESS = 'chess';

    public const TUG_OF_WAR_CONTEXTS = [
        DailyAnalyticsService::CONTEXT_FREE_GAME,
        DailyAnalyticsService::CONTEXT_DEMO,
        DailyAnalyticsService::CONTEXT_CONTENT_SET,
    ];

    /**
     * Checkout funnel steps, in order. Each step is an event_key written by
     * DailyAnalyticsService::recordUserEvent().
     */
    public const FUNNEL_STEPS = [
        DailyAnalyticsService::EVENT_CHECKOUT_VIEWED,
        DailyAnalyticsService::EVENT_CHECKOUT_START,
        DailyAnalyticsService::EVENT_PAYMENT_SUCCESS,
    ];

    public const FUNNEL_DAYS = 30;

    public const TRAFFIC_DAYS = 14;

    public const TRAFFIC_ALL_COUNTRIES = 'all';

    // On the switch-on day these three lose their comparison and their per-day average; the first
    // two still print a figure, plays per player does not.
    public const TRAFFIC_PARTIAL_METRICS = ['unique_visitors', 'depth', 'page_views'];

    // The subset whose figure covers part of the switch-on day, which is what the row note names.
    public const TRAFFIC_PARTIAL_FIGURE_METRICS = ['unique_visitors', 'page_views'];

    /**
     * Every column of the daily traffic table, in render order.
     */
    public const TRAFFIC_METRICS = [
        'unique_visitors',
        'plays',
        'depth',
        'registrations',
        'unique_logins',
        'page_views',
    ];

    /**
     * The columns whose window total is a real figure. A daily-distinct count does not
     * add up across days — summing fourteen daily unique counts reports far more
     * visitors than were ever there — so those carry the per-day average alone.
     */
    private const TRAFFIC_SUMMABLE_METRICS = ['plays', 'registrations', 'page_views'];

    public const TOP_PAYERS_LIMIT = 10;

    public const COUNTRY_RANGES = ['today', 'yesterday', '7d'];

    public const COUNTRY_TOP = 10;

    public const COUNTRY_AUDIENCES = ['all', 'users', 'guests'];

    /**
     * Registration-country windows are deliberately separate from active-country
     * windows: a registration is a durable account event, not an activity event.
     */
    public const REGISTRATION_COUNTRY_RANGES = ['30d', '90d', 'all'];

    /**
     * `last` is the default because it is the model family Google itself defaults to
     * (support.google.com/analytics/answer/10596866); `first` answers which campaign found
     * the account in the first place. Both are reported from the same row.
     */
    public const ATTRIBUTION_MODELS = ['last', 'first'];

    public const ATTRIBUTION_TOP = 20;

    public function __construct(
        private readonly AdminPaymentAnalyticsService $payments,
        private readonly DailyAnalyticsService $analytics,
    ) {}

    // ---------------------------------------------------------------------
    // Visibility scopes
    // ---------------------------------------------------------------------

    /**
     * The eligible dashboard user population: non-deleted accounts without
     * admin.access. Admin accounts are excluded for every actor because the
     * KPI is defined as "non-admin users", which also satisfies the
     * UserResource staff-visibility boundary for non-superadmins.
     */
    public function userScope(): Builder
    {
        return User::query()->withoutPermission(config('admin.permissions.admin_access'));
    }

    /**
     * Actor-visible payments, mirroring PaymentResource::getEloquentQuery().
     *
     * @return Builder<Payment>
     */
    public function paymentScope(User $actor): Builder
    {
        $query = Payment::query();

        if (! $actor->isSuperAdmin()) {
            // Same result set as PaymentResource::getEloquentQuery()'s
            // whereHas('user', ...): a NULL user_id matches neither, and a
            // soft-deleted payer keeps their financial history visible.
            $query->whereIn(
                'payments.user_id',
                $this->userScope()->withoutGlobalScope(SoftDeletingScope::class)->select('users.id'),
            );
        }

        return $query;
    }

    public function visibilityScope(User $actor): string
    {
        return $actor->isSuperAdmin() ? 'superadmin' : 'staff';
    }

    // ---------------------------------------------------------------------
    // Users and registrations
    // ---------------------------------------------------------------------

    /**
     * @return array{users_total:int,admin_users:int|null}
     */
    public function users(User $actor): array
    {
        return $this->remember($actor, 'users', [], function () use ($actor): array {
            return [
                'users_total' => $this->userScope()->count(),
                'admin_users' => $actor->isSuperAdmin()
                    ? User::query()->permission(config('admin.permissions.admin_access'))->count()
                    : null,
            ];
        });
    }

    /**
     * Overlapping cumulative windows: today is inside this week, which is
     * inside this month. Captions must state that they do not sum. Yesterday is
     * the one closed window here — it never overlaps today.
     *
     * @return array{today:int,yesterday:int,week:int,month:int}
     */
    public function registrations(User $actor): array
    {
        return $this->remember($actor, 'registrations', [], function (): array {
            $now = $this->now();
            $today = $now->startOfDay();

            return [
                'today' => $this->registrationsSince($today),
                'yesterday' => $this->registrationsBetween($today->subDay(), $today),
                'week' => $this->registrationsSince($now->startOfWeek()),
                'month' => $this->registrationsSince($now->startOfMonth()),
            ];
        });
    }

    public function canonicalRegistrationCountryRange(?string $range): string
    {
        $candidate = trim((string) $range);

        return in_array($candidate, self::REGISTRATION_COUNTRY_RANGES, true) ? $candidate : 'all';
    }

    /**
     * Registered non-admin users grouped by the country explicitly stored on
     * their live profile, the same reading of "has a country" that
     * ProfileCountryBackfill writes. This is intentionally not the
     * active-country report: the latter resolves request IP activity, while
     * this report answers where registered users say they are from.
     *
     * @return array{range:string,rows:list<array{code:string,count:int}>,others:int,unknown:int,total:int,countries:int}
     */
    public function registeredUsersByCountry(User $actor, string $range = 'all'): array
    {
        $range = $this->canonicalRegistrationCountryRange($range);

        return $this->remember(
            $actor,
            'registered-users-by-country',
            ['range' => $range],
            function () use ($range): array {
                $base = $this->userScope()->reorder();
                $today = $this->now()->startOfDay();

                if ($range !== 'all') {
                    $days = (int) substr($range, 0, -1);
                    $base->where('users.created_at', '>=', $today->subDays($days - 1));
                }

                $grouped = (clone $base)
                    ->join('profiles', 'profiles.user_id', '=', 'users.id')
                    ->join('countries', 'countries.id', '=', 'profiles.country_id')
                    ->whereNull('profiles.deleted_at')
                    ->selectRaw('countries.code as code, COUNT(users.id) as user_count')
                    ->groupBy('countries.id', 'countries.code')
                    ->orderByDesc('user_count')
                    ->orderBy('countries.code')
                    ->toBase()
                    ->get()
                    ->map(fn ($row): array => [
                        'code' => (string) $row->code,
                        'count' => (int) $row->user_count,
                    ])
                    ->values()
                    ->all();

                $total = (clone $base)->count('users.id');
                $assigned = (int) array_sum(array_column($grouped, 'count'));

                return [
                    'range' => $range,
                    'rows' => array_slice($grouped, 0, self::COUNTRY_TOP),
                    'others' => (int) array_sum(array_column(array_slice($grouped, self::COUNTRY_TOP), 'count')),
                    'unknown' => max(0, $total - $assigned),
                    'total' => $total,
                    'countries' => count($grouped),
                ];
            },
        );
    }

    public function canonicalAttributionModel(?string $model): string
    {
        $candidate = trim((string) $model);

        return in_array($candidate, self::ATTRIBUTION_MODELS, true) ? $candidate : 'last';
    }

    /**
     * Accounts grouped by the campaign they arrived on, with the paid volume their payers
     * produced. Revenue is read through the same scope, currency filter and retained-amount
     * SQL as `sales()`, so this report and the payments widgets cannot quote two different
     * figures for one campaign's money.
     *
     * The denominator is accounts that carry an attribution row: nothing imported and no
     * account created inside the admin panel has one, and the widget says so.
     *
     * @return array{range:string,model:string,currency:string,rows:list<array{source:string,medium:string,campaign:?string,registrations:int,paying:int,revenue_minor:int}>,others:array{registrations:int,paying:int,revenue_minor:int},total:int,groups:int}
     */
    public function attributionBreakdown(User $actor, string $model, string $range, string $currency): array
    {
        $model = $this->canonicalAttributionModel($model);
        $range = $this->canonicalRegistrationCountryRange($range);
        $currency = $this->canonicalCurrency($actor, $currency);

        return $this->remember(
            $actor,
            'attribution-breakdown',
            ['model' => $model, 'range' => $range, 'currency' => $currency],
            function () use ($actor, $model, $range, $currency): array {
                $since = null;

                if ($range !== 'all') {
                    $since = $this->now()->startOfDay()->subDays(max(1, (int) substr($range, 0, -1)) - 1);
                }

                $source = 'user_attributions.'.$model.'_source';
                $medium = 'user_attributions.'.$model.'_medium';
                $campaign = 'user_attributions.'.$model.'_campaign';

                $registrations = $this->userScope()
                    ->reorder()
                    ->join('user_attributions', 'user_attributions.user_id', '=', 'users.id')
                    ->when($since !== null, fn (Builder $query) => $query->where('user_attributions.created_at', '>=', $since))
                    ->selectRaw($source.' as source, '.$medium.' as medium, '.$campaign.' as campaign, COUNT(*) as registrations')
                    ->groupBy($source, $medium, $campaign)
                    ->toBase()
                    ->get();

                $money = $this->paymentScope($actor)
                    ->reorder()
                    ->withdrawalBalanceEligible()
                    ->withSettledRefunds()
                    ->where('payments.status', 'paid')
                    ->where('payments.currency', $currency)
                    ->join('user_attributions', 'user_attributions.user_id', '=', 'payments.user_id')
                    ->when($since !== null, fn (Builder $query) => $query->where('user_attributions.created_at', '>=', $since))
                    ->selectRaw(
                        $source.' as source, '.$medium.' as medium, '.$campaign.' as campaign, '
                        .'COUNT(DISTINCT payments.user_id) as paying, '
                        .'COALESCE(SUM('.Payment::retainedAmountSql().'), 0) as revenue_minor'
                    )
                    ->groupBy($source, $medium, $campaign)
                    ->toBase()
                    ->get()
                    ->keyBy(fn (object $row): string => $this->attributionKey($row));

                $rows = $registrations
                    ->map(function (object $row) use ($money): array {
                        $paid = $money->get($this->attributionKey($row));

                        return [
                            'source' => (string) ($row->source ?? UserAttribution::NOT_SET),
                            'medium' => (string) ($row->medium ?? UserAttribution::NOT_SET),
                            'campaign' => $row->campaign === null ? null : (string) $row->campaign,
                            'registrations' => (int) $row->registrations,
                            'paying' => (int) ($paid->paying ?? 0),
                            'revenue_minor' => (int) ($paid->revenue_minor ?? 0),
                        ];
                    })
                    ->sortByDesc(fn (array $row): array => [$row['registrations'], $row['revenue_minor']])
                    ->values()
                    ->all();

                $kept = array_slice($rows, 0, self::ATTRIBUTION_TOP);
                $rest = array_slice($rows, self::ATTRIBUTION_TOP);

                return [
                    'range' => $range,
                    'model' => $model,
                    'currency' => $currency,
                    'rows' => $kept,
                    'others' => [
                        'registrations' => (int) array_sum(array_column($rest, 'registrations')),
                        'paying' => (int) array_sum(array_column($rest, 'paying')),
                        'revenue_minor' => (int) array_sum(array_column($rest, 'revenue_minor')),
                    ],
                    'total' => (int) array_sum(array_column($rows, 'registrations')),
                    'groups' => count($rows),
                ];
            },
        );
    }

    private function attributionKey(object $row): string
    {
        return implode('|', [(string) ($row->source ?? ''), (string) ($row->medium ?? ''), (string) ($row->campaign ?? '')]);
    }

    /**
     * Registrations per bucket for one rolling period, using the same period
     * allowlist and the same day/month bucketing as the payment trend so the
     * two dashboard cards can never disagree about what "3 months" means.
     *
     * @return array{labels:array<int,string>,counts:array<int,int>,total:int,average:float,peak_count:int,peak_label:string|null,bucket:string,truncated:bool}
     */
    public function registrationDynamics(User $actor, string $period): array
    {
        if (! AdminPaymentAnalyticsService::isPeriod($period)) {
            throw new InvalidArgumentException('Unsupported dashboard registration period.');
        }

        return $this->remember(
            $actor,
            'registration_dynamics',
            ['period' => $period, 'locale' => app()->getLocale()],
            fn (): array => $this->buildRegistrationTimeline($period),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRegistrationTimeline(string $period): array
    {
        [$bucket, $start, $end, $truncated] = $this->registrationTimelineRange($period);
        $driver = DB::connection()->getDriverName();
        $expression = $bucket === 'month'
            ? match ($driver) {
                'sqlite' => "strftime('%Y-%m', users.created_at)",
                'pgsql' => "to_char(date_trunc('month', users.created_at), 'YYYY-MM')",
                default => "DATE_FORMAT(users.created_at, '%Y-%m')",
            }
        : match ($driver) {
            'sqlite' => "strftime('%Y-%m-%d', users.created_at)",
            'pgsql' => "to_char(date_trunc('day', users.created_at), 'YYYY-MM-DD')",
            default => 'DATE(users.created_at)',
        };

        // A month bucket ends on the last day of that month. Closing the window
        // on the first day would drop every registration made since the 1st.
        $rows = $this->userScope()
            ->reorder()
            ->whereBetween('users.created_at', [
                $start->startOfDay(),
                $bucket === 'month' ? $end->endOfMonth() : $end->endOfDay(),
            ])
            ->selectRaw($expression.' as bucket, COUNT(*) as total_count')
            ->groupBy('bucket')
            ->orderBy('bucket')
            ->get()
            ->keyBy('bucket');

        $labels = [];
        $counts = [];
        $peakCount = 0;
        $peakLabel = null;
        $cursor = $bucket === 'month' ? $start->startOfMonth() : $start->startOfDay();
        $limit = $bucket === 'month' ? $end->startOfMonth() : $end->startOfDay();

        while ($cursor->lessThanOrEqualTo($limit)) {
            $key = $cursor->format($bucket === 'month' ? 'Y-m' : 'Y-m-d');
            $label = $cursor->locale(DateLocale::carbon())
                ->translatedFormat($bucket === 'month' ? 'M Y' : 'd M');
            $count = (int) ($rows->get($key)->total_count ?? 0);

            $labels[] = $label;
            $counts[] = $count;

            if ($count >= $peakCount) {
                $peakCount = $count;
                $peakLabel = $label;
            }

            $cursor = $bucket === 'month' ? $cursor->addMonth() : $cursor->addDay();
        }

        $total = array_sum($counts);
        $bucketCount = count($counts);

        return [
            'labels' => $labels,
            'counts' => $counts,
            'total' => $total,
            'average' => $bucketCount > 0 ? round($total / $bucketCount, 2) : 0.0,
            'peak_count' => $peakCount,
            'peak_label' => $peakLabel,
            'bucket' => $bucket,
            'truncated' => $truncated,
        ];
    }

    /**
     * @return array{0:string,1:CarbonImmutable,2:CarbonImmutable,3:bool}
     */
    private function registrationTimelineRange(string $period): array
    {
        $now = $this->now();
        $currentMonth = $now->startOfMonth();

        if ($period === 'all') {
            $first = $this->userScope()->reorder()->min('users.created_at');
            $start = $first === null
                ? $currentMonth->subMonths(5)
                : CarbonImmutable::parse($first)->startOfMonth();
            $earliest = $currentMonth->subMonths(AdminPaymentAnalyticsService::ALL_TIME_MAX_MONTHS - 1);
            $isTruncated = $start->lessThan($earliest);

            return ['month', $isTruncated ? $earliest : $start, $currentMonth, $isTruncated];
        }

        return match ($period) {
            '7d' => ['day', $now->subDays(6), $now, false],
            '30d' => ['day', $now->subDays(29), $now, false],
            '90d' => ['month', $currentMonth->subMonths(2), $currentMonth, false],
            '180d' => ['month', $currentMonth->subMonths(5), $currentMonth, false],
            '270d' => ['month', $currentMonth->subMonths(8), $currentMonth, false],
            '365d' => ['month', $currentMonth->subMonths(11), $currentMonth, false],
            default => throw new InvalidArgumentException('Unsupported dashboard registration period.'),
        };
    }

    private function registrationsSince(CarbonImmutable $start): int
    {
        return $this->userScope()
            ->where('created_at', '>=', $start)
            ->count();
    }

    private function registrationsBetween(CarbonImmutable $start, CarbonImmutable $end): int
    {
        return $this->userScope()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->count();
    }

    // ---------------------------------------------------------------------
    // Quiz content
    // ---------------------------------------------------------------------

    /**
     * Authored content across the two independent products.
     *
     * The game engine stores questions as content_items rows under a
     * content_sets row of type game_questions. The online quiz is a separate
     * product with its own decks and questions; the two never share a table, so
     * they are reported separately rather than added together.
     *
     * Counts are totals, not the public hub scope: status/visibility filtering
     * would hide draft and small sets, and GameContentService downgrades any
     * set below PUBLIC_MIN_ITEMS to private. content_items is counted directly
     * rather than summing content_sets.items_count, which excludes
     * grouping_group rows by design and can drift from importer writes.
     *
     * @return array{questions:int,sets:int,quiz_questions:int,quiz_sets:int}
     */
    public function content(User $actor): array
    {
        return $this->remember($actor, 'content', [], function (): array {
            $gameSets = ContentSet::query()->where('type', GameContentService::SET_TYPE);

            return [
                // Join rather than whereIn: the subquery form makes MySQL
                // materialise every game set id before counting items.
                'questions' => ContentItem::query()
                    ->join('content_sets', 'content_sets.id', '=', 'content_items.set_id')
                    ->where('content_sets.type', GameContentService::SET_TYPE)
                    ->whereNull('content_sets.deleted_at')
                    ->count(),
                'sets' => $gameSets->count(),
                'quiz_questions' => OnlineQuizQuestion::query()->count(),
                'quiz_sets' => OnlineQuizSubject::query()->count(),
            ];
        });
    }

    /**
     * Game sets and their questions, partitioned by the set's primary game.
     *
     * A set's game is config->game_key. Legacy rows predate that key and are
     * served as tug_of_war by the hub, so NULL is coalesced the same way here.
     * config->supported_games is deliberately ignored: a set can list several
     * supported games, and counting it under each would double count. This is a
     * partition, so the rows always sum to the total set count.
     *
     * @return array<int, array{key:string,label:string,sets:int,questions:int}>
     */
    public function contentByGame(User $actor): array
    {
        return $this->remember($actor, 'content-by-game', ['locale' => app()->getLocale()], function (): array {
            $expression = $this->gameKeyExpression();

            $sets = ContentSet::query()
                ->where('type', GameContentService::SET_TYPE)
                ->selectRaw("{$expression} as game_key, COUNT(*) as total")
                ->groupBy('game_key')
                ->pluck('total', 'game_key');

            $questions = ContentItem::query()
                ->join('content_sets', 'content_sets.id', '=', 'content_items.set_id')
                ->where('content_sets.type', GameContentService::SET_TYPE)
                ->whereNull('content_sets.deleted_at')
                ->selectRaw("{$expression} as game_key, COUNT(*) as total")
                ->groupBy('game_key')
                ->pluck('total', 'game_key');

            $rows = [];

            foreach ((array) config('games.supported_games', []) as $key => $game) {
                $rows[] = [
                    'key' => (string) $key,
                    'label' => __((string) ($game['label'] ?? $key)),
                    'sets' => (int) ($sets[$key] ?? 0),
                    'questions' => (int) ($questions[$key] ?? 0),
                ];
            }

            return $rows;
        });
    }

    /**
     * COALESCE(config->game_key, 'tug_of_war') in a driver-safe form.
     */
    private function gameKeyExpression(): string
    {
        $default = GameContentService::GAME_TUG_OF_WAR;

        return match (DB::connection()->getDriverName()) {
            'sqlite' => "COALESCE(json_extract(content_sets.config, '$.game_key'), '{$default}')",
            'pgsql' => "COALESCE(content_sets.config ->> 'game_key', '{$default}')",
            default => "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(content_sets.config, '$.game_key')), '{$default}')",
        };
    }

    // ---------------------------------------------------------------------
    // Operational queues
    // ---------------------------------------------------------------------

    /**
     * Work waiting on a human, so the dashboard reports actionable state rather
     * than history alone. Each entry carries its own permission so a queue is
     * only counted for an actor allowed to see that domain.
     *
     * @return array<int, array{key:string,count:int,oldest_days:int|null}>
     */
    public function queues(User $actor): array
    {
        // Which queues an actor sees depends on their individual permissions,
        // not on the coarse superadmin/staff scope. Two staff accounts with
        // different permissions must not share a cache entry, so the resolved
        // queue set is part of the key.
        $allowed = [];

        if ($this->actorHasAny($actor, 'withdrawals_view', 'withdrawals_manage')) {
            $allowed[] = 'withdrawals';
        }

        if ($this->actorHasAny($actor, 'support_view', 'support_reply', 'support_assign')) {
            $allowed[] = 'support';
        }

        if ($this->actorHasAny($actor, 'payments_view', 'payments_manage')) {
            $allowed[] = 'refunds';
        }

        if ($allowed === []) {
            return [];
        }

        return $this->remember($actor, 'queues', ['queues' => implode('+', $allowed)], function () use ($actor, $allowed): array {
            $rows = [];

            if (in_array('withdrawals', $allowed, true)) {
                $rows[] = $this->queueRow('withdrawals', Withdrawal::query()
                    ->whereIn('status', [Withdrawal::STATUS_PENDING, Withdrawal::STATUS_PROCESSING]));
            }

            if (in_array('support', $allowed, true)) {
                $rows[] = $this->queueRow('support', SupportTicket::query()->whereIn('status_key', array_map(
                    [SupportTicket::class, 'statusKey'],
                    [
                        SupportTicket::STATUS_NEW,
                        SupportTicket::STATUS_IN_REVIEW,
                    ],
                )));
            }

            if (in_array('refunds', $allowed, true)) {
                // Same definition as BillingInvariantMonitor::snapshot()'s
                // manual_review_refunds, but scoped to the actor: the monitor is
                // global and would leak staff refunds to a non-superadmin.
                $refunds = PaymentTransaction::query()
                    ->where('type', 'refund')
                    ->where('status', RefundGatewayResult::PENDING_MANUAL_REVIEW);

                if (! $actor->isSuperAdmin()) {
                    // Reuses paymentScope() rather than restating the user
                    // filter: one definition of what an actor may see.
                    $refunds->whereIn(
                        'payment_transactions.payment_id',
                        $this->paymentScope($actor)->select('payments.id'),
                    );
                }

                $rows[] = $this->queueRow('refunds', $refunds);
            }

            return $rows;
        });
    }

    /**
     * @return array{key:string,count:int,oldest_days:int|null}
     */
    private function queueRow(string $key, Builder $query): array
    {
        $count = (clone $query)->count();
        $oldest = $count > 0 ? (clone $query)->min('created_at') : null;

        return [
            'key' => $key,
            'count' => $count,
            // Carbon 3 returns a float here, which would render the age as
            // "3.7241 days". Whole elapsed days is what the caption states.
            'oldest_days' => $oldest
                ? (int) floor(CarbonImmutable::parse($oldest)->diffInDays($this->now()))
                : null,
        ];
    }

    private function actorHasAny(User $actor, string ...$permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($actor->hasAdminPermission((string) config('admin.permissions.'.$permission))) {
                return true;
            }
        }

        return false;
    }

    // ---------------------------------------------------------------------
    // Engagement
    // ---------------------------------------------------------------------

    /**
     * Distinct signed-in users active today and over the trailing 30 days.
     *
     * daily_user_activity_stats records guests under a shared 'guest' actor_key
     * with a NULL user_id, so only rows carrying a user_id are counted; a guest
     * is not a distinct known user. Stickiness is the usual DAU/MAU ratio.
     *
     * @return array{dau:int|null,mau:int,stickiness:float|null,includes_today:bool}
     */
    public function engagement(User $actor): array
    {
        $today = $this->now()->startOfDay();

        return Cache::remember(
            $this->liveCacheKey($actor, 'engagement', $today),
            self::LIVE_CACHE_TTL_SECONDS,
            fn (): array => $this->engagementWithToday($today),
        );
    }

    /**
     * @return array{dau:int|null,mau:int,stickiness:float|null,includes_today:bool}
     */
    private function engagementWithToday(CarbonImmutable $today): array
    {
        $beforeDays = array_map(fn (int $offset): CarbonImmutable => $today->subDays($offset), range(29, 1));
        $seenBefore = [];

        foreach ($this->activeUserIdsByDay($beforeDays) as $ids) {
            $seenBefore += array_fill_keys($ids, true);
        }

        $mauBeforeToday = count($seenBefore);
        $todayIds = $this->todayActiveUserIds($today);

        if ($todayIds === null) {
            return ['dau' => null, 'mau' => $mauBeforeToday, 'stickiness' => null, 'includes_today' => false];
        }

        $dau = count($todayIds);
        $mau = $mauBeforeToday + count(array_diff_key($todayIds, $seenBefore));

        return [
            'dau' => $dau,
            'mau' => $mau,
            'stickiness' => $mau > 0 ? round($dau / $mau * 100, 1) : 0.0,
            'includes_today' => true,
        ];
    }

    /**
     * @return array<int, true>|null
     */
    private function todayActiveUserIds(CarbonImmutable $today): ?array
    {
        $persisted = $this->activeUserIdsByDay([$today])[$today->toDateString()] ?? [];
        $snapshot = $this->liveSnapshot($today);

        if (! $snapshot['available'] && $persisted === []) {
            return null;
        }

        return array_fill_keys($persisted, true) + $this->analytics->eligibleUserIds($snapshot['active_user_ids']);
    }

    /**
     * @param  array<int, CarbonInterface>  $days
     * @return array<string, list<int>>
     */
    public function activeUserIdsByDay(array $days): array
    {
        return $this->analytics->activeUserIdsByDay($days);
    }

    // ---------------------------------------------------------------------
    // Active users by country
    // ---------------------------------------------------------------------

    public function canonicalCountryRange(?string $range): string
    {
        $candidate = trim((string) $range);

        return in_array($candidate, self::COUNTRY_RANGES, true) ? $candidate : 'today';
    }

    /**
     * @return array{rows:list<array{code:string,users:int}>,others:int,unknown:int,total:int,available:bool,complete:bool,as_of:?string,included_through:?string,since:?string,has_data:bool,starts_at_since:bool,unavailable_days:int,countries:int}
     */
    public function countryActivity(User $actor, string $range, string $audience = 'all'): array
    {
        $range = $this->canonicalCountryRange($range);
        $audience = $this->canonicalCountryAudience($audience);
        $today = $this->now()->startOfDay();

        $key = $this->liveCacheKey($actor, 'country-activity-'.$range.'-'.$audience, $today);
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $activity = $this->buildCountryActivity($range, $today);
        $activity['guests'] = $this->buildGuestCountryActivity($range, $today);
        $activity['plays'] = $this->buildCountryPlays($range, $today);
        $activity['table'] = $this->countryTable($activity, $audience);

        if (($activity['available'] || ! $activity['has_data'])
            && ($activity['guests']['available'] || ! $activity['guests']['has_data'])
            && $activity['plays']['available']) {
            Cache::put($key, $activity, self::LIVE_CACHE_TTL_SECONDS);
        }

        return $activity;
    }

    public function canonicalCountryAudience(?string $audience): string
    {
        $candidate = trim((string) $audience);

        return in_array($candidate, self::COUNTRY_AUDIENCES, true) ? $candidate : 'all';
    }

    public function activeGuestsToday(User $actor): ?int
    {
        $today = $this->now()->startOfDay();

        return Cache::remember(
            $this->liveCacheKey($actor, 'active-guests', $today),
            self::LIVE_CACHE_TTL_SECONDS,
            function () use ($today): ?int {
                $guests = $this->buildGuestCountryActivity('today', $today);

                return $guests['shown'] && $guests['available'] ? $guests['total'] : null;
            },
        );
    }

    /**
     * @return array{shown:bool,enabled:bool,counts:array<string,int>,unknown:int,total:int,available:bool,complete:bool,as_of:?string,since:?string,has_data:bool,starts_at_since:bool,unavailable_days:int,live_days:list<string>}
     */
    private function buildGuestCountryActivity(string $range, CarbonImmutable $today): array
    {
        $enabled = $this->analytics->guestCaptureEnabled();
        $since = $this->analytics->guestCountrySince();
        $rangeDays = $this->countryRangeDays($range, $today);
        $days = array_values(array_filter($rangeDays, fn (CarbonImmutable $day): bool => $since !== null && $day->gte($since)));
        $result = [
            'shown' => $enabled || $since !== null,
            'enabled' => $enabled,
            'counts' => [],
            'unknown' => 0,
            'total' => 0,
            'available' => false,
            'complete' => false,
            'as_of' => null,
            'since' => $since?->toDateString(),
            'has_data' => $days !== [],
            'starts_at_since' => $since !== null && $days !== [] && count($days) < count($rangeDays),
            'unavailable_days' => 0,
            'live_days' => [],
        ];

        if ($days === []) {
            return $result;
        }

        try {
            $states = $this->analytics->guestDayStates($days);

            if (count($days) === 1 && $states['persisted'] !== []) {
                $read = $this->analytics->persistedGuestCounts($days[0]);
                $liveDays = [];
                $unavailable = 0;
            } else {
                $liveDays = $states['live'];
                $read = $this->analytics->liveGuestCounts($liveDays);
                $unavailable = count($states['unavailable']) + count($states['persisted']);
            }
        } catch (\Throwable $e) {
            report($e);

            return [...$result, 'unavailable_days' => count($days)];
        }

        $complete = true;

        foreach ($days as $day) {
            if ($day->equalTo($today) || ! isset($states['completed'][$day->toDateString()])) {
                $complete = false;
            }
        }

        $counts = $read['counts'];
        $unknown = (int) ($counts[''] ?? 0);
        unset($counts['']);

        return [
            ...$result,
            'counts' => $counts,
            'unknown' => $unknown,
            'total' => $read['total'],
            'available' => $unavailable < count($days),
            'complete' => $complete && $unavailable === 0,
            'as_of' => $complete && $unavailable === 0 ? null : now()->toIso8601String(),
            'unavailable_days' => $unavailable,
            'live_days' => array_map(fn (CarbonImmutable $day): string => $day->toDateString(), $liveDays),
        ];
    }

    /**
     * @return array{available:bool,counts:array<string,int>,unknown:int,total:int,unavailable_days:int}
     */
    private function buildCountryPlays(string $range, CarbonImmutable $today): array
    {
        $days = $this->countryRangeDays($range, $today);

        try {
            $plays = $this->analytics->countryPlays($days);
        } catch (\Throwable $e) {
            report($e);

            return ['available' => false, 'counts' => [], 'unknown' => 0, 'total' => 0, 'unavailable_days' => count($days)];
        }

        return ['available' => $plays['unavailable_days'] < count($days), ...$plays];
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return array{audience:string,guests_shown:bool,plays_shown:bool,rows:list<array{code:string,users:int,guests:int,combined:int,plays:int}>,others:array{users:int,guests:int,combined:int,plays:int},unknown:array{users:int,guests:int,combined:int,plays:int},share_total:int,countries:int}
     */
    private function countryTable(array $activity, string $audience): array
    {
        $guests = $activity['guests'];
        $guestsShown = $guests['shown'] && $guests['available'];
        $audience = $guestsShown ? $audience : 'users';
        $figure = ['all' => 'combined', 'users' => 'users', 'guests' => 'guests'][$audience];
        $userCounts = $activity['available'] ? $activity['user_counts'] : [];
        $guestCounts = $guestsShown ? $guests['counts'] : [];
        $plays = $activity['plays'];
        $playCounts = $plays['available'] ? $plays['counts'] : [];
        $rows = [];

        foreach (array_keys($userCounts + $guestCounts) as $code) {
            $users = (int) ($userCounts[$code] ?? 0);
            $guestCount = (int) ($guestCounts[$code] ?? 0);
            $row = ['code' => (string) $code, 'users' => $users, 'guests' => $guestCount, 'combined' => $users + $guestCount, 'plays' => (int) ($playCounts[$code] ?? 0)];

            if ($row[$figure] > 0) {
                $rows[] = $row;
            }
        }

        usort($rows, fn (array $a, array $b): int => [$b[$figure], $a['code']] <=> [$a[$figure], $b['code']]);
        $rest = array_slice($rows, self::COUNTRY_TOP);
        $othersUsers = (int) array_sum(array_column($rest, 'users'));
        $othersGuests = $this->guestOthers($guests, $rest);
        $unknownUsers = $activity['available'] ? (int) $activity['unknown'] : 0;
        $unknownGuests = $guestsShown ? (int) $guests['unknown'] : 0;
        $userTotal = $activity['available'] ? (int) $activity['total'] : 0;
        $guestTotal = $guestsShown ? (int) $guests['total'] : 0;
        $top = array_slice($rows, 0, self::COUNTRY_TOP);
        $unknownPlays = $plays['available'] ? (int) $plays['unknown'] : 0;
        $othersPlays = $plays['available'] ? max(0, (int) $plays['total'] - (int) array_sum(array_column($top, 'plays')) - $unknownPlays) : 0;

        return [
            'audience' => $audience,
            'guests_shown' => $guestsShown,
            'plays_shown' => $plays['available'],
            'rows' => $top,
            'others' => ['users' => $othersUsers, 'guests' => $othersGuests, 'combined' => $othersUsers + $othersGuests, 'plays' => $othersPlays],
            'unknown' => ['users' => $unknownUsers, 'guests' => $unknownGuests, 'combined' => $unknownUsers + $unknownGuests, 'plays' => $unknownPlays],
            'share_total' => match ($figure) {
                'users' => $userTotal,
                'guests' => $guestTotal,
                default => $userTotal + $guestTotal,
            },
            'countries' => count($rows),
        ];
    }

    /**
     * @param  array<string, mixed>  $guests
     * @param  list<array{code:string,users:int,guests:int,combined:int,plays:int}>  $rest
     */
    private function guestOthers(array $guests, array $rest): int
    {
        $codes = array_values(array_filter(array_column($rest, 'code'), fn (string $code): bool => ($guests['counts'][$code] ?? 0) > 0));

        if ($codes === []) {
            return 0;
        }

        if ($guests['live_days'] === []) {
            return (int) array_sum(array_map(fn (string $code): int => (int) $guests['counts'][$code], $codes));
        }

        try {
            return $this->analytics->liveGuestUnion(
                array_map(fn (string $day): CarbonImmutable => CarbonImmutable::parse($day)->startOfDay(), $guests['live_days']),
                $codes,
            );
        } catch (\Throwable $e) {
            report($e);

            return (int) array_sum(array_map(fn (string $code): int => (int) $guests['counts'][$code], $codes));
        }
    }

    /**
     * @return array{rows:list<array{code:string,users:int}>,others:int,unknown:int,total:int,available:bool,complete:bool,as_of:?string,included_through:?string,since:?string,has_data:bool,starts_at_since:bool,unavailable_days:int,countries:int}
     */
    private function buildCountryActivity(string $range, CarbonImmutable $today): array
    {
        $since = $this->analytics->userCountrySince();
        $days = array_values(array_filter(
            $this->countryRangeDays($range, $today),
            fn (CarbonImmutable $day): bool => $since !== null && $day->gte($since),
        ));
        $result = [
            'rows' => [],
            'others' => 0,
            'unknown' => 0,
            'total' => 0,
            'available' => false,
            'complete' => false,
            'as_of' => null,
            'included_through' => null,
            'since' => $since?->toDateString(),
            'has_data' => $days !== [],
            'starts_at_since' => $since !== null && $days !== [] && count($days) < count($this->countryRangeDays($range, $today)),
            'unavailable_days' => 0,
            'countries' => 0,
            'user_counts' => [],
        ];

        if ($days === []) {
            return $result;
        }

        $first = $days[0];
        $last = $days[count($days) - 1];
        $completedAt = $this->countryCompletionMarkers($first, $last);
        $active = $this->activeUserIdsByDay($days);
        $persisted = $this->analytics->persistedUserCountries($first, $last);
        $users = [];
        $daysWon = [];
        $events = [];
        $complete = true;
        $asOf = null;
        $through = null;
        $unavailableDays = 0;

        foreach ($days as $day) {
            $date = $day->toDateString();
            $ids = array_fill_keys($active[$date] ?? [], true);
            $countries = $persisted[$date] ?? [];
            $marker = $completedAt[$date] ?? null;

            if ($day->equalTo($today) || $marker === null || ! $marker->gt($day->endOfDay())) {
                $complete = false;
                $snapshot = $this->liveSnapshot($day);
                $live = $this->analytics->userCountriesFor($day);
                $asOf = $snapshot['as_of'];

                if (! $snapshot['available'] || ! $live['available']) {
                    $unavailableDays++;

                    continue;
                }

                $ids += $this->analytics->eligibleUserIds($snapshot['active_user_ids']);

                foreach ($live['user_countries'] as $userId => $codes) {
                    foreach ($codes as $code => $count) {
                        $countries[$userId][$code] = max($countries[$userId][$code] ?? 0, $count);
                    }
                }
            }

            $through = $date;

            foreach (array_keys($ids) as $userId) {
                $users[$userId] = true;
                $dayCountries = $countries[$userId] ?? [];
                $winner = DailyAnalyticsService::dominantCountry($dayCountries);

                if ($winner === null) {
                    continue;
                }

                $daysWon[$userId][$winner] = ($daysWon[$userId][$winner] ?? 0) + 1;

                foreach ($dayCountries as $code => $count) {
                    $events[$userId][$code] = ($events[$userId][$code] ?? 0) + $count;
                }
            }
        }

        $counts = [];
        $unknown = 0;

        foreach (array_keys($users) as $userId) {
            $code = $this->rangeCountry($daysWon[$userId] ?? [], $events[$userId] ?? []);

            if ($code === null) {
                $unknown++;
            } else {
                $counts[$code] = ($counts[$code] ?? 0) + 1;
            }
        }

        $rows = [];

        foreach ($counts as $code => $count) {
            $rows[] = ['code' => (string) $code, 'users' => $count];
        }

        usort($rows, fn (array $a, array $b): int => [$b['users'], $a['code']] <=> [$a['users'], $b['code']]);

        return [
            ...$result,
            'rows' => array_slice($rows, 0, self::COUNTRY_TOP),
            'others' => (int) array_sum(array_column(array_slice($rows, self::COUNTRY_TOP), 'users')),
            'countries' => count($rows),
            'unknown' => $unknown,
            'total' => count($users),
            'available' => $through !== null,
            'complete' => $complete,
            'as_of' => $complete ? null : ($asOf ?? now()->toIso8601String()),
            'included_through' => $through,
            'unavailable_days' => $unavailableDays,
            'user_counts' => $counts,
        ];
    }

    /**
     * @return list<CarbonImmutable>
     */
    private function countryRangeDays(string $range, CarbonImmutable $today): array
    {
        return match ($range) {
            'yesterday' => [$today->subDay()],
            '7d' => array_map(fn (int $offset): CarbonImmutable => $today->subDays($offset), range(6, 0)),
            default => [$today],
        };
    }

    /**
     * @return array<string, CarbonInterface>
     */
    private function countryCompletionMarkers(CarbonImmutable $first, CarbonImmutable $last): array
    {
        $markers = [];

        DailyActiveCountryStat::query()
            ->toBase()
            ->where('country_code', '')
            ->whereNotNull('completed_at')
            ->whereBetween('stat_date', [$first, $last->endOfDay()])
            ->get(['stat_date', 'completed_at'])
            ->each(function (object $row) use (&$markers): void {
                $markers[CarbonImmutable::parse((string) $row->stat_date)->toDateString()] = CarbonImmutable::parse((string) $row->completed_at);
            });

        return $markers;
    }

    /**
     * @param  array<string, int>  $daysWon
     * @param  array<string, int>  $events
     */
    private function rangeCountry(array $daysWon, array $events): ?string
    {
        $best = null;

        foreach ($daysWon as $code => $days) {
            $code = (string) $code;

            if ($best === null) {
                $best = $code;

                continue;
            }

            $candidate = [$days, $events[$code] ?? 0];
            $current = [$daysWon[$best], $events[$best] ?? 0];

            if ($candidate > $current || ($candidate === $current && strcmp($code, $best) < 0)) {
                $best = $code;
            }
        }

        return $best;
    }

    // ---------------------------------------------------------------------
    // Daily traffic
    // ---------------------------------------------------------------------

    /**
     * @return array<int, string>
     */
    public function trafficMetrics(): array
    {
        if ((bool) config('edugames.analytics.visitor_cookie_enabled', false)) {
            return self::TRAFFIC_METRICS;
        }

        return array_values(array_diff(self::TRAFFIC_METRICS, ['page_views']));
    }

    /**
     * The trailing TRAFFIC_DAYS days, each compared with the same weekday a week
     * earlier: traffic on this platform is weekly-seasonal, so Monday against Sunday
     * reads as a collapse every week. The window is queried seven days wider than it
     * is rendered so the oldest rendered row still has its comparison day.
     *
     * Unique visitors and page views come from the site-wide row that
     * DailyAnalyticsService writes under the `page` context; plays exclude it, so a
     * page view is never counted as a play. Depth is plays per visitor, computed here
     * and never stored — a stored ratio would go stale the moment either side is
     * re-flushed.
     *
     * @return array{days:int,metrics:array<int, string>,rows:array<int, array<string, mixed>>,totals:array<string, array{total:int|null,per_day:float|null}>}
     */
    public function dailyTraffic(User $actor, string $country = self::TRAFFIC_ALL_COUNTRIES): array
    {
        $today = $this->now()->startOfDay();
        $window = self::TRAFFIC_DAYS + 7;
        $metrics = $this->trafficMetrics();
        $country = $this->canonicalTrafficCountry($country, $actor);

        $persisted = $country === self::TRAFFIC_ALL_COUNTRIES
            ? $this->remember(
                $actor,
                'daily-traffic',
                ['day' => $today->format('Ymd')],
                fn (): array => $this->persistedTrafficDays($today, $window),
            )
            // The per-country layer reads this day's live hash and sketches itself, so it keeps the
            // live window rather than the 120/600 s one, which would outlive the "as of" stamp
            // printed beside it (`2026-11-01-code-review-02.md` CR-06).
            : Cache::remember(
                $this->liveCacheKey($actor, 'daily-traffic-'.$country, $today),
                self::LIVE_CACHE_TTL_SECONDS,
                fn (): array => $this->persistedCountryTrafficDays($today, $window, $country),
            );

        $daily = $this->withIncompleteTrafficDays($persisted, $today, $country !== self::TRAFFIC_ALL_COUNTRIES);
        $locale = DateLocale::carbon();
        $rows = [];

        for ($offset = 0; $offset < self::TRAFFIC_DAYS; $offset++) {
            $day = $today->subDays($offset);
            $date = $day->toDateString();
            $previous = $day->subDays(7)->toDateString();
            $comparable = $daily[$date]['complete'] && $daily[$previous]['complete'];
            $cells = [];

            $partial = (array) ($daily[$date]['partial'] ?? []);
            $previousPartial = (array) ($daily[$previous]['partial'] ?? []);

            foreach ($metrics as $metric) {
                $comparableMetric = $comparable
                    && ! in_array($metric, $partial, true)
                    && ! in_array($metric, $previousPartial, true);

                $cells[$metric] = $this->trafficCell(
                    $this->trafficValue($metric, $daily[$date], $date),
                    $comparableMetric ? $this->trafficValue($metric, $daily[$previous], $previous) : null,
                );
            }

            $rows[] = [
                'date' => $date,
                'label' => $day->locale($locale)->translatedFormat('d M'),
                'weekday' => $day->locale($locale)->translatedFormat('D'),
                'is_today' => $offset === 0,
                'complete' => $daily[$date]['complete'],
                'available' => $daily[$date]['available'],
                'as_of' => $daily[$date]['as_of'],
                'partial' => array_values($partial),
                'guests_paused' => (bool) ($daily[$date]['guests_paused'] ?? false),
                'metrics' => $cells,
            ];
        }

        return [
            'days' => self::TRAFFIC_DAYS,
            'metrics' => $metrics,
            'country' => $country,
            'rows' => $rows,
            'totals' => $this->trafficTotals($rows, $metrics),
        ];
    }

    public function canonicalTrafficCountry(?string $country, User $actor): string
    {
        $candidate = strtoupper(trim((string) $country));

        if ($candidate === '' || $candidate === strtoupper(self::TRAFFIC_ALL_COUNTRIES)) {
            return self::TRAFFIC_ALL_COUNTRIES;
        }

        return preg_match('/^[A-Z]{2}$/', $candidate) === 1 && in_array($candidate, $this->trafficCountries($actor), true)
            ? $candidate
            : self::TRAFFIC_ALL_COUNTRIES;
    }

    /**
     * Every country with a play, an active user or an active guest inside the rendered window,
     * most plays first. A code with no data in the window is not offered, so a selection can
     * never render an all-dashes table.
     *
     * @return list<string>
     */
    public function trafficCountries(User $actor): array
    {
        $today = $this->now()->startOfDay();
        $scope = $this->visibilityScope($actor);

        return Cache::flexible(
            implode(':', ['admin-dashboard', self::METRIC_VERSION, 'traffic-countries', $scope, (string) config('app.timezone'), $today->format('Ymd')]),
            [self::CACHE_TTL_SECONDS, self::CACHE_STALE_TTL_SECONDS],
            function () use ($today): array {
                $days = $this->trafficWindowDays($today, self::TRAFFIC_DAYS);
                $plays = [];

                foreach ($this->analytics->countryPlaysByDay($days) as $byCode) {
                    foreach ($byCode ?? [] as $code => $counts) {
                        if ((string) $code === '') {
                            continue;
                        }

                        $plays[(string) $code] = ($plays[(string) $code] ?? 0) + (int) $counts['plays'];
                    }
                }

                foreach ($this->analytics->activeGuestCountsByDay($days) as $byCode) {
                    foreach ($byCode ?? [] as $code => $guests) {
                        if ((string) $code !== '' && $guests > 0) {
                            $plays[(string) $code] ??= 0;
                        }
                    }
                }

                foreach ($this->persistedCountryUsers($days) as $byCode) {
                    foreach ($byCode as $code => $users) {
                        if ((string) $code !== '' && $users > 0) {
                            $plays[(string) $code] ??= 0;
                        }
                    }
                }

                $codes = array_keys($plays);
                usort($codes, fn (string $a, string $b): int => [$plays[$b], $a] <=> [$plays[$a], $b]);

                return $codes;
            },
        );
    }

    /**
     * @return list<CarbonImmutable>
     */
    private function trafficWindowDays(CarbonImmutable $today, int $days): array
    {
        return array_map(fn (int $offset): CarbonImmutable => $today->subDays($offset), range($days - 1, 0));
    }

    /**
     * The same six columns for one country. The country of a user is the day-dominant
     * request-IP country the active-country aggregate resolves, so a user active in two
     * countries on one day counts in one of them; a guest seen in two counts in each, which
     * is why the per-country figures can add up to more than the all-countries row.
     *
     * @return array<string, array{users:int|null,guests:int|null,plays:int,registrations:int,unique_logins:int,page_views:int,persisted:bool}>
     */
    private function persistedCountryTrafficDays(CarbonImmutable $today, int $window, string $country): array
    {
        $days = $this->trafficWindowDays($today, $window);
        $plays = $this->analytics->countryPlaysByDay($days);
        $guests = $this->analytics->activeGuestCountsByDay($days);
        $dominant = $this->dominantCountriesByDay($days);
        $users = $this->persistedCountryUsers($days, $dominant);
        $registrations = $this->trafficRegistrationsByUser($days);
        $logins = $this->trafficLoginsByUser($days);
        $rows = [];

        foreach ($days as $day) {
            $date = $day->toDateString();
            $dayPlays = $plays[$date] ?? null;
            // A day whose user map could be resolved answers 0 for a country with no user that
            // day; only a day that could not be resolved at all stays unknown.
            $dayUsers = isset($users[$date]) ? (int) ($users[$date][$country] ?? 0) : null;

            $rows[$date] = [
                'users' => $dayUsers,
                'guests' => $guests[$date] === null ? null : (int) ($guests[$date][$country] ?? 0),
                'plays' => $dayPlays === null ? null : (int) ($dayPlays[$country]['plays'] ?? 0),
                'page_views' => $dayPlays === null ? null : (int) ($dayPlays[$country]['page_views'] ?? 0),
                'registrations' => $this->countInCountry($registrations[$date] ?? [], $dominant[$date] ?? [], $country),
                'unique_logins' => $this->countInCountry($logins[$date] ?? [], $dominant[$date] ?? [], $country),
                'persisted' => $dayPlays !== null || $dayUsers !== null,
            ];
        }

        return $rows;
    }

    /**
     * @param  list<int>  $userIds
     * @param  array<int, string>  $dominant
     */
    private function countInCountry(array $userIds, array $dominant, string $country): int
    {
        $matched = 0;

        foreach ($userIds as $userId) {
            if (($dominant[$userId] ?? null) === $country) {
                $matched++;
            }
        }

        return $matched;
    }

    /**
     * Active users per day and country: the persisted aggregate for a day whose fold is
     * complete, the live resolution otherwise, and `null` for a day neither can answer.
     *
     * @param  list<CarbonImmutable>  $days
     * @param  array<string, array<int, string>>|null  $dominant
     * @return array<string, array<string, int>>
     */
    private function persistedCountryUsers(array $days, ?array $dominant = null): array
    {
        if ($days === []) {
            return [];
        }

        $first = $days[0];
        $last = $days[count($days) - 1];
        $markers = $this->countryCompletionMarkers($first, $last);
        $counts = [];

        DailyActiveCountryStat::query()
            ->toBase()
            ->whereBetween('stat_date', [$first, $last->endOfDay()])
            ->get(['stat_date', 'country_code', 'users_count'])
            ->each(function (object $row) use (&$counts, $markers): void {
                $date = CarbonImmutable::parse((string) $row->stat_date)->toDateString();
                $marker = $markers[$date] ?? null;

                if ($marker === null) {
                    return;
                }

                $counts[$date][(string) $row->country_code] = max(0, (int) $row->users_count);
            });

        $dominant ??= $this->dominantCountriesByDay($days);
        $active = $this->activeUserIdsByDay($days);
        $today = $this->now()->startOfDay();

        foreach ($days as $day) {
            $date = $day->toDateString();

            if (isset($counts[$date])) {
                continue;
            }

            $ids = array_fill_keys($active[$date] ?? [], true);
            // The live snapshot covers the same window the all-countries row covers — the
            // trailing seven days — so an older day whose country fold never ran stays unknown
            // rather than being resolved from a figure the row itself does not use
            // (`2026-11-01-code-review-02.md` CR-01).
            $snapshot = $day->greaterThanOrEqualTo($today->subDays(6))
                ? $this->liveSnapshot($day)
                : ['available' => false, 'active_user_ids' => []];

            // The persisted rows hold nothing for a day the fold has not reached, so the live
            // snapshot's own active accounts are added exactly as the all-countries row and the
            // country card add them. Without this a country's today reads a known zero
            // (`reports/traffic-players-country-20261020/2026-11-01-code-review.md` CR-01).
            if ($snapshot['available']) {
                $ids += $this->analytics->eligibleUserIds($snapshot['active_user_ids']);
            }

            if ($ids === [] && ! $snapshot['available']) {
                continue;
            }

            $byCode = [];

            foreach (array_keys($ids) as $userId) {
                $code = $dominant[$date][$userId] ?? '';
                $byCode[$code] = ($byCode[$code] ?? 0) + 1;
            }

            $counts[$date] = $byCode;
        }

        return $counts;
    }

    /**
     * @param  list<CarbonImmutable>  $days
     * @return array<string, array<int, string>>
     */
    private function dominantCountriesByDay(array $days): array
    {
        if ($days === []) {
            return [];
        }

        $persisted = $this->analytics->persistedUserCountries($days[0], $days[count($days) - 1]);
        // One marker read for the whole window: a query per day made a 21-day country render
        // issue 21 of them (`2026-11-01-code-review-02.md` CR-03).
        $markers = $this->countryCompletionMarkers($days[0], $days[count($days) - 1]);
        $dominant = [];

        foreach ($days as $day) {
            $date = $day->toDateString();
            $countries = $persisted[$date] ?? [];

            if (! $this->trafficDayIsFolded($date, $markers)) {
                $live = $this->analytics->userCountriesFor($day);

                if ($live['available']) {
                    foreach ($live['user_countries'] as $userId => $codes) {
                        foreach ($codes as $code => $count) {
                            $countries[$userId][$code] = max($countries[$userId][$code] ?? 0, $count);
                        }
                    }
                }
            }

            foreach ($countries as $userId => $codes) {
                $winner = DailyAnalyticsService::dominantCountry($codes);

                if ($winner !== null) {
                    $dominant[$date][(int) $userId] = $winner;
                }
            }
        }

        return $dominant;
    }

    /**
     * @param  array<string, CarbonInterface>  $markers
     */
    private function trafficDayIsFolded(string $date, array $markers): bool
    {
        return isset($markers[$date]);
    }

    /**
     * @param  list<CarbonImmutable>  $days
     * @return array<string, list<int>>
     */
    private function trafficRegistrationsByUser(array $days): array
    {
        if ($days === []) {
            return [];
        }

        $rows = [];

        $this->userScope()
            ->toBase()
            ->select(['users.id', 'users.created_at'])
            ->whereBetween('users.created_at', [$days[0], $days[count($days) - 1]->endOfDay()])
            ->get()
            ->each(function (object $row) use (&$rows): void {
                $rows[CarbonImmutable::parse((string) $row->created_at)->toDateString()][] = (int) $row->id;
            });

        return $rows;
    }

    /**
     * @param  list<CarbonImmutable>  $days
     * @return array<string, list<int>>
     */
    private function trafficLoginsByUser(array $days): array
    {
        if ($days === []) {
            return [];
        }

        $rows = [];

        DailyUserActivityStat::query()
            ->toBase()
            ->select(['stat_date', 'user_id'])
            ->whereNotNull('user_id')
            ->where('event_key', DailyAnalyticsService::EVENT_LOGIN_SUCCESS)
            ->whereBetween('stat_date', [$days[0], $days[count($days) - 1]->endOfDay()])
            ->distinct()
            ->get()
            ->each(function (object $row) use (&$rows): void {
                $rows[CarbonImmutable::parse((string) $row->stat_date)->toDateString()][] = (int) $row->user_id;
            });

        return $rows;
    }

    /**
     * @return array<string, array{users:int,guests:int|null,plays:int,registrations:int,unique_logins:int,page_views:int,persisted:bool}>
     */
    private function persistedTrafficDays(CarbonImmutable $today, int $window): array
    {
        $start = $today->subDays($window - 1);
        $plays = $this->trafficPlayTotals($start, $today);
        $registrations = $this->trafficRegistrationTotals($start, $today);
        $logins = $this->trafficLoginTotals($start, $today);
        $activityDays = DailyUserActivityStat::query()
            ->toBase()
            ->whereBetween('stat_date', [$start, $today->endOfDay()])
            ->distinct()
            ->pluck('stat_date')
            ->mapWithKeys(fn (mixed $date): array => [CarbonImmutable::parse((string) $date)->toDateString() => true])
            ->all();
        $windowDays = array_map(fn (int $offset): CarbonImmutable => $today->subDays($offset), range($window - 1, 0));
        $users = array_map('count', $this->activeUserIdsByDay($windowDays));
        $guests = $this->analytics->activeGuestTotalsByDay($windowDays);
        $days = [];

        for ($offset = 0; $offset < $window; $offset++) {
            $date = $today->subDays($offset)->toDateString();

            $days[$date] = [
                'users' => (int) ($users[$date] ?? 0),
                'guests' => $guests[$date] ?? null,
                'plays' => (int) ($plays[$date]['plays'] ?? 0),
                'registrations' => (int) ($registrations[$date] ?? 0),
                'unique_logins' => (int) ($logins[$date] ?? 0),
                'page_views' => (int) ($plays[$date]['page_views'] ?? 0),
                'persisted' => isset($plays[$date]) || isset($activityDays[$date]),
            ];
        }

        return $days;
    }

    /**
     * @param  array<string, array<string, int|bool>>  $persisted
     * @return array<string, array<string, mixed>>
     */
    private function withIncompleteTrafficDays(array $persisted, CarbonImmutable $today, bool $perCountry = false): array
    {
        $days = [];

        foreach ($persisted as $date => $values) {
            $days[$date] = [...$values, 'complete' => true, 'available' => true, 'as_of' => null];
        }

        $liveUserIds = $perCountry ? [] : $this->activeUserIdsByDay(array_map(
            fn (int $offset): CarbonImmutable => $today->subDays($offset),
            range(6, 0),
        ));

        for ($offset = 0; $offset < 7; $offset++) {
            $day = $today->subDays($offset);
            $date = $day->toDateString();

            if (! isset($days[$date]) || ($offset > 0 && $days[$date]['persisted'])) {
                continue;
            }

            $snapshot = $this->liveSnapshot($day);

            if ($offset > 0 && $snapshot['available'] && ! $snapshot['has_data']) {
                continue;
            }

            $days[$date]['complete'] = false;
            $days[$date]['available'] = $snapshot['available'];
            $days[$date]['as_of'] = $snapshot['as_of'];

            if ($perCountry) {
                // The per-country layer already carries this day's live figures: the country
                // hash and the country sketches are read per day there. The site-wide snapshot
                // would replace them with the all-countries totals.
                continue;
            }

            foreach (['plays', 'unique_logins', 'page_views'] as $metric) {
                $days[$date][$metric] = $snapshot['available']
                    ? max((int) $days[$date][$metric], (int) $snapshot[$metric])
                    : null;
            }

            $days[$date]['users'] = $snapshot['available']
                ? count(array_fill_keys($liveUserIds[$date] ?? [], true) + $this->analytics->eligibleUserIds($snapshot['active_user_ids']))
                : null;
        }

        return $this->withTrafficPlayers($days, $today);
    }

    /**
     * Active players are the signed-in accounts active that day plus the guests who played,
     * the same two populations the country card adds into its combined column. A sum, not a
     * union: a browser that signed in or out during the day can count in each part. Either
     * part unknown leaves the figure unknown rather than reporting the other part alone.
     *
     * @param  array<string, array<string, mixed>>  $days
     * @return array<string, array<string, mixed>>
     */
    private function withTrafficPlayers(array $days, CarbonImmutable $today): array
    {
        $captureDate = $this->analytics->guestCaptureDate();
        $captured = $captureDate?->toDateString();
        $enabled = $this->analytics->guestCaptureEnabled();

        foreach ($days as $date => $values) {
            $users = $values['users'] ?? null;
            $guests = $values['guests'] ?? null;
            $partial = [];

            if ($captured === null || $date < $captured) {
                $guests = null;
                $users = null;
            } elseif ($date === $captured) {
                // Counting was switched on inside this day, so its guests and its page views cover
                // part of it. None of the three carries a comparison; which of them still prints a
                // figure depends on the paused gate below, and the note is built from the cells.
                $partial = self::TRAFFIC_PARTIAL_METRICS;
            }

            if (! $enabled && $guests !== null && $values['complete'] !== true) {
                $guests = null;
            }

            $days[$date]['partial'] = $partial;
            $days[$date]['guests_paused'] = ! $enabled && $captured !== null;
            $days[$date]['unique_visitors'] = $users === null || $guests === null ? null : $users + $guests;
        }

        return $days;
    }

    /**
     * @param  array<string, mixed>  $day
     */
    private function trafficValue(string $metric, array $day, string $date): int|float|null
    {
        if ($metric === 'depth') {
            if (in_array('depth', (array) ($day['partial'] ?? []), true)) {
                return null;
            }

            $visitors = $this->trafficValue('unique_visitors', $day, $date);
            $plays = $this->trafficValue('plays', $day, $date);

            return $visitors !== null && $visitors > 0 && $plays !== null ? round($plays / $visitors, 2) : null;
        }

        $since = config('edugames.analytics.available_since.'.$metric);

        if (is_string($since) && $since !== '' && $date < $since) {
            return null;
        }

        return $day[$metric] ?? null;
    }

    /**
     * @return array{value:int|float|null,previous:int|float|null,delta:int|float|null,delta_percent:float|null}
     */
    private function trafficCell(int|float|null $value, int|float|null $previous): array
    {
        $delta = $value === null || $previous === null ? null : round($value - $previous, 2);

        // A week ago there was nothing to grow from, so the share is undefined. Reporting
        // it as +100% would invent a baseline the data does not carry.
        $percent = $delta !== null && (float) $previous > 0.0
            ? round($delta / (float) $previous * 100, 1)
            : null;

        return [
            'value' => $value,
            'previous' => $previous,
            'delta' => $delta,
            'delta_percent' => $percent,
        ];
    }

    /**
     * @param  array<int, array{complete:bool,partial:list<string>,metrics:array<string, array{value:int|float|null}>}>  $rows
     * @param  array<int, string>  $metrics
     * @return array<string, array{total:int|null,per_day:float|null}>
     */
    private function trafficTotals(array $rows, array $metrics): array
    {
        $complete = array_values(array_filter($rows, fn (array $row): bool => $row['complete']));
        $totals = [];

        foreach ($metrics as $metric) {
            if ($metric === 'depth') {
                continue;
            }

            $counted = array_values(array_filter(
                $complete,
                fn (array $row): bool => ! in_array($metric, $row['partial'], true),
            ));

            $values = array_values(array_filter(
                array_map(fn (array $row): int|float|null => $row['metrics'][$metric]['value'] ?? null, $counted),
                fn (int|float|null $value): bool => $value !== null,
            ));
            $sum = (int) array_sum($values);

            $totals[$metric] = [
                'total' => $values !== [] && in_array($metric, self::TRAFFIC_SUMMABLE_METRICS, true) ? $sum : null,
                'per_day' => $values !== [] ? round($sum / count($values), 2) : null,
            ];
        }

        if (in_array('depth', $metrics, true)) {
            $plays = 0;
            $visitors = 0;

            foreach ($complete as $row) {
                if (in_array('depth', $row['partial'], true)) {
                    continue;
                }

                $rowPlays = $row['metrics']['plays']['value'] ?? null;
                $rowVisitors = $row['metrics']['unique_visitors']['value'] ?? null;

                if ($rowPlays !== null && $rowVisitors !== null) {
                    $plays += (int) $rowPlays;
                    $visitors += (int) $rowVisitors;
                }
            }

            $totals['depth'] = [
                'total' => null,
                'per_day' => $visitors > 0 ? round($plays / $visitors, 2) : null,
            ];
        }

        return $totals;
    }

    /**
     * @return array{date:string,as_of:string,available:bool,has_data:bool,plays:int|null,page_views:int|null,unique_visitors:int|null,unique_logins:int|null,active_user_ids:array<int, int>}
     */
    private function liveSnapshot(CarbonImmutable $day): array
    {
        return Cache::remember(
            implode(':', ['admin-dashboard', self::METRIC_VERSION, 'snapshot', (string) config('app.timezone'), $day->format('Ymd')]),
            self::LIVE_CACHE_TTL_SECONDS,
            fn (): array => $this->analytics->snapshotFor($day),
        );
    }

    private function liveCacheKey(User $actor, string $metric, CarbonImmutable $day): string
    {
        return implode(':', [
            'admin-dashboard',
            self::METRIC_VERSION,
            $metric.'-live',
            $this->visibilityScope($actor),
            (string) config('app.timezone'),
            $day->format('Ymd'),
        ]);
    }

    /**
     * @return array<string, array{plays:int,page_views:int,unique_visitors:int}>
     */
    private function trafficPlayTotals(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return DailyGameStat::query()
            ->toBase()
            ->select('stat_date')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN game_context = ? THEN plays_count ELSE 0 END), 0) as page_views',
                [DailyAnalyticsService::CONTEXT_PAGE],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN game_context <> ? THEN plays_count ELSE 0 END), 0) as play_total',
                [DailyAnalyticsService::CONTEXT_PAGE],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN game_context = ? THEN unique_visitors ELSE 0 END), 0) as unique_visitors',
                [DailyAnalyticsService::CONTEXT_PAGE],
            )
            ->whereBetween('stat_date', [$start, $end->endOfDay()])
            ->groupBy('stat_date')
            ->get()
            ->mapWithKeys(fn (object $row): array => [
                CarbonImmutable::parse((string) $row->stat_date)->toDateString() => [
                    'plays' => (int) $row->play_total,
                    'page_views' => (int) $row->page_views,
                    'unique_visitors' => (int) $row->unique_visitors,
                ],
            ])
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function trafficRegistrationTotals(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $this->userScope()
            ->toBase()
            ->selectRaw('DATE(users.created_at) as stat_day, COUNT(*) as registered')
            ->whereBetween('users.created_at', [$start, $end->endOfDay()])
            ->groupBy('stat_day')
            ->get()
            ->mapWithKeys(fn (object $row): array => [
                CarbonImmutable::parse((string) $row->stat_day)->toDateString() => (int) $row->registered,
            ])
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function trafficLoginTotals(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return DailyUserActivityStat::query()
            ->toBase()
            ->select('stat_date')
            ->selectRaw('COUNT(DISTINCT user_id) as signed_in')
            ->whereNotNull('user_id')
            ->where('event_key', DailyAnalyticsService::EVENT_LOGIN_SUCCESS)
            ->whereBetween('stat_date', [$start, $end->endOfDay()])
            ->groupBy('stat_date')
            ->get()
            ->mapWithKeys(fn (object $row): array => [
                CarbonImmutable::parse((string) $row->stat_date)->toDateString() => (int) $row->signed_in,
            ])
            ->all();
    }

    // ---------------------------------------------------------------------
    // Checkout funnel
    // ---------------------------------------------------------------------

    /**
     * Checkout funnel over the trailing FUNNEL_DAYS, counted by membership.
     *
     * A step counts a user only when that user also performed every earlier
     * step inside the same window, so the series is monotonically decreasing
     * and a share can never exceed 100%.
     *
     * This is deliberately not a time-ordered funnel: daily_user_activity_stats
     * aggregates to a whole day, so the order of two events on the same day is
     * unknowable and no per-event timestamp exists to reconstruct it. Membership
     * is the strongest claim the data supports.
     *
     * Guests are excluded (they share one 'guest' actor_key and would collapse
     * into a single fake user), which costs nothing here: every checkout route
     * is behind the auth middleware, so these events only ever have a user.
     *
     * @return array{steps:array<int, array{key:string,users:int,share:float,step_share:float}>,days:int,entered:int,pricing:array{members:int, guest_views:int},rejections:array<string, int>,counted_since:string|null}
     */
    public function funnel(User $actor): array
    {
        return $this->remember($actor, 'funnel', [], function (): array {
            [$viewed, $started, $paid] = self::FUNNEL_STEPS;

            $today = $this->now()->startOfDay();

            // Bind Carbon instances, not date strings: see engagement().
            $perUser = DailyUserActivityStat::query()
                ->whereNotNull('user_id')
                ->whereIn('event_key', self::FUNNEL_STEPS)
                ->whereBetween('stat_date', [$today->subDays(self::FUNNEL_DAYS - 1), $today->endOfDay()])
                ->whereIn('user_id', $this->userScope()->select('users.id'))
                ->groupBy('user_id')
                ->selectRaw(
                    'user_id, '
                    ."MAX(CASE WHEN event_key = '{$viewed}' THEN 1 ELSE 0 END) as saw, "
                    ."MAX(CASE WHEN event_key = '{$started}' THEN 1 ELSE 0 END) as began, "
                    ."MAX(CASE WHEN event_key = '{$paid}' THEN 1 ELSE 0 END) as won"
                );

            $row = DB::query()
                ->fromSub($perUser, 'funnel')
                ->selectRaw(
                    'COALESCE(SUM(CASE WHEN funnel.saw = 1 THEN 1 ELSE 0 END), 0) as step_1, '
                    .'COALESCE(SUM(CASE WHEN funnel.saw = 1 AND funnel.began = 1 THEN 1 ELSE 0 END), 0) as step_2, '
                    .'COALESCE(SUM(CASE WHEN funnel.saw = 1 AND funnel.began = 1 AND funnel.won = 1 THEN 1 ELSE 0 END), 0) as step_3'
                )
                ->first();

            $counts = [
                (int) ($row->step_1 ?? 0),
                (int) ($row->step_2 ?? 0),
                (int) ($row->step_3 ?? 0),
            ];

            $entered = $counts[0];
            $steps = [];

            foreach (self::FUNNEL_STEPS as $index => $key) {
                $previous = $index === 0 ? $entered : $counts[$index - 1];

                $steps[] = [
                    'key' => $key,
                    'users' => $counts[$index],
                    'share' => $entered > 0 ? round($counts[$index] / $entered * 100, 1) : 0.0,
                    'step_share' => $previous > 0 ? round($counts[$index] / $previous * 100, 1) : 0.0,
                ];
            }

            return [
                'steps' => $steps,
                'days' => self::FUNNEL_DAYS,
                'entered' => $entered,
                'pricing' => $this->pricingReach($today),
                'rejections' => $this->checkoutRejections($today),
                'counted_since' => $this->checkoutSignalsSince(),
            ];
        });
    }

    /**
     * @return array{members:int, guest_views:int}
     */
    private function pricingReach(CarbonImmutable $today): array
    {
        $window = [$today->subDays(self::FUNNEL_DAYS - 1), $today->endOfDay()];
        $views = DailyUserActivityStat::query()
            ->where('event_key', DailyAnalyticsService::EVENT_PRICING_VIEWED)
            ->whereBetween('stat_date', $window);

        return [
            'members' => (int) (clone $views)
                ->whereNotNull('user_id')
                ->whereIn('user_id', $this->userScope()->select('users.id'))
                ->distinct()
                ->count('user_id'),
            'guest_views' => (int) (clone $views)->where('actor_key', 'guest')->sum('total_count'),
        ];
    }

    private function checkoutSignalsSince(): ?string
    {
        $first = DailyUserActivityStat::query()
            ->whereIn('event_key', [DailyAnalyticsService::EVENT_PRICING_VIEWED, DailyAnalyticsService::EVENT_CHECKOUT_REJECTED])
            ->min('stat_date');

        return $first === null ? null : CarbonImmutable::parse((string) $first)->toDateString();
    }

    /**
     * @return array<string, int>
     */
    private function checkoutRejections(CarbonImmutable $today): array
    {
        return DailyUserActivityStat::query()
            ->where('event_key', DailyAnalyticsService::EVENT_CHECKOUT_REJECTED)
            ->whereBetween('stat_date', [$today->subDays(self::FUNNEL_DAYS - 1), $today->endOfDay()])
            ->whereIn('user_id', $this->userScope()->select('users.id'))
            ->groupBy('context_key')
            ->selectRaw('context_key, SUM(total_count) as total')
            ->orderByDesc('total')
            ->orderBy('context_key')
            ->pluck('total', 'context_key')
            ->map(fn ($total): int => (int) $total)
            ->all();
    }

    // ---------------------------------------------------------------------
    // Payments
    // ---------------------------------------------------------------------

    /**
     * Users with the most confirmed payments in one currency; volume, then the latest
     * payment, break ties. A row that retained no money is neither counted nor dated.
     * Never cached: the widget renders live model records so its row
     * actions can be authorized per record.
     *
     * The aggregate runs first and joins onto users, so only actual payers are
     * summed. Selecting the sum per user with a correlated subquery instead
     * would evaluate it once per row across the whole user table.
     *
     * Admin accounts are excluded for every actor, matching the dashboard's
     * user population and UserResource's staff-visibility boundary.
     */
    public function topPayersQuery(string $currency, int $limit = self::TOP_PAYERS_LIMIT): Builder
    {
        $totals = Payment::query()
            ->withdrawalBalanceEligible()
            ->where('status', PaymentStatus::Paid->value)
            ->where('currency', strtoupper(trim($currency)))
            ->whereNotNull('user_id')
            ->withSettledRefunds()
            ->groupBy('user_id')
            ->selectRaw(
                'user_id, COALESCE(SUM('.Payment::retainedAmountSql().'), 0) as total_minor, '
                .'SUM(CASE WHEN '.Payment::retainedAmountSql().' > 0 THEN 1 ELSE 0 END) as payments_count, '
                .'MAX(CASE WHEN '.Payment::retainedAmountSql().' > 0 THEN COALESCE(payments.paid_at, payments.created_at) END) as last_paid_at'
            )
            ->havingRaw('SUM(CASE WHEN '.Payment::retainedAmountSql().' > 0 THEN 1 ELSE 0 END) > 0');

        return $this->userScope()
            ->joinSub($totals, 'payment_totals', 'payment_totals.user_id', '=', 'users.id')
            ->select([
                'users.id',
                'users.name',
                'users.email',
                'payment_totals.total_minor',
                'payment_totals.payments_count',
                'payment_totals.last_paid_at',
            ])
            ->orderByDesc('payment_totals.payments_count')
            ->orderByDesc('payment_totals.total_minor')
            ->orderByDesc('payment_totals.last_paid_at')
            ->orderBy('users.id')
            ->limit(max(1, $limit));
    }

    /**
     * Monthly recurring revenue, normalising each active paid plan to a month.
     *
     * Mirrors the laravel/spark-legacy formula (annual plans divided by 12),
     * generalised to this schema's plans.duration_months. Counts one effective
     * plan per user via the same partition as subscriptions(), so a user with
     * both a free and a paid subscription is not counted twice. Gift and free
     * plans are excluded: they are worth 0 and would only dilute the average.
     *
     * The per-user figure divides by payers, not by the whole user base, so it
     * is ARPPU (average revenue per paying user) and is named as such. Dividing
     * MRR by every eligible user would be ARPU and is a different, much smaller
     * number on a freemium product.
     *
     * @return array{mrr_minor:int,arr_minor:int,arppu_minor:int,payers:int,currency:string}
     */
    public function recurringRevenue(User $actor, string $currency): array
    {
        return $this->remember($actor, 'mrr', ['currency' => $currency], function () use ($currency): array {
            $ranked = DB::table('subscriptions')
                ->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
                ->where('plans.code', '!=', self::PLAN_FREE)
                ->where('plans.code', '!=', self::PLAN_GIFT)
                ->where('plans.duration_months', '>', 0)
                ->whereIn('subscriptions.status', SubscriptionStatus::accessGrantingValues())
                ->whereIn('subscriptions.user_id', $this->userScope()->select('users.id'))
                ->where(function ($query): void {
                    $this->applyCurrentPeriodFilter($query);
                })
                ->selectRaw(
                    'subscriptions.user_id as user_id, plans.price_minor as price_minor, '
                    .'plans.duration_months as duration_months, '
                    .'ROW_NUMBER() OVER ('
                    .'PARTITION BY subscriptions.user_id '
                    .'ORDER BY COALESCE(subscriptions.current_period_ends_at, subscriptions.ends_at) DESC, subscriptions.id DESC'
                    .') as effective_rank'
                );

            $row = DB::query()
                ->fromSub($ranked, 'effective')
                ->where('effective.effective_rank', 1)
                ->selectRaw('COUNT(*) as payers, COALESCE(SUM(effective.price_minor / effective.duration_months), 0) as mrr_minor')
                ->first();

            $mrr = (int) round((float) ($row->mrr_minor ?? 0));
            $payers = (int) ($row->payers ?? 0);

            return [
                'mrr_minor' => $mrr,
                'arr_minor' => $mrr * 12,
                'arppu_minor' => $payers > 0 ? (int) round($mrr / $payers) : 0,
                'payers' => $payers,
                'currency' => $currency,
            ];
        });
    }

    // ---------------------------------------------------------------------
    // Payments
    // ---------------------------------------------------------------------

    /**
     * @return array<int, string>
     */
    public function paymentPeriods(): array
    {
        return AdminPaymentAnalyticsService::periods();
    }

    public function canonicalPeriod(?string $period): string
    {
        $candidate = trim((string) $period);

        return AdminPaymentAnalyticsService::isPeriod($candidate) ? $candidate : '7d';
    }

    /**
     * @return array<int, string>
     */
    public function paymentCurrencies(User $actor): array
    {
        return $this->remember(
            $actor,
            'currencies',
            [],
            fn (): array => $this->payments->currencies($this->paymentScope($actor)),
        );
    }

    public function canonicalCurrency(User $actor, ?string $currency): string
    {
        $available = $this->paymentCurrencies($actor);
        $candidate = strtoupper(trim((string) $currency));

        if ($candidate !== '' && in_array($candidate, $available, true)) {
            return $candidate;
        }

        return $available[0] ?? $this->payments->fallbackCurrency();
    }

    /**
     * Confirmed net paid volume for one period and one currency. A full refund moves
     * the row to PaymentStatus::Refunded; a settled part refund is netted per row (O-145).
     */
    public function paymentDynamics(User $actor, string $period, string $currency): array
    {
        if (! AdminPaymentAnalyticsService::isPeriod($period)) {
            throw new InvalidArgumentException('Unsupported dashboard payment period.');
        }

        return $this->remember(
            $actor,
            'payments',
            ['period' => $period, 'currency' => $currency, 'locale' => app()->getLocale()],
            fn (): array => $this->payments->timeline($this->paymentScope($actor), $period, $currency),
        );
    }

    /**
     * Headline KPI and the Sales card share this one contract, so the two can
     * never drift apart. Amounts stay in minor units end to end; format only at
     * the edge so no rounding is applied twice.
     *
     * Today, this week and this month are cumulative windows measured from
     * their boundary in the application timezone, with a Monday week start.
     *
     * @return array{total_amount_minor:int,total_net_amount_minor:int,total_count:int,today_amount_minor:int,today_count:int,week_amount_minor:int,week_count:int,month_amount_minor:int,month_count:int,currency:string}
     */
    public function sales(User $actor, string $currency): array
    {
        return $this->remember($actor, 'sales', ['currency' => $currency], function () use ($actor, $currency): array {
            $now = $this->now();
            $scope = $this->paymentScope($actor);

            $total = $this->paidWindow($scope, $currency, null);
            $today = $this->paidWindow($scope, $currency, $now->startOfDay());
            $week = $this->paidWindow($scope, $currency, $now->startOfWeek());
            $month = $this->paidWindow($scope, $currency, $now->startOfMonth());

            return [
                'total_amount_minor' => $total['amount_minor'],
                'total_net_amount_minor' => $total['net_amount_minor'],
                'total_count' => $total['count'],
                'today_amount_minor' => $today['amount_minor'],
                'today_count' => $today['count'],
                'week_amount_minor' => $week['amount_minor'],
                'week_count' => $week['count'],
                'month_amount_minor' => $month['amount_minor'],
                'month_count' => $month['count'],
                'currency' => $currency,
            ];
        });
    }

    /**
     * @param  Builder<Payment>  $scope
     * @return array{amount_minor:int,net_amount_minor:int,count:int}
     */
    private function paidWindow(Builder $scope, string $currency, ?CarbonImmutable $since): array
    {
        $query = (clone $scope)
            ->reorder()
            ->withdrawalBalanceEligible()
            ->where('payments.currency', strtoupper(trim($currency)))
            ->where('status', 'paid')
            ->withSettledRefunds();

        if ($since instanceof CarbonImmutable) {
            $query->where('created_at', '>=', $since);
        }

        $row = $query
            ->selectRaw('COUNT(*) as total_count, COALESCE(SUM('.Payment::retainedAmountSql().'), 0) as total_amount_minor, COALESCE(SUM('.Payment::netRetainedSql().'), 0) as net_amount_minor')
            ->first();

        return [
            'amount_minor' => (int) ($row->total_amount_minor ?? 0),
            'net_amount_minor' => (int) ($row->net_amount_minor ?? 0),
            'count' => (int) ($row->total_count ?? 0),
        ];
    }

    // ---------------------------------------------------------------------
    // Subscriptions
    // ---------------------------------------------------------------------

    /**
     * One effective plan per eligible user, counted once.
     *
     * The effective plan is the access-granting subscription on a non-free plan
     * with the greatest remaining term. It uses Subscription::grantingAt(), the
     * predicate User::activeSubscription() picks from, but orders by COALESCE(current_period_ends_at, ends_at) instead of
     * ends_at alone: ends_at may be NULL on rows that carry only a current
     * period, and MAX() would then discard the longest-running subscription.
     *
     * Segments are mutually exclusive and reconcile to users_total:
     *   gift        - effective plan code is gift
     *   active_paid - effective plan is non-free access other than gift
     *   expired     - no effective non-free access, but a non-free/gift
     *                 subscription exists in history
     *   free        - the residual: everyone else
     *
     * @return array{active_paid:int,gift:int,expired:int,free:int,active_access_total:int,eligible_total:int,plans:array<string,int>,has_unknown_plans:bool}
     */
    public function subscriptions(User $actor): array
    {
        return $this->remember($actor, 'subscriptions', [], function (): array {
            $eligibleTotal = $this->userScope()->count();
            $byPlan = $this->effectivePaidPlanCounts();

            $gift = (int) ($byPlan[self::PLAN_GIFT] ?? 0);
            $activePaid = 0;
            $plans = [];
            $hasUnknownPlans = false;

            foreach ($byPlan as $code => $count) {
                if ($code === self::PLAN_GIFT) {
                    continue;
                }

                $activePaid += $count;

                if (in_array($code, self::BREAKDOWN_PLAN_CODES, true)) {
                    $plans[$code] = $count;

                    continue;
                }

                $hasUnknownPlans = true;
                $plans['other'] = ($plans['other'] ?? 0) + $count;
            }

            $plans[self::PLAN_GIFT] = $gift;
            $expired = $this->expiredUserCount();

            // The doughnut splits users with no current paid access into
            // Expired and Free, so Free excludes Expired there. The plan
            // breakdown has no Expired segment: Free is its residual and
            // therefore absorbs expired users. Both reconcile to eligible_total.
            $free = max(0, $eligibleTotal - $gift - $activePaid - $expired);
            $plans[self::PLAN_FREE] = max(0, $eligibleTotal - $gift - $activePaid);

            return [
                'active_paid' => $activePaid,
                'gift' => $gift,
                'expired' => $expired,
                'free' => $free,
                'active_access_total' => $activePaid + $gift,
                'eligible_total' => $eligibleTotal,
                'plans' => $plans,
                'has_unknown_plans' => $hasUnknownPlans,
            ];
        });
    }

    /**
     * @return array<string, int>
     */
    private function effectivePaidPlanCounts(): array
    {
        $ranked = DB::table('subscriptions')
            ->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->where('plans.code', '!=', self::PLAN_FREE)
            ->whereIn('subscriptions.status', SubscriptionStatus::accessGrantingValues())
            ->whereIn('subscriptions.user_id', $this->userScope()->select('users.id'))
            ->where(function ($query): void {
                $this->applyCurrentPeriodFilter($query);
            })
            ->selectRaw(
                'subscriptions.user_id as user_id, plans.code as plan_code, '
                .'ROW_NUMBER() OVER ('
                .'PARTITION BY subscriptions.user_id '
                .'ORDER BY COALESCE(subscriptions.current_period_ends_at, subscriptions.ends_at) DESC, subscriptions.id DESC'
                .') as effective_rank'
            );

        return DB::query()
            ->fromSub($ranked, 'effective')
            ->where('effective.effective_rank', 1)
            ->groupBy('effective.plan_code')
            ->selectRaw('effective.plan_code as plan_code, COUNT(*) as total')
            ->pluck('total', 'plan_code')
            ->map(fn ($total): int => (int) $total)
            ->all();
    }

    private function expiredUserCount(): int
    {
        return $this->userScope()
            ->whereHas(
                'subscriptions',
                fn (Builder $query) => $query->whereHas('plan', fn ($plan) => $plan->where('code', '!=', self::PLAN_FREE)),
            )
            ->whereDoesntHave('subscriptions', function (Builder $query): void {
                $query
                    ->whereHas('plan', fn ($plan) => $plan->where('code', '!=', self::PLAN_FREE))
                    ->whereIn('status', SubscriptionStatus::accessGrantingValues())
                    ->where(function ($inner): void {
                        $this->applyCurrentPeriodFilter($inner);
                    });
            })
            ->count();
    }

    private function applyCurrentPeriodFilter(mixed $query): void
    {
        $query->whereIn('subscriptions.id', Subscription::query()->grantingAt($this->now())->select('id'));
    }

    // ---------------------------------------------------------------------
    // Free games
    // ---------------------------------------------------------------------

    /**
     * The selectable catalog is config('games.free_games') plus tug-of-war.
     *
     * Tug-of-war is included by owner decision so the legacy free_game history
     * stays comparable with the new demo and content_set plays. Other legacy
     * free_game keys (routing_algorithm) stay out of the selector and the All
     * Games aggregate alike, so the two always agree.
     *
     * @return array<int, array{key:string,label:string}>
     */
    public function freeGameCatalog(): array
    {
        return collect(config('games.free_games', []))
            ->map(fn (array $game, string $key): array => [
                'key' => (string) $key,
                'label' => __((string) ($game['label'] ?? $key)),
            ])
            ->values()
            ->push(['key' => self::FREE_GAME_TUG_OF_WAR, 'label' => __('games.tug_of_war_hub_title')])
            ->when((bool) config('chess.enabled'), fn ($games) => $games->push(['key' => self::FREE_GAME_CHESS, 'label' => __('chess.meta.title')]))
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public function freeGameKeys(): array
    {
        return array_map(static fn (array $game): string => $game['key'], $this->freeGameCatalog());
    }

    public function canonicalGameKey(?string $gameKey): string
    {
        $candidate = trim((string) $gameKey);

        if ($candidate === '' || $candidate === self::FREE_GAME_ALL) {
            return self::FREE_GAME_ALL;
        }

        return in_array($candidate, $this->freeGameKeys(), true) ? $candidate : self::FREE_GAME_ALL;
    }

    public function canonicalGameRange(?string $range): string
    {
        $candidate = trim((string) $range);

        return in_array($candidate, self::FREE_GAME_RANGES, true) ? $candidate : 'daily';
    }

    /**
     * Persisted plays plus every unflushed day's Redis counter, each in its own day.
     *
     * The flush job writes the Redis daily total with max() semantics rather
     * than adding to it, so each pending day reconciles as max(persisted, pending).
     * Adding them would double count every play once a same-day flush has run.
     *
     * @return array{labels:array<int,string>,values:array<int,int>,total:int,today:int,week:int,month:int,peak_value:int,peak_label:string|null,last_played_on:string|null,live_days:array<int,string>,pending_available:bool,persisted_through:string|null}
     */
    public function freeGames(User $actor, string $gameKey, string $range): array
    {
        $gameKey = $this->canonicalGameKey($gameKey);
        $range = $this->canonicalGameRange($range);
        $today = $this->now()->startOfDay();

        return $this->remember(
            $actor,
            'free-games',
            [
                'game' => $gameKey,
                'range' => $range,
                'locale' => app()->getLocale(),
                'date' => $today->format('Ymd'),
                'fold' => (string) $this->analytics->foldVersion(),
            ],
            function () use ($gameKey, $range, $today): array {
                $daily = $this->freeGameDailyTotals($gameKey);
                $pending = $this->pendingFreeGamePlaysByDate($gameKey);
                $todayKey = $today->toDateString();

                // max(), not +: the flush writes the same running total, per day.
                foreach ($pending['days'] as $date => $plays) {
                    $daily[$date] = max($daily[$date] ?? 0, $plays);
                }

                [$labels, $values] = $range === 'weekly'
                    ? $this->freeGameWeeklySeries($daily, $today)
                    : $this->freeGameDailySeries($daily, $range === 'monthly' ? 30 : 7, $today);

                $peakValue = $values === [] ? 0 : max($values);
                $peakLabel = null;

                if ($peakValue > 0) {
                    $peakLabel = $labels[array_search($peakValue, $values, true)] ?? null;
                }

                $persistedThrough = $this->freeGamePersistedThrough($gameKey);
                $lastPlayedOn = $this->freeGameLastPlayedOn($daily);

                return [
                    'labels' => $labels,
                    'values' => $values,
                    'total' => array_sum($daily),
                    'today' => $daily[$todayKey] ?? 0,
                    'week' => $this->freeGameWindowTotal($daily, 7, $today),
                    'month' => $this->freeGameWindowTotal($daily, 30, $today),
                    'peak_value' => $peakValue,
                    'peak_label' => $peakLabel,
                    'last_played_on' => $lastPlayedOn,
                    'live_days' => array_keys($pending['days']),
                    'pending_available' => $pending['available'],
                    'persisted_through' => $persistedThrough,
                ];
            }
        );
    }

    /**
     * @return array<string, int>
     */
    private function freeGameDailyTotals(string $gameKey): array
    {
        return $this->freeGameScope($gameKey)
            ->groupBy('stat_date')
            ->orderBy('stat_date')
            ->selectRaw('stat_date, COALESCE(SUM(plays_count), 0) as total')
            ->pluck('total', 'stat_date')
            ->mapWithKeys(fn ($total, $date): array => [
                CarbonImmutable::parse($date)->toDateString() => (int) $total,
            ])
            ->all();
    }

    /**
     * Persisted rows for one game, or for the whole catalog when the aggregate
     * scope is selected. Tug-of-war spans every subject of its three contexts;
     * each row is one identity, so the OR can never count a row twice.
     */
    private function freeGameScope(string $gameKey): Builder
    {
        $configured = $gameKey === self::FREE_GAME_ALL
            ? $this->configuredFreeGameKeys()
            : array_values(array_intersect([$gameKey], $this->configuredFreeGameKeys()));
        $withTugOfWar = in_array($gameKey, [self::FREE_GAME_ALL, self::FREE_GAME_TUG_OF_WAR], true);

        return DailyGameStat::query()->where(function (Builder $query) use ($configured, $withTugOfWar): void {
            $query->where(fn (Builder $free): Builder => $free
                ->where('game_context', DailyAnalyticsService::CONTEXT_FREE_GAME)
                ->where('subject_key', '')
                ->whereIn('game_key', $configured));

            if ($withTugOfWar) {
                $query->orWhere(fn (Builder $tug): Builder => $tug
                    ->where('game_key', self::FREE_GAME_TUG_OF_WAR)
                    ->whereIn('game_context', self::TUG_OF_WAR_CONTEXTS));
            }
        });
    }

    /**
     * @return array{available: bool, days: array<string, int>}
     */
    private function pendingFreeGamePlaysByDate(string $gameKey): array
    {
        $keys = match ($gameKey) {
            self::FREE_GAME_ALL => $this->configuredFreeGameKeys(),
            self::FREE_GAME_TUG_OF_WAR => [],
            default => [$gameKey],
        };
        $withTugOfWar = in_array($gameKey, [self::FREE_GAME_ALL, self::FREE_GAME_TUG_OF_WAR], true);

        return $this->analytics->pendingFreeGamePlaysByDate(
            $keys,
            $withTugOfWar ? self::FREE_GAME_TUG_OF_WAR : '',
            $withTugOfWar ? self::TUG_OF_WAR_CONTEXTS : [],
        );
    }

    /**
     * @return array<int, string>
     */
    private function configuredFreeGameKeys(): array
    {
        $keys = array_map('strval', array_keys(config('games.free_games', [])));

        if ((bool) config('chess.enabled')) {
            $keys[] = self::FREE_GAME_CHESS;
        }

        return $keys;
    }

    /**
     * @param  array<string, int>  $daily
     * @return array{0:array<int,string>,1:array<int,int>}
     */
    private function freeGameDailySeries(array $daily, int $days, CarbonImmutable $today): array
    {
        $labels = [];
        $values = [];
        $cursor = $today->subDays($days - 1);

        for ($i = 0; $i < $days; $i++) {
            $labels[] = $cursor->locale(DateLocale::carbon())->translatedFormat('d M');
            $values[] = $daily[$cursor->toDateString()] ?? 0;
            $cursor = $cursor->addDay();
        }

        return [$labels, $values];
    }

    /**
     * Eight Monday-to-Sunday buckets ending with the current week.
     *
     * @param  array<string, int>  $daily
     * @return array{0:array<int,string>,1:array<int,int>}
     */
    private function freeGameWeeklySeries(array $daily, CarbonImmutable $today): array
    {
        $labels = [];
        $values = [];
        $cursor = $today->startOfWeek()->subWeeks(7);

        for ($i = 0; $i < 8; $i++) {
            $weekEnd = $cursor->addDays(6);
            $total = 0;

            for ($day = $cursor; $day->lte($weekEnd); $day = $day->addDay()) {
                $total += $daily[$day->toDateString()] ?? 0;
            }

            $labels[] = $cursor->locale(DateLocale::carbon())->translatedFormat('d M');
            $values[] = $total;
            $cursor = $cursor->addWeek();
        }

        return [$labels, $values];
    }

    /**
     * @param  array<string, int>  $daily
     */
    private function freeGameWindowTotal(array $daily, int $days, CarbonImmutable $today): int
    {
        $total = 0;
        $cursor = $today->subDays($days - 1);

        for ($i = 0; $i < $days; $i++) {
            $total += $daily[$cursor->toDateString()] ?? 0;
            $cursor = $cursor->addDay();
        }

        return $total;
    }

    /**
     * @param  array<string, int>  $daily
     */
    private function freeGameLastPlayedOn(array $daily): ?string
    {
        $dates = array_keys(array_filter($daily, static fn (int $count): bool => $count > 0));

        if ($dates === []) {
            return null;
        }

        rsort($dates);

        return $dates[0];
    }

    /**
     * The newest persisted stat_date. The analytics flush runs once a day for
     * the previous day, so this is what "persisted through" means to the user.
     */
    private function freeGamePersistedThrough(string $gameKey): ?string
    {
        $latest = $this->freeGameScope($gameKey)->max('stat_date');

        return $latest ? CarbonImmutable::parse($latest)->toDateString() : null;
    }

    // ---------------------------------------------------------------------
    // Infrastructure
    // ---------------------------------------------------------------------

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.timezone'));
    }

    /**
     * Cache keys separate metric version, visibility scope, timezone and every
     * allowlisted selector. The actor's identity is never part of the key: the
     * coarse superadmin/staff scope is the whole visibility boundary, so a
     * plaintext user identifier would add no isolation and would leak an id.
     *
     * @param  array<string, string>  $parts
     */
    private function remember(User $actor, string $metric, array $parts, \Closure $callback): mixed
    {
        $segments = [
            'admin-dashboard',
            self::METRIC_VERSION,
            $metric,
            $this->visibilityScope($actor),
            (string) config('app.timezone'),
        ];

        foreach ($parts as $name => $value) {
            $segments[] = $name.':'.$value;
        }

        return Cache::flexible(
            implode(':', $segments),
            [self::CACHE_TTL_SECONDS, self::CACHE_STALE_TTL_SECONDS],
            $callback,
        );
    }
}
