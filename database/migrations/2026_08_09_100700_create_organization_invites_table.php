<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_invites')) {
            return;
        }

        Schema::create('organization_invites', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('email', 255)->nullable();
            // Only the SHA-256 digest is stored; the raw token lives in the e-mail link.
            $table->char('token_hash', 64)->unique('org_invites_token_unique');
            $table->string('role', 16)->default('teacher');
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('invited_by_user_id')->nullable();
            $table->unsignedBigInteger('accepted_by_user_id')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['organization_id', 'status'], 'org_invites_org_status_idx');
            $table->index('email', 'org_invites_email_idx');

            $table->foreign('organization_id', 'org_invites_org_fk')
                ->references('id')->on('organizations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The organization invite migration is forward-only and cannot be rolled back.');
    }
};
