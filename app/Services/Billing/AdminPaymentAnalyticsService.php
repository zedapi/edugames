<?php

namespace App\Services\Billing;

use App\Models\Payment;
use App\Support\DateLocale;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class AdminPaymentAnalyticsService
{
    /**
     * Monthly all-time series are clamped to this many buckets so a long
     * history can never render an unbounded chart payload.
     */
    public const ALL_TIME_MAX_MONTHS = 60;

    /**
     * The canonical period allowlist. Keys are the only accepted range inputs.
     *
     * @return array<int, string>
     */
    public static function periods(): array
    {
        return ['7d', '30d', '90d', '180d', '270d', '365d', 'all'];
    }

    public static function isPeriod(string $range): bool
    {
        return in_array($range, self::periods(), true);
    }

    public function overview(Builder $query, ?string $currency = null): array
    {
        $retained = Payment::retainedAmountSql();
        $breakdown = $this->settlementBreakdownSql();

        $paid = $this->eligible($query, $currency)
            ->withSettledRefunds()
            ->where('status', 'paid')
            ->selectRaw("COUNT(*) as total_count, COALESCE(AVG({$retained}), 0) as average_amount_minor, {$breakdown}")
            ->first();

        $paidThisMonth = $this->eligible($query, $currency)
            ->withSettledRefunds()
            ->where('status', 'paid')
            ->where('created_at', '>=', now()->startOfMonth())
            ->selectRaw("COUNT(*) as total_count, {$breakdown}")
            ->first();

        $pending = $this->eligible($query, $currency)
            ->where('status', 'pending')
            ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(amount_minor), 0) as total_amount_minor')
            ->first();
        $refundReview = app(BillingInvariantMonitor::class)->snapshot();

        return [
            'paid_count' => (int) ($paid->total_count ?? 0),
            'paid_amount' => Money::major((int) ($paid->total_amount_minor ?? 0)),
            'average_paid_amount' => Money::major((int) round((float) ($paid->average_amount_minor ?? 0))),
            'net_amount' => Money::major((int) ($paid->net_amount_minor ?? 0)),
            'fee_amount' => Money::major((int) ($paid->fee_amount_minor ?? 0)),
            'tax_amount' => Money::major((int) ($paid->tax_amount_minor ?? 0)),
            'unsettled_amount' => Money::major((int) ($paid->unsettled_amount_minor ?? 0)),
            'month_paid_count' => (int) ($paidThisMonth->total_count ?? 0),
            'month_paid_amount' => Money::major((int) ($paidThisMonth->total_amount_minor ?? 0)),
            'month_net_amount' => Money::major((int) ($paidThisMonth->net_amount_minor ?? 0)),
            'pending_count' => (int) ($pending->total_count ?? 0),
            'pending_amount' => Money::major((int) ($pending->total_amount_minor ?? 0)),
            'refund_review_count' => (int) $refundReview['manual_review_refunds'],
            'refund_review_oldest_age_seconds' => (int) $refundReview['manual_review_oldest_age_seconds'],
            'currency' => $currency ?? $this->fallbackCurrency(),
        ];
    }

    /**
     * Paid-volume currencies present in the actor-visible eligible scope,
     * ordered by paid volume so the first entry is the primary currency.
     *
     * Codes are constrained to plain uppercase letters. Currency reaches chart
     * tooltips as a JavaScript literal, so anything else is dropped here rather
     * than being escaped at each call site.
     *
     * @return array<int, string>
     */
    public function currencies(Builder $query): array
    {
        return $this->eligible($query)
            ->withSettledRefunds()
            ->where('status', 'paid')
            ->selectRaw('UPPER(currency) as currency_code, COALESCE(SUM('.Payment::retainedAmountSql().'), 0) as total_amount_minor')
            ->groupBy('currency_code')
            ->orderByDesc('total_amount_minor')
            ->pluck('currency_code')
            ->filter(fn ($code): bool => self::isCurrencyCode((string) $code))
            ->values()
            ->all();
    }

    public function primaryCurrency(Builder $query): string
    {
        return $this->currencies($query)[0] ?? $this->fallbackCurrency();
    }

    public static function isCurrencyCode(string $code): bool
    {
        return preg_match('/^[A-Z]{3,8}$/', $code) === 1;
    }

    public function fallbackCurrency(): string
    {
        $configured = strtoupper(trim((string) config('edugames.billing.currency', 'UZS')));

        return self::isCurrencyCode($configured) ? $configured : 'UZS';
    }

    public function providers(Builder $query, ?string $currency = null): Collection
    {
        $paidOnly = fn (string $expression): string => "COALESCE(SUM(CASE WHEN payments.status = 'paid' THEN {$expression} ELSE 0 END), 0)";

        $rows = $this->eligible($query, $currency)
            ->leftJoin('payment_providers', 'payment_providers.id', '=', 'payments.provider_id')
            ->withSettledRefunds()
            ->selectRaw("
                COALESCE(payment_providers.code, 'unknown') as provider_code,
                COALESCE(payment_providers.name, '') as provider_name,
                SUM(CASE WHEN payments.status = 'paid' THEN 1 ELSE 0 END) as paid_count,
                {$paidOnly(Payment::grossRetainedSql())} as paid_amount_minor,
                {$paidOnly(Payment::netRetainedSql())} as net_amount_minor,
                {$paidOnly(Payment::feeRetainedSql())} as fee_amount_minor,
                {$paidOnly(Payment::taxRetainedSql())} as tax_amount_minor,
                {$paidOnly(Payment::unsettledGrossRetainedSql())} as unsettled_amount_minor,
                SUM(CASE WHEN payments.status = 'paid' AND payments.settlement LIKE '%\"source\":\"rate_unknown\"%' THEN 1 ELSE 0 END) as rate_unknown_count,
                SUM(CASE WHEN payments.status = 'pending' THEN 1 ELSE 0 END) as pending_count,
                COALESCE(SUM(CASE WHEN payments.status = 'pending' THEN payments.amount_minor ELSE 0 END), 0) as pending_amount_minor
            ")
            ->groupBy('payment_providers.code', 'payment_providers.name')
            ->get()
            ->keyBy('provider_code');

        $orderedCodes = collect(config('edugames.payments.providers_order', []))
            ->map(fn (mixed $code): string => strtolower(trim((string) $code)))
            ->filter()
            ->values();

        $codes = $orderedCodes
            ->merge($rows->keys())
            ->filter()
            ->unique()
            ->values();

        return $codes->map(function (string $code) use ($rows): array {
            $row = $rows->get($code);

            return [
                'code' => $code,
                'name' => $this->providerTitle($code, blank($row?->provider_name) ? null : (string) $row->provider_name),
                'paid_count' => (int) ($row->paid_count ?? 0),
                'paid_amount' => Money::major((int) ($row->paid_amount_minor ?? 0)),
                'net_amount' => Money::major((int) ($row->net_amount_minor ?? 0)),
                'fee_amount' => Money::major((int) ($row->fee_amount_minor ?? 0)),
                'tax_amount' => Money::major((int) ($row->tax_amount_minor ?? 0)),
                'unsettled_amount' => Money::major((int) ($row->unsettled_amount_minor ?? 0)),
                'fee_unknown' => (int) ($row->rate_unknown_count ?? 0) > 0,
                'pending_count' => (int) ($row->pending_count ?? 0),
                'pending_amount' => Money::major((int) ($row->pending_amount_minor ?? 0)),
            ];
        });
    }

    private function settlementBreakdownSql(): string
    {
        return 'COALESCE(SUM('.Payment::grossRetainedSql().'), 0) as total_amount_minor, '
            .'COALESCE(SUM('.Payment::netRetainedSql().'), 0) as net_amount_minor, '
            .'COALESCE(SUM('.Payment::feeRetainedSql().'), 0) as fee_amount_minor, '
            .'COALESCE(SUM('.Payment::taxRetainedSql().'), 0) as tax_amount_minor, '
            .'COALESCE(SUM('.Payment::unsettledGrossRetainedSql().'), 0) as unsettled_amount_minor';
    }

    public function timeline(Builder $query, string $range, ?string $currency = null): array
    {
        if (! self::isPeriod($range)) {
            throw new InvalidArgumentException('Unsupported payment analytics period.');
        }

        [$bucket, $start, $end, $truncated] = $this->timelineRange($query, $range, $currency);
        $bucketExpression = $this->bucketExpression($bucket);

        // A month bucket ends on the last day of that month. timelineRange()
        // returns the first of the current month for month ranges, so closing on
        // endOfDay() dropped every payment made since the 1st from the 3, 6, 9
        // and 12-month charts and from all-time.
        $rows = $this->eligible($query, $currency)
            ->withSettledRefunds()
            ->where('status', 'paid')
            ->whereBetween('created_at', [
                $start->copy()->startOfDay(),
                $bucket === 'month' ? $end->copy()->endOfMonth() : $end->copy()->endOfDay(),
            ])
            ->selectRaw("{$bucketExpression} as bucket, COUNT(*) as total_count, COALESCE(SUM(".Payment::retainedAmountSql().'), 0) as total_amount_minor')
            ->groupBy('bucket')
            ->orderBy('bucket')
            ->get()
            ->keyBy('bucket');

        $labels = [];
        $amounts = [];
        $counts = [];
        $peakAmount = 0.0;
        $peakLabel = null;

        foreach ($this->timelineBuckets($bucket, $start, $end) as $cursor) {
            $key = $bucket === 'month'
                ? $cursor->format('Y-m')
                : $cursor->format('Y-m-d');
            $row = $rows->get($key);
            $amount = Money::major((int) ($row->total_amount_minor ?? 0));
            $count = (int) ($row->total_count ?? 0);
            $label = $bucket === 'month'
                ? $cursor->locale(DateLocale::carbon())->translatedFormat('M Y')
                : $cursor->locale(DateLocale::carbon())->translatedFormat('d M');

            $labels[] = $label;
            $amounts[] = $amount;
            $counts[] = $count;

            if ($amount >= $peakAmount) {
                $peakAmount = $amount;
                $peakLabel = $label;
            }
        }

        $totalAmount = array_sum($amounts);
        $totalCount = array_sum($counts);

        return [
            'labels' => $labels,
            'amounts' => $amounts,
            'counts' => $counts,
            'total_amount' => $totalAmount,
            'total_count' => $totalCount,
            'average_amount' => $totalCount > 0 ? round($totalAmount / $totalCount, 2) : 0.0,
            'peak_amount' => $peakAmount,
            'peak_label' => $peakLabel,
            'bucket' => $bucket,
            'truncated' => $truncated,
            'currency' => $currency ?? $this->fallbackCurrency(),
        ];
    }

    public function providerTitle(string $code, ?string $fallback = null): string
    {
        $translation = __('billing.providers.'.$code.'.title');

        if ($translation !== 'billing.providers.'.$code.'.title') {
            return $translation;
        }

        if (filled($fallback)) {
            return trim((string) $fallback);
        }

        return Str::of($code)->replace('_', ' ')->title()->toString();
    }

    public function formatMoney(float|int|string|null $amount, string $currency = 'UZS'): string
    {
        return Money::nonBreaking(number_format((float) $amount, 0, '.', ' ').' '.strtoupper(trim($currency)));
    }

    /**
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    private function baseQuery(Builder $query): Builder
    {
        $clone = clone $query;
        $clone->reorder();

        return $clone;
    }

    /**
     * The canonical revenue scope: actor-visible, non-deleted (via the model's
     * soft-delete scope), non-synthetic, and optionally pinned to one currency.
     *
     * Synthetic exclusion reuses Payment::scopeWithdrawalBalanceEligible() so
     * revenue and withdrawal balances can never drift apart. Amounts across
     * currencies are never summed; pass an explicit currency for money figures.
     *
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    private function eligible(Builder $query, ?string $currency = null): Builder
    {
        $clone = $this->baseQuery($query)->withdrawalBalanceEligible();

        if ($currency !== null) {
            $clone->where('payments.currency', strtoupper(trim($currency)));
        }

        return $clone;
    }

    /**
     * @return array{0:string,1:Carbon,2:Carbon,3:bool}
     */
    private function timelineRange(Builder $query, string $range, ?string $currency = null): array
    {
        $now = now();
        $currentMonth = $now->copy()->startOfMonth();

        if ($range === 'all') {
            $firstPaidAt = $this->eligible($query, $currency)
                ->where('status', 'paid')
                ->whereNotNull('created_at')
                ->min('created_at');

            $start = $firstPaidAt
                ? Carbon::parse($firstPaidAt)->startOfMonth()
                : $currentMonth->copy()->subMonths(5);
            $earliestAllowed = $currentMonth->copy()->subMonths(self::ALL_TIME_MAX_MONTHS - 1);
            $truncated = $start->lt($earliestAllowed);

            return ['month', $truncated ? $earliestAllowed : $start, $currentMonth->copy(), $truncated];
        }

        // An unlisted range must fail loudly here too, not only in timeline():
        // a match with no default raises UnhandledMatchError, which reads as a
        // crash rather than as the rejected input it actually is.
        return match ($range) {
            '7d' => ['day', $now->copy()->subDays(6), $now->copy(), false],
            '30d' => ['day', $now->copy()->subDays(29), $now->copy(), false],
            '90d' => ['month', $currentMonth->copy()->subMonths(2), $currentMonth->copy(), false],
            '180d' => ['month', $currentMonth->copy()->subMonths(5), $currentMonth->copy(), false],
            '270d' => ['month', $currentMonth->copy()->subMonths(8), $currentMonth->copy(), false],
            '365d' => ['month', $currentMonth->copy()->subMonths(11), $currentMonth->copy(), false],
            default => throw new InvalidArgumentException('Unsupported payment analytics period.'),
        };
    }

    private function timelineBuckets(string $bucket, Carbon $start, Carbon $end): Collection
    {
        $points = collect();
        $cursor = $bucket === 'month'
            ? $start->copy()->startOfMonth()
            : $start->copy()->startOfDay();
        $limit = $bucket === 'month'
            ? $end->copy()->startOfMonth()
            : $end->copy()->startOfDay();

        while ($cursor->lte($limit)) {
            $points->push($cursor->copy());
            $cursor = $bucket === 'month'
                ? $cursor->addMonth()
                : $cursor->addDay();
        }

        return $points;
    }

    private function bucketExpression(string $bucket): string
    {
        $driver = DB::connection()->getDriverName();

        return match ($bucket) {
            'month' => match ($driver) {
                'sqlite' => "strftime('%Y-%m', created_at)",
                'pgsql' => "to_char(date_trunc('month', created_at), 'YYYY-MM')",
                default => "DATE_FORMAT(created_at, '%Y-%m')",
            },
            default => match ($driver) {
                'sqlite' => "strftime('%Y-%m-%d', created_at)",
                'pgsql' => "to_char(date_trunc('day', created_at), 'YYYY-MM-DD')",
                default => 'DATE(created_at)',
            },
        };
    }
}
