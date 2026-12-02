<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('email_domain_verdicts')) {
            return;
        }

        Schema::create('email_domain_verdicts', function (Blueprint $table) {
            $table->id();
            $table->string('domain', 255)->unique();
            $table->string('verdict', 10)->default('unknown');
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('last_definite_at')->nullable();
            $table->timestamps();

            $table->index(['verdict', 'checked_at'], 'idx_email_domain_verdicts_verdict_checked');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The e-mail domain verdict migration is forward-only and cannot be rolled back.');
    }
};
