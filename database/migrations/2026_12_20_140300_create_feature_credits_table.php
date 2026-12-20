<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A credit pool raises a ceiling the plan already set; it never opens a feature the plan omits.
 * Both counters only ever rise and neither is keyed to a billing period, which is what makes
 * "credits never expire" true rather than promised: a period reset moves no row here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('feature_credits')) {
            return;
        }

        Schema::create('feature_credits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('feature_key', 64);
            $table->unsignedInteger('credits')->default(0);
            $table->unsignedInteger('consumed')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'feature_key'], 'feature_credits_user_feature_unique');
            $table->index('feature_key', 'feature_credits_feature_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is forward-only.');
    }
};
