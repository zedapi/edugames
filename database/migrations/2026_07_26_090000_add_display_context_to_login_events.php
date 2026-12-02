<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('login_events', function (Blueprint $table): void {
            if (! Schema::hasColumn('login_events', 'device_label')) {
                $table->string('device_label', 96)->nullable()->after('user_agent_hash');
            }
            if (! Schema::hasColumn('login_events', 'location_label')) {
                $table->string('location_label', 96)->nullable()->after('device_label');
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The login event display context migration is forward-only and cannot be rolled back.');
    }
};
