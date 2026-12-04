<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The retention prune filters on `granted_at` alone, and every other index on this table
     * leads with `user_id`, so without this one the nightly sweep scans the table.
     */
    public function up(): void
    {
        if (! Schema::hasTable('premium_offers')) {
            return;
        }

        $indexes = collect(Schema::getIndexes('premium_offers'))->pluck('name');

        if ($indexes->contains('premium_offers_granted_at_idx')) {
            return;
        }

        Schema::table('premium_offers', function (Blueprint $table): void {
            $table->index('granted_at', 'premium_offers_granted_at_idx');
        });
    }

    /**
     * Forward-only, like the migration that created the table: a rollback runs newest first, so a
     * reversible index here would be dropped and committed before the table migration's own
     * refusal fired, leaving the nightly sweep to scan the table.
     */
    public function down(): void
    {
        throw new RuntimeException('The premium offer index migration is forward-only: its sibling table migration refuses to roll back, and dropping this index alone leaves the retention sweep without one.');
    }
};
