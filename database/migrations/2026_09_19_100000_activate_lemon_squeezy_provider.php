<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The owner opened the international rail for the first deploy, so the activation the
     * `2026_09_04_120100` seed left to a dashboard flip is written here instead: nothing in the
     * cutover list flipped it, and the release record already described the rail as live.
     *
     * Activation alone sells nothing. `CheckoutService::isProviderAvailable()` requires the three
     * `LEMON_SQUEEZY_*` values as well, and the webhook refuses every request while the signing
     * secret is empty, so an environment that holds the row without the credentials keeps the rail
     * closed rather than half-open.
     */
    public function up(): void
    {
        if (! Schema::hasTable('payment_providers')) {
            return;
        }

        DB::table('payment_providers')
            ->where('code', 'lemon_squeezy')
            ->update(['is_active' => true, 'updated_at' => now()]);
    }

    public function down(): void
    {
        throw new RuntimeException('Deactivating a payment rail is an operator decision, not a rollback step.');
    }
};
