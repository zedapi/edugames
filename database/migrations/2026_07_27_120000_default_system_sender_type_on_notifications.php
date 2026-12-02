<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('notifications')
            ->whereNull('sender_type')
            ->update(['sender_type' => 'system']);

        Schema::table('notifications', function (Blueprint $table): void {
            $table->string('sender_type')->default('system')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->string('sender_type')->nullable()->default(null)->change();
        });
    }
};
