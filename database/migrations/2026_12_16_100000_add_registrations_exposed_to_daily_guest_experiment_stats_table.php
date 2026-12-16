<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_guest_experiment_stats', function (Blueprint $table): void {
            $table->unsignedBigInteger('registrations_exposed')->default(0)->after('registrations');
        });
    }

    public function down(): void
    {
        Schema::table('daily_guest_experiment_stats', function (Blueprint $table): void {
            $table->dropColumn('registrations_exposed');
        });
    }
};
