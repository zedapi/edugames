<?php

namespace App\Services\Organizations;

use Illuminate\Support\Facades\DB;

/**
 * Failed writes of a held payment's review row, counted outside the audit log so that the
 * limit and the single alert stand while the log cannot be written.
 */
class LicenceRecoveryCounter
{
    private const TABLE = 'organization_licence_recoveries';

    /**
     * @param  list<int>  $paymentIds
     * @return array<int, array{attempts: int, alerted: bool}>
     */
    public function states(array $paymentIds): array
    {
        return DB::table(self::TABLE)
            ->whereIn('payment_id', $paymentIds)
            ->get(['payment_id', 'attempts', 'alerted_at'])
            ->mapWithKeys(fn (object $row): array => [(int) $row->payment_id => [
                'attempts' => (int) $row->attempts,
                'alerted' => $row->alerted_at !== null,
            ]])
            ->all();
    }

    public function countFailure(int $paymentId): void
    {
        $now = now();

        DB::table(self::TABLE)->upsert(
            [['payment_id' => $paymentId, 'attempts' => 1, 'created_at' => $now, 'updated_at' => $now]],
            ['payment_id'],
            ['attempts' => DB::raw(self::TABLE.'.attempts + 1'), 'updated_at' => $now],
        );
    }

    /**
     * True for the one caller that is to raise the alert of a payment past the limit.
     */
    public function claimAlert(int $paymentId, int $limit): bool
    {
        return DB::table(self::TABLE)
            ->where('payment_id', $paymentId)
            ->where('attempts', '>=', $limit)
            ->whereNull('alerted_at')
            ->update(['alerted_at' => now(), 'updated_at' => now()]) === 1;
    }

    public function releaseAlert(int $paymentId): void
    {
        DB::table(self::TABLE)->where('payment_id', $paymentId)->update(['alerted_at' => null, 'updated_at' => now()]);
    }
}
