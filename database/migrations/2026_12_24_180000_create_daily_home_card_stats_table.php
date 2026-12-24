<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('daily_home_card_stats')) {
            Schema::create('daily_home_card_stats', function (Blueprint $table): void {
                $table->id();
                $table->date('stat_date');
                $table->string('experiment', 64)->default('');
                $table->string('variant', 32)->default('');
                $table->string('gate_variant', 16)->default('');
                $table->string('locale', 8)->default('');
                $table->string('metric', 40)->default('');
                $table->string('dimension', 64)->default('');
                $table->unsignedBigInteger('value');
                $table->timestamps();
            });
        }

        if (! Schema::hasIndex('daily_home_card_stats', 'dhcs_identity_unique')) {
            Schema::table('daily_home_card_stats', function (Blueprint $table): void {
                $table->unique(
                    ['stat_date', 'experiment', 'variant', 'gate_variant', 'locale', 'metric', 'dimension'],
                    'dhcs_identity_unique',
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_home_card_stats');
    }
};
