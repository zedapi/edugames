<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Corrective, additive and idempotent: closes the schema findings of
     * `reports/full-audit/2026-09-04-db-review.md` (DB-01, DB-04, DB-05).
     * Nothing here drops a column, an index, or a row.
     */
    public function up(): void
    {
        $this->addPublicFeedIndex();

        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        $this->failClosedSubscriptionStatusDefault();
        $this->failClosedQuizVisibilityDefault();
    }

    public function down(): void
    {
        throw new RuntimeException('The full-audit schema hardening migration is forward-only and cannot be rolled back.');
    }

    /**
     * DB-01: the guest-reachable public materials feed filters on visibility and
     * deleted_at and sorts by created_at, but every saved_items index leads with
     * user_id or uuid, so both the page fetch and the paginator count scan the
     * whole table. item_type is deliberately absent: ahead of created_at it would
     * break the untyped feed's ordered scan.
     */
    private function addPublicFeedIndex(): void
    {
        if (! Schema::hasTable('saved_items')
            || Schema::hasIndex('saved_items', 'saved_items_public_feed_idx')) {
            return;
        }

        Schema::table('saved_items', function (Blueprint $table): void {
            $table->index(['visibility', 'deleted_at', 'created_at', 'id'], 'saved_items_public_feed_idx');
        });
    }

    /**
     * DB-04: the column default contradicted the deliberate fail-closed
     * `SubscriptionStatus::normalize()` fallback. Every current writer sets the
     * status explicitly, so this only removes the entitlement-granting default a
     * future writer would otherwise inherit — the same repair the seat_status
     * column received in 2026_08_10_090000.
     */
    private function failClosedSubscriptionStatusDefault(): void
    {
        if (! Schema::hasColumn('subscriptions', 'status')) {
            return;
        }

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->string('status', 32)->default('expired')->change();
        });
    }

    /**
     * DB-05 / O-34: an absent visibility resolves to `private`, matching
     * `content_sets` and `saved_items`; the builder form always submits the
     * field, so this only removes the exposure-granting default a raw write
     * would otherwise inherit.
     */
    private function failClosedQuizVisibilityDefault(): void
    {
        if (! Schema::hasColumn('online_quiz_subjects', 'visibility')) {
            return;
        }

        Schema::table('online_quiz_subjects', function (Blueprint $table): void {
            $table->string('visibility', 20)->default('private')->change();
        });
    }
};
