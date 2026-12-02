<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Unique visitors per aggregate row, and the per-country breakdown beside it.
     * Both default to 0: an unresolved country is stored as the empty string rather
     * than as the platform's own, and a day with no sketch reads as no visitors
     * rather than as the play count.
     *
     * The column is appended rather than placed AFTER another: an in-place ADD COLUMN
     * is INSTANT on every MySQL 8.0.12+, while naming a non-last position needs 8.0.29
     * and rebuilds the table on anything older.
     */
    public function up(): void
    {
        if (Schema::hasTable('daily_game_stats') && ! Schema::hasColumn('daily_game_stats', 'unique_visitors')) {
            Schema::table('daily_game_stats', function (Blueprint $table): void {
                $table->unsignedBigInteger('unique_visitors')->default(0);
            });
        }

        if (Schema::hasTable('daily_game_country_stats')) {
            return;
        }

        Schema::create('daily_game_country_stats', function (Blueprint $table): void {
            $table->id();
            $table->date('stat_date');
            // Same shape as daily_game_stats.game_context, and part of the identity:
            // without it the site-wide page_view row shares the game key space with
            // play rows and any SUM(plays_count) counts a page view as a play.
            $table->string('game_context', 24);
            $table->string('game_key', 40);
            $table->string('country_code', 2)->default('');
            $table->unsignedBigInteger('unique_visitors')->default(0);
            $table->unsignedBigInteger('plays_count')->default(0);
            $table->timestamps();

            $table->unique(
                ['stat_date', 'game_context', 'game_key', 'country_code'],
                'daily_game_country_stats_identity_unique',
            );
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The visitor analytics migration is forward-only and cannot be rolled back.');
    }
};
