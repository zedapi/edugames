<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['show_setup', 'show_plan', 'show_counted_at'];

    public function up(): void
    {
        $missing = array_values(array_diff(self::COLUMNS, Schema::getColumnListing('live_sessions')));

        if ($missing === []) {
            return;
        }

        Schema::table('live_sessions', function (Blueprint $table) use ($missing): void {
            foreach ($missing as $column) {
                match ($column) {
                    'show_setup' => $table->longText('show_setup')->nullable()->instant(),
                    'show_plan' => $table->longText('show_plan')->nullable()->instant(),
                    'show_counted_at' => $table->timestamp('show_counted_at')->nullable()->instant(),
                };
            }
        });
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException('live_sessions show columns down() is for sqlite/:memory: only; a forward migration repairs production.');
        }

        Schema::table('live_sessions', function (Blueprint $table): void {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
