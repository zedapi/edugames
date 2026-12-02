<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_known_devices')) {
            return;
        }

        Schema::create('user_known_devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('fingerprint', 64);
            $table->string('device_name')->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();

            $table->unique(['user_id', 'fingerprint'], 'user_known_devices_unique');
            $table->index(['user_id', 'last_seen_at'], 'user_known_devices_recent_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The known devices migration is forward-only and cannot be rolled back.');
    }
};
