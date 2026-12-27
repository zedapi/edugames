<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('live_channels')) {
            Schema::create('live_channels', function (Blueprint $table): void {
                $table->id();
                $table->string('label', 120);
                $table->string('ingest_url', 255);
                $table->text('stream_key')->nullable();
                $table->string('watch_url', 255)->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        $hasActorKey = collect(Schema::getForeignKeys('live_channels'))
            ->contains(fn (array $key): bool => in_array('updated_by', (array) $key['columns'], true));

        if (! $hasActorKey) {
            Schema::table('live_channels', function (Blueprint $table): void {
                $table->foreign('updated_by', 'live_channels_updated_by_fk')
                    ->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException('live_channels down() is for sqlite/:memory: only; a forward migration repairs production.');
        }

        Schema::dropIfExists('live_channels');
    }
};
