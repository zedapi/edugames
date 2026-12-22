<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('premium_offer_campaigns', 'rollout_salt')) {
            Schema::table('premium_offer_campaigns', function (Blueprint $table): void {
                $table->string('rollout_salt', 64)->nullable()->after('rollout_percentage');
            });
        }

        $configured = trim((string) config('edugames.payments.premium_offer.rollout_salt', ''));

        if ($configured === '') {
            return;
        }

        // Backfilled and never overwritten: the running campaign keeps the exact salt its
        // buckets were drawn with, so the buyers already inside the percentage stay inside it.
        DB::table('premium_offer_campaigns')
            ->whereNull('rollout_salt')
            ->update(['rollout_salt' => $configured]);
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only: the pinned salt is what recovers which arm a measured buyer was in, and the environment value it was backfilled from can change under it.');
    }
};
