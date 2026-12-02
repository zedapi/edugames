<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_known_devices', function (Blueprint $table): void {
            if (! Schema::hasColumn('user_known_devices', 'last_ip_hash')) {
                $table->string('last_ip_hash', 64)->nullable()->after('user_agent_hash');
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The known device location migration is forward-only and cannot be rolled back.');
    }
};
