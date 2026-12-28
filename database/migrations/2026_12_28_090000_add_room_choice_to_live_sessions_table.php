<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['room_choice', 'room_mark', 'room_people', 'caption', 'room_state', 'picture_revision'];

    public function up(): void
    {
        $missing = array_values(array_diff(self::COLUMNS, Schema::getColumnListing('live_sessions')));

        if ($missing === []) {
            return;
        }

        Schema::table('live_sessions', function (Blueprint $table) use ($missing): void {
            foreach ($missing as $column) {
                match ($column) {
                    'room_choice' => $table->unsignedInteger('room_choice')->default(0)->instant(),
                    'room_mark' => $table->char('room_mark', 32)->nullable()->instant(),
                    'room_people' => $table->char('room_people', 32)->nullable()->instant(),
                    'caption' => $table->string('caption', 60)->nullable()->instant(),
                    'room_state' => $table->string('room_state', 32)->nullable()->instant(),
                    'picture_revision' => $table->unsignedInteger('picture_revision')->default(1)->instant(),
                };
            }
        });
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException('live_sessions room columns down() is for sqlite/:memory: only; a forward migration repairs production.');
        }

        Schema::table('live_sessions', function (Blueprint $table): void {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
