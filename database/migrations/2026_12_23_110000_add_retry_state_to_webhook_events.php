<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['retry_requested_at', 'retry_attempts', 'alerted_at'];

    public function up(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('webhook_events', $column)) {
                continue;
            }

            Schema::table('webhook_events', function (Blueprint $table) use ($column): void {
                $column === 'retry_attempts'
                    ? $table->unsignedSmallInteger($column)->default(0)->instant()
                    : $table->timestamp($column)->nullable()->instant();
            });
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $column) {
            if (! Schema::hasColumn('webhook_events', $column)) {
                continue;
            }

            Schema::table('webhook_events', function (Blueprint $table) use ($column): void {
                $table->dropColumn($column);
            });
        }
    }
};
