<?php

namespace App\Console\Commands;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Services\Billing\PaymentSettlementCalculator;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class BackfillPaymentSettlementCommand extends Command
{
    protected $signature = 'billing:backfill-settlement
        {--apply : Write the settlement columns (without this flag the command only reports)}
        {--chunk=500 : Payments read per pass}';

    protected $description = 'Split captured payments that predate the settlement columns into gross, tax, provider fee and net. Reports by default; idempotent.';

    public function handle(PaymentSettlementCalculator $calculator): int
    {
        $apply = (bool) $this->option('apply');
        $chunk = max(1, min(2000, (int) $this->option('chunk')));
        $rows = [];
        $written = 0;

        Payment::query()
            ->withTrashed()
            ->where(fn ($query) => $query->whereNull('settlement')->orWhereNull('net_minor'))
            ->whereIn('status', [PaymentStatus::Paid->value, PaymentStatus::Refunded->value])
            ->with(['provider', 'intent'])
            ->chunkById($chunk, function (Collection $payments) use ($calculator, $apply, &$rows, &$written): void {
                foreach ($payments as $payment) {
                    $settled = $calculator->settlePayment($payment);
                    $code = (string) $payment->provider?->code;
                    $source = (string) $settled['settlement']['source'];
                    $key = $code.'|'.$source;

                    $rows[$key] ??= ['provider' => $code, 'source' => $source, 'count' => 0, 'gross' => 0, 'tax' => 0, 'fee' => 0, 'net' => 0];
                    $rows[$key]['count']++;
                    $rows[$key]['gross'] += (int) ($settled['gross_minor'] ?? 0);
                    $rows[$key]['tax'] += (int) ($settled['tax_minor'] ?? 0);
                    $rows[$key]['fee'] += (int) ($settled['fee_minor'] ?? 0);
                    $rows[$key]['net'] += (int) ($settled['net_minor'] ?? 0);

                    if ($apply) {
                        $payment->timestamps = false;
                        $payment->forceFill($settled)->saveQuietly();
                        $written++;
                    }
                }
            });

        $this->table(
            ['provider', 'source', 'payments', 'gross', 'tax', 'fee', 'net'],
            collect($rows)->sortKeys()->map(fn (array $row): array => [
                $row['provider'],
                $row['source'],
                $row['count'],
                number_format(intdiv($row['gross'], 100), 0, '.', ' '),
                number_format(intdiv($row['tax'], 100), 0, '.', ' '),
                number_format(intdiv($row['fee'], 100), 0, '.', ' '),
                number_format(intdiv($row['net'], 100), 0, '.', ' '),
            ])->values()->all(),
        );

        $this->info($apply ? "Written: {$written}" : 'Report only; pass --apply to write.');

        return self::SUCCESS;
    }
}
