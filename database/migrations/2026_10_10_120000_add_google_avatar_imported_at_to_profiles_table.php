<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('profiles') || Schema::hasColumn('profiles', 'google_avatar_imported_at')) {
            return;
        }

        Schema::table('profiles', function (Blueprint $table): void {
            $table->timestamp('google_avatar_imported_at')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The one-time Google avatar import marker is forward-only: dropping it would let removed avatars and placeholders be imported again.');
    }
};
