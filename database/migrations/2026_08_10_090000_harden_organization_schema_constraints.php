<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Corrective, additive and idempotent: closes the schema findings of
     * `reports/organization-team-plans/2026-08-09-db-review.md` (DB-02..DB-05, DB-08)
     * and `2026-08-09-security.md#SEC-07`. Written as a new migration rather than an
     * edit to the originals so an environment that already applied them converges too.
     * Nothing here drops a column or a row.
     */
    public function up(): void
    {
        // The three missing indexes apply everywhere. The rest converges an
        // environment that already applied the originals; a fresh apply gets the
        // corrected shape from the create migrations themselves, and SQLite supports
        // neither a CHECK added this way nor dropping a foreign key.
        $this->addMissingIndexes();

        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        $this->failClosedSeatDefault();
        $this->guardReminderClaimShape();
        $this->restrictLicenceReferences();
    }

    public function down(): void
    {
        throw new RuntimeException('The organization constraint hardening migration is forward-only and cannot be rolled back.');
    }

    /**
     * SEC-07: the column default contradicted the deliberate fail-closed
     * `SeatStatus::normalize()` fallback, so an insert that omitted it produced an
     * entitlement-granting seat `seats_used` had never counted.
     */
    private function failClosedSeatDefault(): void
    {
        if (! Schema::hasColumn('organization_members', 'seat_status')) {
            return;
        }

        Schema::table('organization_members', function (Blueprint $table): void {
            $table->string('seat_status', 28)->default('removed')->change();
        });
    }

    /**
     * DB-02: after the nullability change a row with both owner columns null is
     * accepted, and MySQL treats unique-index nulls as distinct, so neither claim
     * index guards it. Only the schema can express "exactly one of the two".
     */
    private function guardReminderClaimShape(): void
    {
        if (! Schema::hasTable('subscription_reminder_sends') || ! $this->supportsCheckConstraints()) {
            return;
        }

        if ($this->hasCheck('subscription_reminder_sends', 'reminder_sends_owner_chk')) {
            return;
        }

        DB::statement(
            'alter table `subscription_reminder_sends` add constraint `reminder_sends_owner_chk` '
            .'check ((`subscription_id` is null) <> (`organization_subscription_id` is null))'
        );
    }

    /**
     * DB-03/DB-04: the abuse claim and the two scheduled sweeps all filter on columns
     * no existing index leads with.
     */
    private function addMissingIndexes(): void
    {
        $indexes = [
            ['organization_audit_logs', ['organization_id', 'action', 'created_at'], 'org_audit_org_action_created_idx'],
            ['organization_invites', ['status', 'expires_at'], 'org_invites_status_expires_idx'],
            ['organization_invoices', ['status', 'due_at'], 'org_invoices_status_due_idx'],
        ];

        foreach ($indexes as [$table, $columns, $name]) {
            if (! Schema::hasTable($table) || Schema::hasIndex($table, $name)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($columns, $name): void {
                $blueprint->index($columns, $name);
            });
        }
    }

    /**
     * DB-05/DB-08: `SET NULL` silently detaches a paid invoice from its licence, and
     * on the member row it recreates the very state the seat-mirror fix removed — a
     * cleared `subscription_id` mints a second mirror and a fresh usage bucket.
     */
    private function restrictLicenceReferences(): void
    {
        $foreignKeys = [
            ['organization_invoices', 'organization_subscription_id', 'org_invoices_sub_fk', 'organization_subscriptions'],
            ['organization_members', 'subscription_id', 'org_members_sub_fk', 'subscriptions'],
        ];

        foreach ($foreignKeys as [$table, $column, $name, $parent]) {
            if (! Schema::hasTable($table) || $this->deleteRule($name) !== 'SET NULL') {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($column, $name, $parent): void {
                $blueprint->dropForeign($name);
                $blueprint->foreign($column, $name)->references('id')->on($parent)->restrictOnDelete();
            });
        }
    }

    private function hasCheck(string $table, string $name): bool
    {
        return DB::selectOne(
            'select 1 from information_schema.TABLE_CONSTRAINTS where CONSTRAINT_SCHEMA = database() '
            .'and TABLE_NAME = ? and CONSTRAINT_NAME = ? and CONSTRAINT_TYPE = ?',
            [$table, $name, 'CHECK']
        ) !== null;
    }

    private function deleteRule(string $name): ?string
    {
        $row = DB::selectOne(
            'select DELETE_RULE from information_schema.REFERENTIAL_CONSTRAINTS '
            .'where CONSTRAINT_SCHEMA = database() and CONSTRAINT_NAME = ?',
            [$name]
        );

        return $row?->DELETE_RULE;
    }

    private function supportsCheckConstraints(): bool
    {
        return version_compare((string) DB::selectOne('select version() as v')->v, '8.0.16', '>=');
    }
};
