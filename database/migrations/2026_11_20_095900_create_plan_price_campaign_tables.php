<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('plan_price_campaigns')) {
            Schema::create('plan_price_campaigns', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('plan_id');
                $table->string('name', 120);
                // The reduction, not the reduced price: the quote keeps `amount_before_minor`
                // at the list amount and carries this as its own term, so nothing that
                // freezes a recurring amount can mistake one for the other.
                $table->unsignedBigInteger('amount_minor');
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('ends_at')->nullable();
                $table->unsignedSmallInteger('hold_minutes')->default(10);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['plan_id', 'is_active'], 'plan_price_campaigns_plan_active_idx');
                $table->index(['starts_at', 'ends_at'], 'plan_price_campaigns_window_idx');

                $table->foreign('plan_id', 'plan_price_campaigns_plan_fk')
                    ->references('id')->on('plans')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('plan_price_campaign_holds')) {
            Schema::create('plan_price_campaign_holds', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('campaign_id');
                // `useCurrent()` is the explicit default MySQL needs on the first NOT NULL
                // timestamp column: without one it adds `ON UPDATE CURRENT_TIMESTAMP` wherever
                // `explicit_defaults_for_timestamp` is off, and the window's start would then be
                // rewritten by any later write to the row.
                $table->timestamp('started_at')->useCurrent();
                $table->timestamp('expires_at');
                // The Asia/Tashkent date this hold occupies. One row per buyer per campaign
                // per local day is the whole of O-7: a private window, a logout or a cache
                // flush cannot re-open a window that has already been spent.
                $table->date('lapsed_on');
                $table->timestamps();

                $table->unique(['user_id', 'campaign_id', 'lapsed_on'], 'plan_price_campaign_holds_day_unq');
                $table->index(['campaign_id', 'expires_at'], 'plan_price_campaign_holds_campaign_expiry_idx');

                $table->foreign('user_id', 'plan_price_campaign_holds_user_fk')
                    ->references('id')->on('users')->cascadeOnDelete();
                $table->foreign('campaign_id', 'plan_price_campaign_holds_campaign_fk')
                    ->references('id')->on('plan_price_campaigns')->cascadeOnDelete();
            });
        }
    }

    /**
     * Forward-only: dropping the holds table would re-open every spent discount window and
     * re-price purchases already in flight. It is dated before the two reversible price
     * migrations of this change set on purpose, so a `migrate:rollback` of the batch reverts
     * the raise and the seat ladder first and only then stops here.
     */
    public function down(): void
    {
        throw new RuntimeException('The plan price campaign migration is forward-only: dropping the holds table would re-open every spent discount window and re-price purchases already in flight.');
    }
};
