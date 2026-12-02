<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'plan_provider_prices_provider_variant_unique';

    /**
     * One provider variant belongs to one plan. The activation runbook replaces these ids
     * by hand on production, and a pasted duplicate would let variantMatchesPlan() accept
     * another plan's variant for a paid checkout.
     */
    public function up(): void
    {
        if (! Schema::hasTable('plan_provider_prices')) {
            return;
        }

        if (Schema::hasIndex('plan_provider_prices', self::INDEX)) {
            return;
        }

        Schema::table('plan_provider_prices', function (Blueprint $table): void {
            $table->unique(['provider_code', 'provider_variant_id'], self::INDEX);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The provider variant uniqueness migration is forward-only and cannot be rolled back.');
    }
};
