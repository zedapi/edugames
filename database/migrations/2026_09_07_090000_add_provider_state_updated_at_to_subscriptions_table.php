<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The provider's own `updated_at` for the last state this platform applied. The
     * per-delivery audit key is a digest of the body, so a manual resend from the
     * provider's webhook log is a new key rather than a replay: without this column an
     * older `subscription_updated` carrying `active` can land after `subscription_expired`
     * and re-grant a lapsed subscription.
     */
    public function up(): void
    {
        if (! Schema::hasTable('subscriptions')) {
            return;
        }

        Schema::table('subscriptions', function (Blueprint $table): void {
            if (! Schema::hasColumn('subscriptions', 'provider_state_updated_at')) {
                $table->timestamp('provider_state_updated_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The provider state timestamp migration is forward-only and cannot be rolled back.');
    }
};
