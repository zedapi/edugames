<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('email_verification_reminders')) {
            return;
        }

        Schema::create('email_verification_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('stage');
            // Null while the claim is held for a send; 'sent' or 'refused' once
            // the run finishes. Stage 2 requires a stage-1 row with outcome=sent.
            $table->string('outcome', 16)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'stage'], 'uniq_email_verification_reminders_user_stage');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The verification reminder migration is forward-only and cannot be rolled back.');
    }
};
