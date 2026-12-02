<?php

namespace App\Console\Commands;

use App\Services\Analytics\DailyAnalyticsService;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CountryFunnelReportCommand extends Command
{
    protected $signature = 'analytics:country-funnel
        {--from= : First day to include, YYYY-MM-DD (default: 30 days before --to)}
        {--to= : Last day to include, YYYY-MM-DD (default: yesterday)}
        {--country=* : Limit the report to these ISO-3166-1 alpha-2 codes}
        {--provider= : Limit the rail-aware steps and the money rows to one payment provider}
        {--json : Emit the rows as JSON instead of a table}';

    protected $description = 'Per-country distinct users at each monetisation step: creation gate shown, creation refused, pricing viewed, checkout started, payment succeeded, and the payments recorded, split by cash, granted and organisation.';

    public const UNKNOWN_COUNTRY = '';

    private const STEPS = [
        'gate_shown' => DailyAnalyticsService::EVENT_CREATE_GATE_SHOWN,
        'create_refused' => DailyAnalyticsService::EVENT_CREATE_REFUSED,
        'pricing_viewed' => DailyAnalyticsService::EVENT_PRICING_VIEWED,
        'checkout_start' => DailyAnalyticsService::EVENT_CHECKOUT_START,
        'payment_success' => DailyAnalyticsService::EVENT_PAYMENT_SUCCESS,
    ];

    private const CLASSES = ['cash', 'granted', 'organisation'];

    /**
     * The two steps whose stored context names the rail: a checkout start carries
     * `<provider>:<plan>` and a payment success carries the provider code alone. The other
     * three steps carry no rail at all, so `--provider` reports them unfiltered rather than
     * as three zeros.
     */
    private const RAIL_AWARE_STEPS = ['checkout_start', 'payment_success'];

    private const NOTES = [
        'steps' => 'Step columns count distinct users at one country per user and day, so a user who moves between days appears under both countries and the columns do not sum to the window.',
        'money' => 'Money columns key on the row\'s own country_code; step columns key on the day-dominant country of the user activity aggregate.',
        'provider' => 'With --provider, the money rows, the coverage block and the per-plan table count only that rail, the checkout-start and payment-success steps count only that rail (their stored context names it) while the gate, refusal and pricing steps stay unfiltered, because no rail is known at those steps. The money rows and the per-plan table count that rail only.',
        'coverage' => 'Granted rows, organisation bank-transfer invoices and imported rows are required to carry no country, and so is every row created without a request of its own - a renewal on either rail. An organisation card checkout does carry the paying owner\'s country. So no class share is a capture rate on its own, and a growing cash share of nulls is recurring revenue, not a capture failure.',
    ];

    public function __construct(private readonly DailyAnalyticsService $analytics)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $to = $this->day('to');
        $from = $this->day('from');

        if ($to === false || $from === false) {
            return self::FAILURE;
        }

        $to ??= Carbon::yesterday()->startOfDay();
        $from ??= $to->copy()->subDays(29);

        if ($from->greaterThan($to)) {
            $this->error('--from is after --to.');

            return self::FAILURE;
        }

        $countries = $this->countries();

        if ($countries === false) {
            return self::FAILURE;
        }

        $report = [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'unfolded_days' => $this->unfoldedDays($from, $to),
            ...$this->report($from, $to, $countries),
        ];

        return $this->option('json') ? $this->emitJson($report) : $this->emitTables($report);
    }

    /**
     * @param  list<string>  $countries
     * @return array{rows: list<array<string, mixed>>, revenue: list<array<string, mixed>>, plans: list<array<string, mixed>>, coverage: array<string, int|string>}
     */
    private function report(Carbon $from, Carbon $to, array $countries): array
    {
        $steps = $this->stepCounts($from, $to, $countries);
        $payments = $this->paymentCounts($from, $to, $countries);

        $codes = array_values(array_unique([...array_keys($steps), ...array_keys($payments['rows'])]));
        sort($codes);

        $rows = [];

        foreach ($codes as $code) {
            $row = ['country' => $code];

            foreach (array_keys(self::STEPS) as $step) {
                $row[$step] = (int) ($steps[$code][$step] ?? 0);
            }

            foreach (self::CLASSES as $class) {
                $row[$class.'_payments'] = (int) ($payments['rows'][$code][$class]['payments'] ?? 0);
                $row[$class.'_payers'] = (int) ($payments['rows'][$code][$class]['payers'] ?? 0);
            }

            $rows[] = $row;
        }

        return [
            'rows' => $rows,
            'revenue' => $payments['revenue'],
            'plans' => $this->planRows($from, $to),
            'coverage' => $payments['coverage'],
        ];
    }

    /**
     * One country per user and day, resolved exactly as the daily active-country aggregate
     * resolves it, so a user seen in two countries on one day is not counted in both. Folded
     * one day at a time so the per-user aggregate is never held for a whole window.
     *
     * @param  list<string>  $countries
     * @return array<string, array<string, int>>
     */
    private function stepCounts(Carbon $from, Carbon $to, array $countries): array
    {
        $byEvent = array_flip(self::STEPS);
        $seen = [];

        for ($day = $from->copy(); $day->lessThanOrEqualTo($to); $day->addDay()) {
            $dominant = [];

            foreach ($this->analytics->persistedUserCountries($day, $day) as $users) {
                foreach ($users as $userId => $codes) {
                    $dominant[(int) $userId] = DailyAnalyticsService::dominantCountry($codes) ?? self::UNKNOWN_COUNTRY;
                }
            }

            $this->activityRows($day)->each(function (object $row) use (&$seen, $dominant, $byEvent): void {
                $step = $byEvent[(string) $row->event_key] ?? null;

                if ($step === null) {
                    return;
                }

                if (! $this->matchesProvider((string) $step, $row->context_key ?? null)) {
                    return;
                }

                $userId = (int) $row->user_id;
                $seen[$dominant[$userId] ?? self::UNKNOWN_COUNTRY][$step][$userId] = true;
            });
        }

        $counts = [];

        foreach ($seen as $code => $steps) {
            if ($countries !== [] && ! in_array($code, $countries, true)) {
                continue;
            }

            foreach ($steps as $step => $users) {
                $counts[(string) $code][(string) $step] = count($users);
            }
        }

        return $counts;
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function activityRows(Carbon $day): Collection
    {
        return DB::table('daily_user_activity_stats')
            ->whereNotNull('user_id')
            ->whereIn('event_key', array_values(self::STEPS))
            ->where('stat_date', '>=', $day->copy()->startOfDay())
            ->where('stat_date', '<', $day->copy()->addDay()->startOfDay())
            ->distinct()
            ->get(['user_id', 'event_key', 'context_key']);
    }

    /**
     * A rail-aware step counts only the named rail; every other step is left alone.
     */
    private function matchesProvider(string $step, ?string $contextKey): bool
    {
        $provider = $this->providerCode();

        if ($provider === null || ! in_array($step, self::RAIL_AWARE_STEPS, true)) {
            return true;
        }

        $context = trim((string) $contextKey);

        return $step === 'checkout_start'
            ? str_starts_with($context, $provider.':')
            : $context === $provider;
    }

    private function providerCode(): ?string
    {
        $provider = strtolower(trim((string) $this->option('provider')));

        return $provider === '' ? null : $provider;
    }

    /**
     * @param  list<string>  $countries
     * @return array{rows: array<string, array<string, array<string, int>>>, revenue: list<array<string, mixed>>, coverage: array<string, int|string>}
     */
    private function paymentCounts(Carbon $from, Carbon $to, array $countries): array
    {
        $rows = [];
        $revenue = [];

        foreach (self::CLASSES as $class) {
            $counted = $this->restrictToClass($this->paidRows($from, $to), $class)
                ->when($countries !== [], fn ($builder) => $builder->whereIn('country_code', $countries))
                ->groupBy('country_code')
                ->select([
                    'country_code',
                    DB::raw('COUNT(*) as payments'),
                    DB::raw('COUNT(DISTINCT user_id) as payers'),
                ]);

            foreach ($counted->get() as $row) {
                $rows[(string) ($row->country_code ?? self::UNKNOWN_COUNTRY)][$class] = [
                    'payments' => (int) $row->payments,
                    'payers' => (int) $row->payers,
                ];
            }

            // Grouped with the currency, and never without it: two currencies of one
            // country are two figures, never one sum.
            $earned = $this->restrictToClass($this->paidRows($from, $to), $class)
                ->when($countries !== [], fn ($builder) => $builder->whereIn('country_code', $countries))
                ->groupBy('country_code', 'currency')
                ->select([
                    'country_code',
                    'currency',
                    DB::raw('COALESCE(SUM(amount_minor), 0) as revenue_minor'),
                ]);

            foreach ($earned->get() as $row) {
                if ((int) $row->revenue_minor <= 0) {
                    continue;
                }

                $revenue[] = [
                    'country' => (string) ($row->country_code ?? self::UNKNOWN_COUNTRY),
                    'currency' => (string) $row->currency,
                    'class' => $class,
                    'revenue_minor' => (int) $row->revenue_minor,
                ];
            }
        }

        usort($revenue, static fn (array $a, array $b): int => [$a['country'], $a['currency'], $a['class']] <=> [$b['country'], $b['currency'], $b['class']]);

        return [
            'rows' => $rows,
            'revenue' => $revenue,
            'coverage' => $this->coverage($from, $to),
        ];
    }

    /**
     * Never narrowed by --country: a share conditioned on "rows carrying one of these codes"
     * is always one, so the coverage figure would stop being falsifiable (SR-02).
     *
     * @return array<string, int|string>
     */
    private function coverage(Carbon $from, Carbon $to): array
    {
        $paid = (int) $this->paidRows($from, $to)->count();
        $paidWithCountry = (int) $this->paidRows($from, $to)->whereNotNull('country_code')->count();
        $intents = (int) $this->intentRows($from, $to)->count();
        $intentsWithCountry = (int) $this->intentRows($from, $to)->whereNotNull('country_code')->count();

        $coverage = [
            'scope' => 'every row in the window, not narrowed by --country',
            'paid_rows' => $paid,
            'paid_with_country' => $paidWithCountry,
            'paid_without_country' => $paid - $paidWithCountry,
            'intents' => $intents,
            'intents_with_country' => $intentsWithCountry,
            'intents_without_country' => $intents - $intentsWithCountry,
        ];

        // Granted and organisation rows are required to stay NULL, so only the cash share
        // measures capture; a single figure over all three reads structural nulls as failure.
        foreach (self::CLASSES as $class) {
            $rows = (int) $this->restrictToClass($this->paidRows($from, $to), $class)->count();
            $withCountry = (int) $this->restrictToClass($this->paidRows($from, $to), $class)
                ->whereNotNull('country_code')
                ->count();

            $coverage[$class.'_rows'] = $rows;
            $coverage[$class.'_with_country'] = $withCountry;
            $coverage[$class.'_without_country'] = $rows - $withCountry;
        }

        return $coverage;
    }

    private function intentRows(Carbon $from, Carbon $to): Builder
    {
        $rows = DB::table('payment_intents')
            ->where('created_at', '>=', $from->copy()->startOfDay())
            ->where('created_at', '<', $to->copy()->addDay()->startOfDay());

        $provider = $this->providerCode();

        // The coverage share divides captured countries by intents, so filtering only the
        // numerator would report one rail's payments against every rail's intents.
        return $provider === null
            ? $rows
            : $rows->whereIn('provider_id', DB::table('payment_providers')->where('code', $provider)->select('id'));
    }

    private function paidRows(Carbon $from, Carbon $to): Builder
    {
        $rows = DB::table('payments')
            ->whereNull('deleted_at')
            ->where('status', 'paid')
            ->where('paid_at', '>=', $from->copy()->startOfDay())
            ->where('paid_at', '<', $to->copy()->addDay()->startOfDay());

        $provider = $this->providerCode();

        return $provider === null
            ? $rows
            : $rows->whereIn('provider_id', DB::table('payment_providers')->where('code', $provider)->select('id'));
    }

    /**
     * The per-plan paid side of the elasticity control. It comes from `payments` rather than
     * from the activity table, because only a checkout start stores the plan beside the rail.
     *
     * @return list<array<string, mixed>>
     */
    private function planRows(Carbon $from, Carbon $to): array
    {
        if ($this->providerCode() === null) {
            return [];
        }

        return $this->restrictToClass($this->paidRows($from, $to), 'cash')
            ->leftJoin('plans', 'plans.id', '=', 'payments.plan_id')
            ->groupBy('plans.code', 'payments.currency')
            ->select([
                DB::raw('COALESCE(plans.code, \'\') as plan_code'),
                'payments.currency as currency',
                DB::raw('COUNT(*) as payments'),
                DB::raw('COUNT(DISTINCT payments.user_id) as payers'),
                DB::raw('SUM(payments.amount_minor) as amount_minor'),
            ])
            ->get()
            ->map(fn (object $row): array => [
                'plan_code' => (string) $row->plan_code,
                'currency' => (string) $row->currency,
                'payments' => (int) $row->payments,
                'payers' => (int) $row->payers,
                'amount_minor' => (int) $row->amount_minor,
            ])
            ->values()
            ->all();
    }

    /**
     * Cash is what the pre-change baseline counted: a real amount, not an admin grant and
     * not an organisation seat invoice, so neither can read as a teacher conversion.
     */
    private function restrictToClass(Builder $query, string $class): Builder
    {
        return match ($class) {
            'organisation' => $query->whereNotNull('organization_subscription_id'),
            'granted' => $query->whereNull('organization_subscription_id')
                ->where(fn ($builder) => $builder->where('is_synthetic', true)->orWhere('amount_minor', '<=', 0)),
            default => $query->whereNull('organization_subscription_id')
                ->where('amount_minor', '>', 0)
                ->where(fn ($builder) => $builder->where('is_synthetic', false)->orWhereNull('is_synthetic')),
        };
    }

    /**
     * @return list<string>|false
     */
    private function countries(): array|false
    {
        $codes = [];

        foreach ((array) $this->option('country') as $value) {
            $code = strtoupper(trim((string) $value));

            if (preg_match('/^[A-Z]{2}$/', $code) !== 1) {
                $this->error(sprintf('--country=%s is not an ISO-3166-1 alpha-2 code.', (string) $value));

                return false;
            }

            $codes[$code] = true;
        }

        return array_keys($codes);
    }

    private function day(string $option): Carbon|null|false
    {
        $raw = trim((string) $this->option($option));

        if ($raw === '') {
            return null;
        }

        try {
            $day = Carbon::createFromFormat('!Y-m-d', $raw);
        } catch (\Throwable) {
            $day = null;
        }

        if ($day === null || $day->format('Y-m-d') !== $raw) {
            $this->error(sprintf('--%s=%s is not a YYYY-MM-DD date.', $option, $raw));

            return false;
        }

        return $day->startOfDay();
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function emitJson(array $report): int
    {
        $report['notes'] = self::NOTES;

        $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function emitTables(array $report): int
    {
        $rows = $report['rows'];

        $this->info(sprintf('analytics.country_funnel from=%s to=%s countries=%d', $report['from'], $report['to'], count($rows)));

        $this->warnUnfoldedDays($report['unfolded_days']);

        if ($rows === []) {
            $this->warn('No activity or payment in that window. The per-user country aggregate starts 2026-10-17.');
            $this->emitNotesAndCoverage($report);

            return self::SUCCESS;
        }

        $this->table(
            ['country', 'gate shown', 'create refused', 'pricing viewed', 'checkout start', 'payment success', 'cash payments', 'cash payers', 'granted payments', 'granted payers', 'organisation payments', 'organisation payers'],
            array_map(static fn (array $row): array => [
                $row['country'] === self::UNKNOWN_COUNTRY ? '(none)' : $row['country'],
                $row['gate_shown'],
                $row['create_refused'],
                $row['pricing_viewed'],
                $row['checkout_start'],
                $row['payment_success'],
                $row['cash_payments'],
                $row['cash_payers'],
                $row['granted_payments'],
                $row['granted_payers'],
                $row['organisation_payments'],
                $row['organisation_payers'],
            ], $rows),
        );

        if ($report['revenue'] !== []) {
            $this->table(
                ['country', 'currency', 'class', 'revenue (minor)'],
                array_map(static fn (array $row): array => [
                    $row['country'] === self::UNKNOWN_COUNTRY ? '(none)' : $row['country'],
                    $row['currency'],
                    $row['class'],
                    $row['revenue_minor'],
                ], $report['revenue']),
            );
        }

        if (($report['plans'] ?? []) !== []) {
            $this->table(
                ['plan', 'currency', 'payments', 'payers', 'amount (minor)'],
                array_map(static fn (array $row): array => [
                    $row['plan_code'] === '' ? '(none)' : $row['plan_code'],
                    $row['currency'],
                    $row['payments'],
                    $row['payers'],
                    $row['amount_minor'],
                ], $report['plans']),
            );
        }

        $this->emitNotesAndCoverage($report);

        return self::SUCCESS;
    }

    /**
     * The coverage line is printed on every table run, an empty window included: a window
     * holding intents but no paid row and no activity still has a capture share to report
     * (`reports/geo-paid-teacher-tier-20261024/2026-10-25-code-review-02.md` CR-04).
     *
     * @param  array<string, mixed>  $report
     */
    private function emitNotesAndCoverage(array $report): void
    {
        foreach (self::NOTES as $note) {
            $this->line($note);
        }

        $coverage = $report['coverage'];
        $this->line(sprintf(
            'purchase-country coverage (%s): cash %d of %d, granted %d of %d, organisation %d of %d, all paid rows %d of %d; payment intents %d of %d.',
            $coverage['scope'],
            $coverage['cash_with_country'],
            $coverage['cash_rows'],
            $coverage['granted_with_country'],
            $coverage['granted_rows'],
            $coverage['organisation_with_country'],
            $coverage['organisation_rows'],
            $coverage['paid_with_country'],
            $coverage['paid_rows'],
            $coverage['intents_with_country'],
            $coverage['intents'],
        ));
    }

    /**
     * @param  list<string>  $days
     */
    private function warnUnfoldedDays(array $days): void
    {
        if ($days === []) {
            return;
        }

        $this->warn(sprintf(
            '%s not folded yet, so %s step columns read as zero rather than as missing: %s.',
            count($days) === 1 ? '1 day of the window is' : count($days).' days of the window are',
            count($days) === 1 ? 'its' : 'their',
            implode(', ', $days),
        ));
    }

    /**
     * Every day of the window the daily fold has not finished, so a missed nightly run is named
     * rather than read as a day without activity. The completion marker is the `''` row of the
     * active-country aggregate, the same marker the dashboard reads; days before the aggregate's
     * own first day can carry no marker and are not reported
     * (`reports/geo-paid-teacher-tier-20261024/2026-11-01-code-review.md` CR-01, CR-02).
     *
     * @return list<string>
     */
    private function unfoldedDays(Carbon $from, Carbon $to): array
    {
        $since = $this->analytics->userCountrySince();

        // No per-user country row yet means the aggregate has never had a day to fold, so no day
        // of the window is late (`2026-11-01-code-review-02.md` CR-12).
        if ($since === null) {
            return [];
        }

        $start = Carbon::parse($since->toDateString())->startOfDay();
        $first = $start->greaterThan($from) ? $start : $from->copy();

        $folded = DB::table('daily_active_country_stats')
            ->where('country_code', self::UNKNOWN_COUNTRY)
            ->whereNotNull('completed_at')
            ->whereBetween('stat_date', [$first, $to->copy()->endOfDay()])
            ->pluck('stat_date')
            ->map(fn (mixed $date): string => Carbon::parse((string) $date)->toDateString())
            ->all();

        $missing = [];

        for ($day = $first->copy(); $day->lessThanOrEqualTo($to); $day->addDay()) {
            if (! in_array($day->toDateString(), $folded, true)) {
                $missing[] = $day->toDateString();
            }
        }

        return $missing;
    }
}
