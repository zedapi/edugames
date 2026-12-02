<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('legacy_redirects')
            ->where('legacy_path', '/game/arqon')
            ->where('target_path', '/uz/games/tug-of-war')
            ->update(['target_path' => '/uz/games/tug-of-war/math', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('legacy_redirects')
            ->where('legacy_path', '/game/arqon')
            ->where('target_path', '/uz/games/tug-of-war/math')
            ->update(['target_path' => '/uz/games/tug-of-war', 'updated_at' => now()]);
    }
};
