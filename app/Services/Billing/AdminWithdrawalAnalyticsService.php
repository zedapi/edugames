<?php

namespace App\Services\Billing;

use App\Models\Payment;
use App\Models\Withdrawal;
use App\Support\DateLocale;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AdminWithdrawalAnalyticsService
{
    public function overview(): array
    {
        $captured = Payment::query()
            ->capturedForWithdrawalBalance()
            ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(COALESCE(net_minor, 0)), 0) as total_amount_minor')
            ->first();

        $refunded = Payment::query()
            ->refundedForWithdrawalBalance()
            ->withSettledRefunds()
            ->selectRaw('COUNT(*) as total_count, COALESCE(SUM('.Payment::fullRefundCostSql().'), 0) as total_amount_minor')
            ->first();

        $withdrawn = Withdrawal::query()
            ->where('status', Withdrawal::STATUS_PAID)
            ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(amount_minor), 0) as total_amount_minor')
            ->first();

        $reserved = Withdrawal::query()
            ->whereIn('status', [Withdrawal::STATUS_PENDING, Withdrawal::STATUS_PROCESSING])
            ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(amount_minor), 0) as total_amount_minor')
            ->first();

        $revenueCount = max(0, (int) ($captured->total_count ?? 0) - (int) ($refunded->total_count ?? 0));
        $revenueAmountMinor = max(0, (int) ($captured->total_amount_minor ?? 0) - (int) ($refunded->total_amount_minor ?? 0) - Payment::settledPartialRefundCostMinor());
        $withdrawnAmountMinor = (int) ($withdrawn->total_amount_minor ?? 0);
        $reservedAmountMinor = (int) ($reserved->total_amount_minor ?? 0);
        $currentAmountMinor = max(0, $revenueAmountMinor - $withdrawnAmountMinor);

        return [
            'revenue_count' => $revenueCount,
            'revenue_amount' => Money::major($revenueAmountMinor),
            'withdrawn_count' => (int) ($withdrawn->total_count ?? 0),
            'withdrawn_amount' => Money::major($withdrawnAmountMinor),
            'reserved_count' => (int) ($reserved->total_count ?? 0),
            'reserved_amount' => Money::major($reservedAmountMinor),
            'current_amount' => Money::major($currentAmountMinor),
            'available_amount' => Money::major(max(0, $currentAmountMinor - $reservedAmountMinor)),
        ];
    }

    public function timeline(string $range): array
    {
        [$bucket, $start, $end] = $this->timelineRange($range);
        $bucketExpression = $this->bucketExpression($bucket);

        $rows = Withdrawal::query()
            ->whereBetween('created_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
            ->selectRaw("
                {$bucketExpression} as bucket,
                COALESCE(SUM(CASE WHEN status = ? THEN amount_minor ELSE 0 END), 0) as paid_amount_minor,
                COALESCE(SUM(CASE WHEN status IN (?, ?) THEN amount_minor ELSE 0 END), 0) as reserved_amount_minor
            ", [
                Withdrawal::STATUS_PAID,
                Withdrawal::STATUS_PENDING,
                Withdrawal::STATUS_PROCESSING,
            ])
            ->groupBy('bucket')
            ->orderBy('bucket')
            ->get()
            ->keyBy('bucket');

        $labels = [];
        $paidAmounts = [];
        $reservedAmounts = [];

        foreach ($this->timelineBuckets($bucket, $start, $end) as $cursor) {
            $key = $bucket === 'month'
                ? $cursor->format('Y-m')
                : $cursor->format('Y-m-d');
            $row = $rows->get($key);

            $labels[] = $bucket === 'month'
                ? $cursor->locale(DateLocale::carbon())->translatedFormat('M Y')
                : $cursor->locale(DateLocale::carbon())->translatedFormat('d M');
            $paidAmounts[] = (float) Money::major((int) ($row->paid_amount_minor ?? 0));
            $reservedAmounts[] = (float) Money::major((int) ($row->reserved_amount_minor ?? 0));
        }

        return [
            'labels' => $labels,
            'paid_amounts' => $paidAmounts,
            'reserved_amounts' => $reservedAmounts,
        ];
    }

    public function formatMoney(float|int|string|null $amount, string $currency = 'UZS'): string
    {
        return Money::nonBreaking(Money::format((int) round(Money::toMinor($amount) / 100) * 100, $currency));
    }

    private function timelineRange(string $range): array
    {
        $now = now();
        $firstCreatedAt = Withdrawal::query()
            ->whereNotNull('created_at')
            ->min('created_at');

        return match ($range) {
            '90d' => ['month', $now->copy()->startOfMonth()->subMonths(2), $now->copy()->startOfMonth()],
            '365d' => ['month', $now->copy()->startOfMonth()->subMonths(11), $now->copy()->startOfMonth()],
            'all' => [
                'month',
                $firstCreatedAt
                    ? Carbon::parse($firstCreatedAt)->startOfMonth()
                    : $now->copy()->startOfMonth()->subMonths(5),
                $now->copy()->startOfMonth(),
            ],
            default => ['day', $now->copy()->subDays(29), $now->copy()],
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
