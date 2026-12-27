<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('live_sessions')) {
            Schema::create('live_sessions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('live_channel_id');
                $table->string('source', 32);
                $table->string('locale', 8);
                $table->string('desired', 8);
                $table->boolean('hidden')->default(false);
                $table->unsignedInteger('revision')->default(1);
                $table->unsignedInteger('confirmed_revision')->nullable();
                $table->unsignedInteger('game_revision')->nullable();
                $table->string('phase', 16);
                $table->string('reason', 64)->nullable();
                $table->string('shown', 8)->nullable();
                $table->unsignedTinyInteger('active_slot')->nullable();
                $table->timestamp('starts_at');
                $table->timestamp('ends_at');
                $table->timestamp('first_frame_at')->nullable();
                $table->timestamp('ended_at')->nullable();
                $table->json('encoder')->nullable();
                $table->unsignedInteger('restarts')->default(0);
                $table->timestamp('last_report_at')->nullable();
                $table->timestamp('silence_alerted_at')->nullable();
                $table->unsignedBigInteger('started_by')->nullable();
                $table->unsignedBigInteger('stopped_by')->nullable();
                $table->timestamps();
            });
        }

        $hasSlotKey = collect(Schema::getIndexes('live_sessions'))
            ->contains(fn (array $index): bool => (bool) $index['unique'] && $index['columns'] === ['active_slot']);

        if (! $hasSlotKey) {
            Schema::table('live_sessions', function (Blueprint $table): void {
                $table->unique('active_slot', 'live_sessions_active_slot_unique');
            });
        }

        $keyed = collect(Schema::getForeignKeys('live_sessions'))->flatMap(fn (array $key): array => (array) $key['columns']);

        if (! $keyed->contains('live_channel_id')) {
            Schema::table('live_sessions', function (Blueprint $table): void {
                $table->foreign('live_channel_id', 'live_sessions_channel_fk')
                    ->references('id')->on('live_channels')->restrictOnDelete();
            });
        }

        foreach (['started_by', 'stopped_by'] as $column) {
            if (! $keyed->contains($column)) {
                Schema::table('live_sessions', function (Blueprint $table) use ($column): void {
                    $table->foreign($column, "live_sessions_{$column}_fk")
                        ->references('id')->on('users')->nullOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException('live_sessions down() is for sqlite/:memory: only; a forward migration repairs production.');
        }

        Schema::dropIfExists('live_sessions');
    }
};
