<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The contact form was mail-only: once the SMTP server accepted a message the
     * platform held no copy, so a mailbox-side loss was silent. The row is written
     * before the send, which is what makes an undelivered message recoverable.
     */
    public function up(): void
    {
        if (Schema::hasTable('contact_messages')) {
            return;
        }

        Schema::create('contact_messages', function (Blueprint $table): void {
            $table->id();
            $table->char('uuid', 36)->unique('contact_messages_uuid_unique');
            $table->string('name', 120);
            $table->string('email', 150);
            // Encrypted at rest by the model, same as a support message body.
            $table->text('message');
            $table->char('locale', 5)->default('uz');
            $table->timestamp('mail_delivered_at')->nullable();
            $table->timestamp('handled_at')->nullable();
            $table->unsignedBigInteger('handled_by_id')->nullable();
            $table->timestamps();

            $table->index(['handled_at', 'created_at'], 'contact_messages_handled_created_idx');

            $table->foreign('handled_by_id', 'contact_messages_handler_fk')
                ->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The contact message store migration is forward-only and cannot be rolled back.');
    }
};
