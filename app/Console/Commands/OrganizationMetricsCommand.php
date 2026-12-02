<?php

namespace App\Console\Commands;

use App\Services\Organizations\OrganizationMetricsService;
use App\Support\OrganizationSupport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class OrganizationMetricsCommand extends Command
{
    protected $signature = 'organizations:metrics {--per-organization : Also print the per-organization breakdown}';

    protected $description = 'Report seat activation, stale invites, expiring licences, invoice DSO and teacher MAU.';

    public function handle(OrganizationMetricsService $metrics): int
    {
        if (! OrganizationSupport::isEnabled()) {
            $this->info('Organizations are disabled; nothing to report.');

            return self::SUCCESS;
        }

        $platform = $metrics->platform();

        $this->table(
            ['metric', 'value'],
            collect($platform)->map(fn (mixed $value, string $key): array => [$key, (string) $value])->values()->all(),
        );

        Log::info('organization.metrics', $platform);

        if ($this->option('per-organization')) {
            $rows = $metrics->perOrganization();

            $this->table(
                ['organization_id', 'seats_paid', 'seats_used', 'activation_rate', 'stale_invites', 'teacher_mau', 'invoices_outstanding'],
                array_map(static fn (array $row): array => [
                    $row['organization_id'],
                    $row['seats_paid'],
                    $row['seats_used'],
                    $row['seat_activation_rate'],
                    $row['invites_pending_stale'],
                    $row['teacher_mau'],
                    $row['invoices_outstanding'],
                ], $rows),
            );
        }

        return self::SUCCESS;
    }
}
