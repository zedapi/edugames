<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->timestamp('refunded_at')->nullable();
        });

        Schema::table('withdrawals', function (Blueprint $table): void {
            $table->boolean('requires_review')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropColumn('refunded_at');
        });

        Schema::table('withdrawals', function (Blueprint $table): void {
            $table->dropColumn('requires_review');
        });
    }
};
