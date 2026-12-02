<?php

use App\Models\Plan;
use App\Models\PlanPriceCampaign;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `code => [after_minor, before_minor]`. The reverse column is the committed catalog the
     * raise replaces, so a rollback restores the exact amounts and not a guess.
     */
    private const AMOUNTS = [
        'plus' => [4_800_000, 2_900_000],
        'premium' => [9_600_000, 6_900_000],
        'vip' => [25_900_000, 19_900_000],
    ];

    public function up(): void
    {
        $this->apply(0);
    }

    public function down(): void
    {
        // Withdrawal comes first, and both writes share one transaction: a reduction
        // calibrated against the raised price must not stand over the restored one for the
        // interval between them, and a failure must leave the raise intact rather than a
        // catalog half rolled back.
        DB::transaction(function (): void {
            $this->withdrawCampaigns();
            $this->apply(1);
        });
    }

    /**
     * A campaign stores a reduction, calibrated against the raised price: restoring the old
     * catalog while one stands would charge the reduction off the lower price — 10 000 for
     * plus — and no guard fires, because the amount is still below the base. A rollback of the
     * raise is therefore also a withdrawal of the launch campaign; re-running the raise never
     * reactivates one, since no row records which were active.
     */
    private function withdrawCampaigns(): void
    {
        if (! Schema::hasTable('plan_price_campaigns')) {
            return;
        }

        $planIds = Plan::query()->whereIn('code', array_keys(self::AMOUNTS))->pluck('id')->all();

        if ($planIds === []) {
            return;
        }

        $withdrawn = PlanPriceCampaign::query()
            ->whereIn('plan_id', $planIds)
            ->where('is_active', true)
            ->update(['is_active' => false]);

        if ($withdrawn > 0) {
            echo 'raise_personal_plan_prices: withdrew ['.$withdrawn.'] campaign(s) with the price rollback'.PHP_EOL;
        }
    }

    /**
     * Written through the model, not through a raw UPDATE: the paid-plan catalog is cached
     * for 300 seconds and only the model's saved event drops the key, so a raw write would
     * leave the pricing page and the charger quoting the old price after the deploy.
     */
    private function apply(int $index): void
    {
        foreach (self::AMOUNTS as $code => $amounts) {
            $plan = Plan::query()->where('code', $code)->first();

            if (! $plan instanceof Plan) {
                echo 'raise_personal_plan_prices: plan ['.$code.'] is absent, nothing written'.PHP_EOL;

                continue;
            }

            $plan->forceFill(['price_minor' => $amounts[$index]])->save();
        }
    }
};
