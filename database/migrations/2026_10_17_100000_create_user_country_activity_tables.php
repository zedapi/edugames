<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('daily_user_country_stats')) {
            Schema::create('daily_user_country_stats', function (Blueprint $table): void {
                $table->id();
                $table->date('stat_date');
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->char('country_code', 2);
                $table->unsignedInteger('events_count')->default(0);
                $table->timestamps();

                $table->unique(['stat_date', 'user_id', 'country_code'], 'daily_user_country_stats_identity_unique');
                $table->index(['user_id', 'stat_date'], 'daily_user_country_stats_user_date_idx');
            });
        }

        if (! Schema::hasTable('daily_active_country_stats')) {
            Schema::create('daily_active_country_stats', function (Blueprint $table): void {
                $table->id();
                $table->date('stat_date');
                $table->string('country_code', 2)->default('');
                $table->unsignedInteger('users_count')->default(0);
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();

                $table->unique(['stat_date', 'country_code'], 'daily_active_country_stats_identity_unique');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The user country activity migration is forward-only and cannot be rolled back.');
    }
};
