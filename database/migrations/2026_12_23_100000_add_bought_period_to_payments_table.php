<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['period_starts_at', 'period_ends_at'];

    public function up(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('payments', $column)) {
                continue;
            }

            Schema::table('payments', function (Blueprint $table) use ($column): void {
                $table->timestamp($column)->nullable()->instant();
            });
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $column) {
            if (! Schema::hasColumn('payments', $column)) {
                continue;
            }

            Schema::table('payments', function (Blueprint $table) use ($column): void {
                $table->dropColumn($column);
            });
        }
    }
};
