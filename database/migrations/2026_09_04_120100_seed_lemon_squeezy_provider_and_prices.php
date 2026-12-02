<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The provider row is inserted inactive on purpose: a live rail without a
     * published refund clause and a registered webhook takes the buyer's money
     * and activates no plan. Only an operator flips `is_active`.
     */
    public function up(): void
    {
        $this->seedProviderRow();
        $this->seedPlanPrices();
    }

    public function down(): void
    {
        throw new RuntimeException('The Lemon Squeezy provider seed migration is forward-only and cannot be rolled back.');
    }

    private function seedProviderRow(): void
    {
        if (! Schema::hasTable('payment_providers')) {
            return;
        }

        $exists = DB::table('payment_providers')->where('code', 'lemon_squeezy')->exists();

        if ($exists) {
            return;
        }

        DB::table('payment_providers')->insert([
            'code' => 'lemon_squeezy',
            'name' => 'Lemon Squeezy',
            'is_active' => false,
            'config' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedPlanPrices(): void
    {
        if (! Schema::hasTable('plan_provider_prices') || ! Schema::hasTable('plans')) {
            return;
        }

        $rows = [
            'plus' => ['variant' => '2091820', 'markup' => 1900000],
            'premium' => ['variant' => '2091825', 'markup' => 2700000],
            'vip' => ['variant' => '2091826', 'markup' => 9700000],
        ];

        foreach ($rows as $planCode => $row) {
            $planId = DB::table('plans')->where('code', $planCode)->value('id');

            if ($planId === null) {
                continue;
            }

            $exists = DB::table('plan_provider_prices')
                ->where('plan_id', $planId)
                ->where('provider_code', 'lemon_squeezy')
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('plan_provider_prices')->insert([
                'plan_id' => $planId,
                'provider_code' => 'lemon_squeezy',
                'markup_minor' => $row['markup'],
                'provider_variant_id' => $row['variant'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
};
