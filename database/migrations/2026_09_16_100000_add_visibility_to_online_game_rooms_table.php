<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('online_game_rooms', 'visibility')) {
            return;
        }

        Schema::table('online_game_rooms', function (Blueprint $table): void {
            // No AFTER clause: the add stays INSTANT on MySQL 8.0.12+.
            $table->string('visibility', 24)->default('private');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('online_game_rooms', 'visibility')) {
            return;
        }

        $marked = DB::table('online_game_rooms')->where('visibility', '!=', 'private')->count();

        if ($marked > 0) {
            throw new RuntimeException(
                'Cannot reverse the online room visibility column: '.$marked.' room row(s) carry a non-default visibility. '
                .'Dropping it would erase which rooms were public, and that fact has no other writer. '
                .'This migration is reversible only while every row is still private.'
            );
        }

        Schema::table('online_game_rooms', function (Blueprint $table): void {
            $table->dropColumn('visibility');
        });
    }
};
