<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('online_game_room_reports')) {
            return;
        }

        Schema::create('online_game_room_reports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('reporter_user_id');
            $table->unsignedBigInteger('reported_user_id');
            $table->string('room_code', 6);
            $table->string('reason_code', 32);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['created_at'], 'online_game_room_reports_created_idx');
            $table->index(['reported_user_id', 'created_at'], 'online_game_room_reports_reported_created_idx');
            $table->index(['reporter_user_id', 'created_at'], 'online_game_room_reports_reporter_created_idx');

            $table->foreign('reporter_user_id', 'online_game_room_reports_reporter_fk')
                ->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('reported_user_id', 'online_game_room_reports_reported_fk')
                ->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'The online game room reports migration is forward-only and cannot be rolled back.'
        );
    }
};
