<?php

namespace App\Console\Commands;

use App\Enums\OrganizationSubscriptionStatus;
use App\Models\OrganizationLicenceEntry;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Services\Organizations\OrganizationLicenceLedger;
use App\Services\Organizations\SeatCapacityService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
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
        $beside = [];

        OrganizationSubscription::query()
            ->with('plan')
            ->whereIn('status', OrganizationSubscriptionStatus::accessGrantingValues())
            ->where('current_period_ends_at', '>', now())
            ->lazyById(100)
            ->each(function (OrganizationSubscription $licence) use ($ledger, $capacity, $write, &$rows, &$unattached, &$beside): void {
                [$entry, $payment, $left, $unrecorded] = $write
                    ? DB::transaction(fn (): array => $this->write($ledger, $capacity, $licence), 3)
                    : $this->examine($ledger, $licence);

                if ($unrecorded->isNotEmpty()) {
                    $beside[] = sprintf(
                        'Licence %d: payment %s is paid and has no row, %s. Look at it by hand.',
                        $licence->getKey(),
                        $unrecorded->pluck('id')->implode(', '),
                        match (true) {
                            $entry === null => 'the rows of the licence are written without it',
                            $left->isNotEmpty() => 'nor has the licence',
                            $write => 'the row of the licence was written without it',
                            default => 'the row of the licence would be written without it',
                        },
                    );
                }

                if ($entry === null) {
                    return;
                }

                if ($left->isNotEmpty()) {
                    $unattached[] = sprintf(
                        'Licence %d: payment %s not attached, %s. %s for it. Look at it by hand.',
                        $licence->getKey(),
                        $left->pluck('id')->implode(', '),
                        match (true) {
                            $entry->granted_by_admin_id === null => 'the licence was not given by our staff',
                            $left->count() > 1 => 'there is more than one',
                            default => 'the sum is above the price of the row or the licence had rows before',
                        },
                        $write ? 'Nothing was written' : 'Nothing would be written',
                    );

                    return;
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

        foreach ([...$unattached, ...$beside] as $line) {
            $this->warn($line);
        }

        $this->info(sprintf('%s=%d', $write ? 'written' : 'would_write', count($rows)));

        if (! $write && $rows !== []) {
            $this->line('Nothing was written. Run again with --write to write these rows.');
        }

        return $unattached === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array{0: OrganizationLicenceEntry|null, 1: Payment|null, 2: Collection<int, Payment>, 3: Collection<int, Payment>}
     */
    private function write(OrganizationLicenceLedger $ledger, SeatCapacityService $capacity, OrganizationSubscription $licence): array
    {
        [, $locked] = $capacity->lockSchoolAndLicence((int) $licence->organization_id);

        if (! $locked instanceof OrganizationSubscription) {
            return [null, null, collect(), collect()];
        }

        $found = $this->examine($ledger, $ledger->hold($locked));

        if ($found[0] !== null && $found[2]->isEmpty()) {
            $ledger->adopt($locked);
        }

        return $found;
    }

    /**
     * @return array{0: OrganizationLicenceEntry|null, 1: Payment|null, 2: Collection<int, Payment>, 3: Collection<int, Payment>}
     */
    private function examine(OrganizationLicenceLedger $ledger, OrganizationSubscription $licence): array
    {
        $entry = $ledger->unwritten($licence);
        $paid = $ledger->paidWithoutRow($licence);

        if ($entry === null) {
            return [null, null, collect(), $paid];
        }

        $payment = $ledger->paymentOfGrant($licence, $entry);
        $left = $ledger->paymentsWithoutRow($licence)->reject(fn (Payment $other): bool => $other->is($payment));
        $named = $left->pluck('id')->push($payment?->getKey());

        return [$entry, $payment, $left, $paid->reject(fn (Payment $other): bool => $named->contains($other->getKey()))];
    }
}
