<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('online_game_rooms', 'opponent_type')) {
            return;
        }

        Schema::table('online_game_rooms', function (Blueprint $table): void {
            // Nullable with no default: rows written before this column cannot be classified,
            // and a default would read as a human opponent on every one of them.
            // No AFTER clause: the add stays INSTANT on MySQL 8.0.12+.
            $table->string('opponent_type', 16)->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('online_game_rooms', 'opponent_type')) {
            return;
        }

        // Stop the realtime units before rolling this back. The server's column probe is
        // memoized at boot, so a running process keeps writing opponent_type and every room
        // upsert then fails into a swallowed catch - losing the rows, not refusing to start.
        // Reversible without data loss otherwise: a practice room is still recognisable by its
        // guest_identity, which the realtime server writes as "bot:<room code>".
        Schema::table('online_game_rooms', function (Blueprint $table): void {
            $table->dropColumn('opponent_type');
        });
    }
};
