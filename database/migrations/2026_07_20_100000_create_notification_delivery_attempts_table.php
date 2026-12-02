<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('notification_delivery_attempts')) {
            return;
        }

        Schema::create('notification_delivery_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('notification_recipient_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 32);
            $table->string('state', 32)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_retry_at')->nullable();
            $table->timestamp('processing_at')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('suppressed_at')->nullable();
            $table->string('failure_code', 80)->nullable();
            $table->json('context')->nullable();
            $table->timestamps();

            $table->unique(['notification_recipient_id', 'channel'], 'notification_delivery_unique');
            $table->index(['channel', 'state', 'next_retry_at'], 'notification_delivery_retry_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The notification delivery attempts migration is forward-only and cannot be rolled back.');
    }
};
