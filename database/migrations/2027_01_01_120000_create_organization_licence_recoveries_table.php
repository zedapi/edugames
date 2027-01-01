<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_licence_recoveries')) {
            return;
        }

        Schema::create('organization_licence_recoveries', function (Blueprint $table): void {
            $table->unsignedBigInteger('payment_id')->primary();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('alerted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The organization licence recovery migration is forward-only and cannot be rolled back.');
    }
};
