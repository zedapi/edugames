<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('countries')) {
            return;
        }

        $now = now();

        DB::table('countries')->insertOrIgnore([
            [
                'code' => 'AN',
                'name' => 'Netherlands Antilles (legacy)',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'CS',
                'name' => 'Serbia and Montenegro (legacy)',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        // Forward-only: imported profiles may reference these historical codes.
    }
};
