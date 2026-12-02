<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_audit_logs')) {
            return;
        }

        Schema::create('organization_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->unsignedBigInteger('target_user_id')->nullable();
            $table->string('action', 48);
            $table->json('context')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['organization_id', 'created_at'], 'org_audit_org_created_idx');
            $table->index('action', 'org_audit_action_idx');

            $table->foreign('organization_id', 'org_audit_org_fk')
                ->references('id')->on('organizations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The organization audit-log migration is forward-only and cannot be rolled back.');
    }
};
