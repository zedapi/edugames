<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_join_requests')) {
            return;
        }

        Schema::create('organization_join_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('user_id');
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'user_id'], 'org_join_requests_org_user_unique');
            $table->index(['organization_id', 'status'], 'org_join_requests_status_idx');

            $table->foreign('organization_id', 'org_join_requests_org_fk')
                ->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('user_id', 'org_join_requests_user_fk')
                ->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The organization join-request migration is forward-only and cannot be rolled back.');
    }
};
