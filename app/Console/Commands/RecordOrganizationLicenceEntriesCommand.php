<?php

namespace App\Console\Commands;

use App\Enums\OrganizationSubscriptionStatus;
use App\Models\OrganizationLicenceEntry;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Services\Organizations\OrganizationLicenceLedger;
use App\Services\Organizations\SeatCapacityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecordOrganizationLicenceEntriesCommand extends Command
{
    protected $signature = 'organizations:record-licence-entries {--write : Write the rows that are shown}';

    protected $description = 'Show the row each running licence without one would get from its own columns; writes only with --write.';

    public function handle(OrganizationLicenceLedger $ledger, SeatCapacityService $capacity): int
    {
        $write = (bool) $this->option('write');
        $rows = [];
        $unattached = [];

        OrganizationSubscription::query()
            ->whereIn('status', OrganizationSubscriptionStatus::accessGrantingValues())
            ->where('current_period_ends_at', '>', now())
            ->lazyById(100)
            ->each(function (OrganizationSubscription $licence) use ($ledger, $capacity, $write, &$rows, &$unattached): void {
                $entry = $write
                    ? DB::transaction(fn (): ?OrganizationLicenceEntry => $this->write($ledger, $capacity, $licence), 3)
                    : $ledger->unwritten($licence);

                if ($entry === null) {
                    return;
                }

                $payment = $write ? $entry->payment : $ledger->paymentOfGrant($licence, $entry);
                $left = $ledger->paymentsWithoutRow($licence)->reject(fn (Payment $other): bool => $other->is($payment));

                if ($left->isNotEmpty()) {
                    $unattached[] = sprintf(
                        'Licence %d: payment %s not attached, %s. Look at it by hand.',
                        $licence->getKey(),
                        $left->pluck('id')->implode(', '),
                        match (true) {
                            $entry->granted_by_admin_id === null => 'the licence was not given by our staff',
                            $left->count() > 1 => 'there is more than one',
                            default => 'the sum is above the price of the row or the licence had rows before',
                        },
                    );
                }

                $rows[] = [
                    (string) $licence->getKey(),
                    (string) $licence->organization_id,
                    $entry->granted_by_admin_id === null ? 'no' : 'yes',
                    (string) $entry->seats,
                    (string) $entry->months,
                    (string) $entry->starts_at?->format('Y-m-d H:i:s'),
                    (string) $entry->ends_at?->format('Y-m-d H:i:s'),
                    $payment === null ? '-' : (string) $payment->getKey(),
                ];
            });

        $this->table(['licence', 'organization', 'grant', 'seats', 'months', 'starts_at', 'ends_at', 'payment'], $rows);

        foreach ($unattached as $line) {
            $this->warn($line);
        }

        $this->info(sprintf('%s=%d', $write ? 'written' : 'would_write', count($rows)));

        if (! $write && $rows !== []) {
            $this->line('Nothing was written. Run again with --write to write these rows.');
        }

        return self::SUCCESS;
    }

    private function write(OrganizationLicenceLedger $ledger, SeatCapacityService $capacity, OrganizationSubscription $licence): ?OrganizationLicenceEntry
    {
        [, $locked] = $capacity->lockSchoolAndLicence((int) $licence->organization_id);

        return $locked instanceof OrganizationSubscription ? $ledger->adopt($ledger->hold($locked)) : null;
    }
}
