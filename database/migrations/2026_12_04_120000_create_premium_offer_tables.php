<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('premium_offer_campaigns')) {
            Schema::create('premium_offer_campaigns', function (Blueprint $table): void {
                $table->id();
                $table->string('key', 64)->unique();
                $table->unsignedBigInteger('plan_id');
                $table->boolean('is_active')->default(false);
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('ends_at')->nullable();
                $table->unsignedTinyInteger('rollout_percentage')->default(0);
                $table->unsignedInteger('granted_cap');
                // The cap is held on the campaign and moved by an atomic conditional update.
                // A `count(*) < cap` read, even inside a transaction, lets two grants read the
                // same count and both commit.
                $table->unsignedInteger('granted_count')->default(0);
                $table->unsignedSmallInteger('offer_lifetime_hours')->default(72);
                $table->unsignedSmallInteger('stage_gap_days')->default(7);
                $table->unsignedSmallInteger('cooldown_days')->default(30);
                // The order may never be priced below this. A stage that would cross it is
                // refused, never clamped: a clamped stage charges a figure the modal did not show.
                $table->unsignedBigInteger('min_charge_minor');
                $table->timestamps();

                $table->index(['is_active', 'starts_at', 'ends_at'], 'premium_offer_campaigns_window_idx');

                $table->foreign('plan_id', 'premium_offer_campaigns_plan_fk')
                    ->references('id')->on('plans')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('premium_offers')) {
            Schema::create('premium_offers', function (Blueprint $table): void {
                $table->id();
                $table->string('public_id', 32)->unique();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('campaign_id');
                $table->unsignedBigInteger('plan_id');
                $table->unsignedTinyInteger('stage');
                // An offer that expires unseen does not cost the buyer a stage, so the stage is
                // granted again as a new row with the next attempt. Without this column the
                // unique key below would refuse that second grant.
                $table->unsignedTinyInteger('attempt')->default(1);
                $table->unsignedSmallInteger('discount_bps');
                $table->unsignedBigInteger('promo_code_id')->nullable();
                $table->string('status', 16)->default('granted');
                $table->timestamp('granted_at')->useCurrent();
                $table->timestamp('first_shown_at')->nullable();
                $table->timestamp('dismissed_at')->nullable();
                $table->timestamp('clicked_at')->nullable();
                $table->timestamp('expires_at');
                $table->unsignedBigInteger('payment_intent_id')->nullable();
                $table->timestamp('purchased_at')->nullable();
                $table->timestamp('next_stage_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'campaign_id', 'stage', 'attempt'], 'premium_offers_stage_attempt_unq');
                $table->index(['user_id', 'status'], 'premium_offers_user_status_idx');
                $table->index(['campaign_id', 'status'], 'premium_offers_campaign_status_idx');
                $table->index(['status', 'expires_at'], 'premium_offers_expiry_idx');

                $table->foreign('user_id', 'premium_offers_user_fk')
                    ->references('id')->on('users')->cascadeOnDelete();
                $table->foreign('campaign_id', 'premium_offers_campaign_fk')
                    ->references('id')->on('premium_offer_campaigns')->cascadeOnDelete();
                $table->foreign('plan_id', 'premium_offers_plan_fk')
                    ->references('id')->on('plans')->cascadeOnDelete();
                // Nulled, never cascaded: a redeemed code is payment evidence and outlives the
                // offer row it was generated for.
                $table->foreign('promo_code_id', 'premium_offers_promo_fk')
                    ->references('id')->on('promo_codes')->nullOnDelete();
                $table->foreign('payment_intent_id', 'premium_offers_intent_fk')
                    ->references('id')->on('payment_intents')->nullOnDelete();
            });
        }

        if (! Schema::hasTable('premium_offer_events')) {
            Schema::create('premium_offer_events', function (Blueprint $table): void {
                // The analytics service folds counters keyed on actor, event and a context
                // string, so it cannot tell one attempt from another for the same buyer and
                // stage. This unique pair is what makes an impression countable exactly once.
                $table->id();
                $table->unsignedBigInteger('offer_id');
                $table->string('event', 32);
                $table->timestamp('occurred_at')->useCurrent();

                $table->unique(['offer_id', 'event'], 'premium_offer_events_once_unq');

                $table->foreign('offer_id', 'premium_offer_events_offer_fk')
                    ->references('id')->on('premium_offers')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('premium_offer_suppressions')) {
            Schema::create('premium_offer_suppressions', function (Blueprint $table): void {
                // Held on the buyer and not on a campaign: a cooldown scoped to one run would
                // be walked past the moment a second campaign opened, and pruning that run's
                // offers would delete a cooldown that has not expired.
                $table->id();
                $table->unsignedBigInteger('user_id')->unique();
                $table->timestamp('silenced_until')->nullable();
                $table->string('reason', 32);
                $table->timestamps();

                $table->index('silenced_until', 'premium_offer_suppressions_until_idx');

                $table->foreign('user_id', 'premium_offer_suppressions_user_fk')
                    ->references('id')->on('users')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The premium offer migration is forward-only: dropping these tables would discard the cooldowns that keep refused buyers from being re-offered, and the grant records a payment is attributed to.');
    }
};
