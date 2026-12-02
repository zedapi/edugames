<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_members')) {
            return;
        }

        Schema::create('organization_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('user_id');
            // Set in every seat-consuming state, cleared only on removal: the unique index
            // is what enforces one held seat per user platform-wide.
            $table->unsignedBigInteger('held_seat_user_id')->nullable();
            $table->string('role', 16)->default('teacher');
            $table->string('job_title', 120)->nullable();
            // Least-privileged default, matching `SeatStatus::normalize()`: an insert
            // that omits the column must not yield an entitlement-granting seat.
            $table->string('seat_status', 28)->default('removed');
            $table->unsignedBigInteger('subscription_id')->nullable();
            $table->string('joined_via', 16)->default('invite');
            $table->unsignedBigInteger('invited_by_user_id')->nullable();
            $table->timestamp('seat_activated_at')->nullable();
            $table->timestamp('seat_released_at')->nullable();
            $table->string('seat_released_reason', 24)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'user_id'], 'org_members_org_user_unique');
            $table->unique('held_seat_user_id', 'org_members_held_seat_unique');
            $table->index(['organization_id', 'seat_status'], 'org_members_org_status_idx');
            $table->index(['organization_id', 'seat_released_reason', 'seat_released_at'], 'org_members_release_idx');

            $table->foreign('organization_id', 'org_members_org_fk')
                ->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('user_id', 'org_members_user_fk')
                ->references('id')->on('users')->restrictOnDelete();
            // RESTRICT, not SET NULL: a cleared mirror id makes the next revive mint a
            // second subscription and a fresh feature_usages bucket for the teacher.
            $table->foreign('subscription_id', 'org_members_sub_fk')
                ->references('id')->on('subscriptions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The organization seat migration is forward-only and cannot be rolled back.');
    }
};
