<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only pre-deploy check for the organization migration batch. It issues `SELECT`
 * statements and nothing else: no agent and no deploy step may repair a database from
 * here. Its job is to name the conditions that would abort the batch mid-way — a
 * duplicate that raises 1062 on `org_subs_org_unique`, a row the reminder CHECK would
 * reject — and to report the volumes the foreign-key swap window is sized from.
 */
class OrganizationSchemaReadinessCommand extends Command
{
    protected $signature = 'organizations:check-schema-readiness';

    protected $description = 'Read-only pre-deploy check for the organization migration batch: blocking data conditions and table volumes.';

    public function handle(): int
    {
        $blocking = 0;

        $blocking += $this->reportDuplicateLicences();
        $blocking += $this->reportUnownedReminderClaims();

        $this->reportPendingBackfill();
        $this->reportVolumes();
        $this->reportPlatform();

        if ($blocking > 0) {
            $this->newLine();
            $this->error("{$blocking} blocking condition(s). Resolve them forward before running `php artisan migrate`; this command never writes.");

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('No blocking condition found. The batch must still complete before the application release.');

        return self::SUCCESS;
    }

    private function reportDuplicateLicences(): int
    {
        if (! Schema::hasTable('organization_subscriptions')) {
            $this->line('organization_subscriptions: table absent, nothing to check.');

            return 0;
        }

        $duplicates = DB::table('organization_subscriptions')
            ->select('organization_id', DB::raw('count(*) as licence_rows'))
            ->groupBy('organization_id')
            ->havingRaw('count(*) > 1')
            ->orderBy('organization_id')
            ->get();

        if ($duplicates->isEmpty()) {
            $this->line('org_subs_org_unique: no duplicate organization_id.');

            return 0;
        }

        $this->error('org_subs_org_unique would fail with 1062 — one licence row per organization is required:');
        $this->table(
            ['organization_id', 'licence_rows'],
            $duplicates->map(static fn (object $row): array => [
                (string) $row->organization_id,
                (string) $row->licence_rows,
            ])->all(),
        );

        return 1;
    }

    private function reportUnownedReminderClaims(): int
    {
        if (! Schema::hasTable('subscription_reminder_sends')
            || ! Schema::hasColumn('subscription_reminder_sends', 'organization_subscription_id')) {
            $this->line('subscription_reminder_sends: table or column absent, nothing to check.');

            return 0;
        }

        $unowned = DB::table('subscription_reminder_sends')
            ->whereNull('subscription_id')
            ->whereNull('organization_subscription_id')
            ->count();

        if ($unowned === 0) {
            $this->line('reminder_sends_owner_chk: no row with both owner columns null.');

            return 0;
        }

        $this->error("reminder_sends_owner_chk would fail validation: {$unowned} row(s) carry neither owner.");

        return 1;
    }

    private function reportPendingBackfill(): void
    {
        if (! Schema::hasColumn('organization_subscriptions', 'usage_period_starts_at')) {
            $this->line('usage_period_starts_at: column absent — the backfill migration has not run yet.');

            return;
        }

        $pending = DB::table('organization_subscriptions')
            ->whereNull('usage_period_starts_at')
            ->whereNotNull('current_period_starts_at')
            ->count();

        $this->line("usage_period_starts_at: {$pending} row(s) still awaiting the backfill.");
    }

    private function reportVolumes(): void
    {
        $tables = [
            'organization_subscriptions',
            'organization_members',
            'organization_invoices',
            'subscription_reminder_sends',
        ];

        $rows = [];

        foreach ($tables as $table) {
            $rows[] = [$table, Schema::hasTable($table) ? (string) DB::table($table)->count() : 'absent'];
        }

        $this->newLine();
        $this->table(['table', 'rows'], $rows);
    }

    private function reportPlatform(): void
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'mysql') {
            $this->line('driver: '.$connection->getDriverName().' — the MySQL-only convergences do not apply.');

            return;
        }

        $version = (string) (DB::selectOne('select version() as v')->v ?: 'unknown');
        $engines = DB::select(
            'select TABLE_NAME as table_name, ENGINE as engine from information_schema.TABLES '
            .'where TABLE_SCHEMA = database() and TABLE_NAME like ?',
            ['organization%']
        );

        $this->line("mysql version: {$version}");
        $this->table(
            ['table', 'engine'],
            array_map(static fn (object $row): array => [
                (string) $row->table_name,
                (string) ($row->engine ?? 'unknown'),
            ], $engines),
        );
    }
}
