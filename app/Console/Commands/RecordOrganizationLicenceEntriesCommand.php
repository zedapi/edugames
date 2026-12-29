<?php

namespace App\Console\Commands;

use App\Enums\OrganizationSubscriptionStatus;
use App\Models\OrganizationLicenceEntry;
use App\Models\OrganizationSubscription;
use App\Services\Organizations\OrganizationLicenceLedger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecordOrganizationLicenceEntriesCommand extends Command
{
    protected $signature = 'organizations:record-licence-entries {--write : Write the rows that are shown}';

    protected $description = 'Show the row each running licence without one would get from its own columns; writes only with --write.';

    public function handle(OrganizationLicenceLedger $ledger): int
    {
        $write = (bool) $this->option('write');
        $rows = [];

        OrganizationSubscription::query()
            ->whereIn('status', OrganizationSubscriptionStatus::accessGrantingValues())
            ->where('current_period_ends_at', '>', now())
            ->lazyById(100)
            ->each(function (OrganizationSubscription $licence) use ($ledger, $write, &$rows): void {
                $entry = $write
                    ? DB::transaction(fn (): ?OrganizationLicenceEntry => $ledger->adopt(
                        OrganizationSubscription::query()->whereKey($licence->getKey())->lockForUpdate()->firstOrFail(),
                    ))
                    : $ledger->applied($licence)->first(fn (OrganizationLicenceEntry $entry): bool => ! $entry->exists);

                if ($entry === null) {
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
                ];
            });

        $this->table(['licence', 'organization', 'grant', 'seats', 'months', 'starts_at', 'ends_at'], $rows);
        $this->info(sprintf('%s=%d', $write ? 'written' : 'would_write', count($rows)));

        if (! $write && $rows !== []) {
            $this->line('Nothing was written. Run again with --write to write these rows.');
        }

        return self::SUCCESS;
    }
}
