<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A provider-managed subscription keeps its durable key here rather than in a
     * second subscriptions table: only the creation event carries the checkout's
     * custom_data, so every later event resolves by provider_subscription_id.
     */
    public function up(): void
    {
        if (! Schema::hasTable('subscriptions')) {
            return;
        }

        Schema::table('subscriptions', function (Blueprint $table): void {
            if (! Schema::hasColumn('subscriptions', 'provider_subscription_id')) {
                $table->string('provider_subscription_id', 64)->nullable();
            }

            if (! Schema::hasColumn('subscriptions', 'provider_customer_id')) {
                $table->string('provider_customer_id', 64)->nullable();
            }

            if (! Schema::hasColumn('subscriptions', 'renews_at')) {
                $table->timestamp('renews_at')->nullable();
            }
        });

        if (! Schema::hasIndex('subscriptions', 'subscriptions_provider_subscription_unique')) {
            Schema::table('subscriptions', function (Blueprint $table): void {
                $table->unique('provider_subscription_id', 'subscriptions_provider_subscription_unique');
            });
        }

        if (! Schema::hasIndex('subscriptions', 'subscriptions_provider_customer_idx')) {
            Schema::table('subscriptions', function (Blueprint $table): void {
                $table->index('provider_customer_id', 'subscriptions_provider_customer_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The provider subscription column migration is forward-only and cannot be rolled back.');
    }
};
