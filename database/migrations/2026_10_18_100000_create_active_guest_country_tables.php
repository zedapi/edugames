<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('daily_active_guest_country_stats')) {
            Schema::create('daily_active_guest_country_stats', function (Blueprint $table): void {
                $table->id();
                $table->date('stat_date');
                $table->string('country_code', 2)->default('');
                $table->unsignedInteger('guests_count')->default(0);
                $table->timestamps();

                $table->unique(['stat_date', 'country_code'], 'daily_active_guest_country_stats_identity_unique');
            });
        }

        if (! Schema::hasTable('daily_active_guest_totals')) {
            Schema::create('daily_active_guest_totals', function (Blueprint $table): void {
                $table->id();
                $table->date('stat_date')->unique();
                $table->unsignedInteger('guests_count')->default(0);
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The active guest country migration is forward-only and cannot be rolled back.');
    }
};
