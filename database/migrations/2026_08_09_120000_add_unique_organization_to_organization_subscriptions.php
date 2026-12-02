<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `OrganizationLicenceService::createPending()` documents one licence row per
     * organization and enforces it by reading the latest row, with no lock and no
     * key. Two concurrent first-time checkouts therefore create two rows; the second
     * `activate()` raises 1062 on `org_subs_active_org_unique` inside
     * `confirmPaid()`, which rolls the captured payment back into a retry loop the
     * provider can never clear. The invariant belongs in the schema.
     *
     * `org_subs_active_org_unique` stays: it guards the access-granting mirror, which
     * is a different column and a different question.
     */
    public function up(): void
    {
        if (! Schema::hasTable('organization_subscriptions')) {
            return;
        }

        if (Schema::hasIndex('organization_subscriptions', 'org_subs_org_unique')) {
            return;
        }

        $this->assertNoDuplicates();

        Schema::table('organization_subscriptions', function (Blueprint $table): void {
            $table->unique('organization_id', 'org_subs_org_unique');
        });
    }

    /**
     * A duplicate raises 1062 from inside the ALTER, which aborts this migration and
     * every later one in the batch while `down()` refuses to unwind it. The same
     * condition read first names the organizations the owner has to resolve, instead
     * of leaving a half-applied batch and a driver error to interpret.
     */
    private function assertNoDuplicates(): void
    {
        $duplicates = DB::table('organization_subscriptions')
            ->select('organization_id')
            ->groupBy('organization_id')
            ->havingRaw('count(*) > 1')
            ->pluck('organization_id')
            ->all();

        if ($duplicates === []) {
            return;
        }

        throw new RuntimeException(
            'organization_subscriptions holds more than one licence for organization id(s): '
            .implode(', ', array_map('strval', $duplicates))
            .'. Resolve them forward before applying this migration; run `php artisan organizations:check-schema-readiness` for the detail.'
        );
    }

    public function down(): void
    {
        throw new RuntimeException('The organization licence uniqueness migration is forward-only and cannot be rolled back.');
    }
};
