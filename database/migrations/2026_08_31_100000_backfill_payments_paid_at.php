<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHUNK = 500;

    public function up(): void
    {
        if (! Schema::hasColumn('payments', 'paid_at')) {
            return;
        }

        $lastId = 0;

        while (true) {
            $ids = DB::table('payments')
                ->whereIn('status', ['paid', 'refunded'])
                ->whereNull('paid_at')
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit(self::CHUNK)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            if ($ids === []) {
                break;
            }

            $lastId = (int) max($ids);

            foreach ($this->resolvePaidAt($ids) as $paymentId => $paidAt) {
                DB::table('payments')
                    ->where('id', $paymentId)
                    ->whereNull('paid_at')
                    ->update(['paid_at' => $paidAt]);
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The payments paid_at backfill is forward-only and cannot be rolled back.');
    }

    /**
     * @param  list<int>  $paymentIds
     * @return array<int, string>
     */
    private function resolvePaidAt(array $paymentIds): array
    {
        $payments = DB::table('payments')
            ->whereIn('id', $paymentIds)
            ->get(['id', 'payment_intent_id', 'created_at']);

        $chargedAt = [];
        $chargeRows = DB::table('payment_transactions')
            ->whereIn('payment_id', $paymentIds)
            ->where('type', 'charge')
            ->where('status', 'paid')
            ->groupBy('payment_id')
            ->select('payment_id', DB::raw('MIN(created_at) as charged_at'))
            ->get();

        foreach ($chargeRows as $row) {
            if ($row->charged_at !== null) {
                $chargedAt[(int) $row->payment_id] = (string) $row->charged_at;
            }
        }

        $intentIds = [];
        foreach ($payments as $payment) {
            if ($payment->payment_intent_id !== null) {
                $intentIds[] = (int) $payment->payment_intent_id;
            }
        }

        $confirmedAt = [];
        if ($intentIds !== []) {
            $intentRows = DB::table('payment_intents')
                ->whereIn('id', array_values(array_unique($intentIds)))
                ->whereNotNull('confirmed_at')
                ->get(['id', 'confirmed_at']);

            foreach ($intentRows as $row) {
                $confirmedAt[(int) $row->id] = (string) $row->confirmed_at;
            }
        }

        $resolved = [];

        foreach ($payments as $payment) {
            $intentId = $payment->payment_intent_id === null ? null : (int) $payment->payment_intent_id;

            // `updated_at` moves on every later write, so it would date an aged payment by the
            // last unrelated save and reopen a refund window that closed long ago.
            $value = $chargedAt[(int) $payment->id]
                ?? ($intentId === null ? null : ($confirmedAt[$intentId] ?? null))
                ?? $payment->created_at;

            if ($value === null) {
                continue;
            }

            $resolved[(int) $payment->id] = (string) $value;
        }

        return $resolved;
    }
};
