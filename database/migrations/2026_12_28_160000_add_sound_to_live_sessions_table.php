<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['music_on', 'effects_on', 'sound_on_air'];

    public function up(): void
    {
        $missing = array_values(array_diff(self::COLUMNS, Schema::getColumnListing('live_sessions')));

        if ($missing === []) {
            return;
        }

        Schema::table('live_sessions', function (Blueprint $table) use ($missing): void {
            foreach ($missing as $column) {
                match ($column) {
                    'music_on' => $table->boolean('music_on')->default(true)->instant(),
                    'effects_on' => $table->boolean('effects_on')->default(true)->instant(),
                    'sound_on_air' => $table->string('sound_on_air', 64)->nullable()->instant(),
                };
            }
        });
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException('live_sessions sound columns down() is for sqlite/:memory: only; a forward migration repairs production.');
        }

        Schema::table('live_sessions', function (Blueprint $table): void {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
