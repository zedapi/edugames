<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per plan and provider, holding the rail's price delta and the provider's
     * own variant id. `plans.price_minor` stays the only price: a second price list
     * would make prorationCredit() credit an upgrade against a total nobody paid.
     */
    public function up(): void
    {
        if (Schema::hasTable('plan_provider_prices')) {
            return;
        }

        Schema::create('plan_provider_prices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->string('provider_code', 32);
            $table->unsignedBigInteger('markup_minor')->default(0);
            $table->string('provider_variant_id', 64);
            $table->timestamps();

            $table->unique(['plan_id', 'provider_code'], 'plan_provider_prices_plan_provider_unique');
            $table->foreign('plan_id', 'plan_provider_prices_plan_fk')
                ->references('id')->on('plans')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The provider price delta migration is forward-only and cannot be rolled back.');
    }
};
