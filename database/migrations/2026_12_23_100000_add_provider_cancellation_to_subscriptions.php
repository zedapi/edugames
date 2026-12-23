<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['provider_cancel_requested_at', 'provider_cancel_confirmed_at'];

    public function up(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('subscriptions', $column)) {
                continue;
            }

            Schema::table('subscriptions', function (Blueprint $table) use ($column): void {
                $table->timestamp($column)->nullable()->instant();
            });
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $column) {
            if (! Schema::hasColumn('subscriptions', $column)) {
                continue;
            }

            Schema::table('subscriptions', function (Blueprint $table) use ($column): void {
                $table->dropColumn($column);
            });
        }
    }
};
