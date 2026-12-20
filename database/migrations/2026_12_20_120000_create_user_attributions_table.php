<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per account, written once at registration. `user_id` is unique because a
 * registration is attributed once and never re-attributed: a second write would move an
 * account between campaigns after the fact and make every historical report unreproducible.
 * The row carries no network identifier, so `legal.identifier_retention_days` does not reach it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_attributions')) {
            return;
        }

        Schema::create('user_attributions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();

            foreach (['first', 'last'] as $touch) {
                $table->string($touch.'_source')->nullable();
                $table->string($touch.'_medium')->nullable();
                $table->string($touch.'_campaign')->nullable();
                $table->string($touch.'_campaign_id')->nullable();
                $table->string($touch.'_source_platform')->nullable();
                $table->string($touch.'_term')->nullable();
                $table->string($touch.'_content')->nullable();
                $table->string($touch.'_click_id_type', 16)->nullable();
                $table->string($touch.'_click_id')->nullable();
                $table->string($touch.'_referrer_host')->nullable();
                $table->string($touch.'_landing_path')->nullable();
                $table->timestamp($touch.'_touch_at')->nullable();
            }

            $table->unsignedInteger('touch_count')->default(0);
            $table->timestamps();

            $table->index('created_at', 'user_attributions_created_at_idx');
            $table->index(['last_source', 'last_medium'], 'user_attributions_last_source_idx');
            $table->index(['first_source', 'first_medium'], 'user_attributions_first_source_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is forward-only.');
    }
};
