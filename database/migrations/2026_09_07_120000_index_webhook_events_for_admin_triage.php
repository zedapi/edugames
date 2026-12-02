<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The admin triage surface reads this table by status alone: the navigation badge
     * counts unfinished deliveries on every panel page render, and the list filters the
     * same way while sorting on `created_at`. The existing index leads with `provider_id`,
     * which neither query supplies, so both would scan a table that grows with every
     * webhook and has no retention window yet (`docs/ai/owner-decisions.md` O-35).
     */
    public function up(): void
    {
        if (! Schema::hasTable('webhook_events')) {
            return;
        }

        if (Schema::hasIndex('webhook_events', 'webhook_events_status_created_at_index')) {
            return;
        }

        Schema::table('webhook_events', function (Blueprint $table): void {
            $table->index(['status', 'created_at'], 'webhook_events_status_created_at_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('webhook_events')) {
            return;
        }

        if (! Schema::hasIndex('webhook_events', 'webhook_events_status_created_at_index')) {
            return;
        }

        Schema::table('webhook_events', function (Blueprint $table): void {
            $table->dropIndex('webhook_events_status_created_at_index');
        });
    }
};
