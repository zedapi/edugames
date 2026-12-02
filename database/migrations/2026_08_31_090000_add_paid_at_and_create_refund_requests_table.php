<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payments', 'paid_at')) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->timestamp('paid_at')->nullable();
            });
        }

        if (! Schema::hasTable('refund_requests')) {
            Schema::create('refund_requests', function (Blueprint $table): void {
                $table->id();
                $table->ulid('public_id')->unique();
                $table->foreignId('payment_id')->unique()->constrained('payments')->restrictOnDelete();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->string('status', 32);
                // One open request per account, enforced by the database: the owner while the
                // request is pending or approved, NULL once it is rejected so the slot frees.
                $table->unsignedBigInteger('open_user_id')
                    ->nullable()
                    ->storedAs("case when status in ('pending', 'approved') then user_id end");
                $table->text('reason');
                $table->text('review_reason')->nullable();
                $table->foreignId('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('refund_transaction_id')->nullable()->constrained('payment_transactions')->nullOnDelete();
                $table->timestamp('requested_at')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('rejected_at')->nullable();
                $table->timestamps();

                $table->unique('open_user_id', 'refund_requests_open_user_unique');
                $table->index(['status', 'requested_at'], 'refund_requests_status_requested_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Refund-request records are auditable and the migration is forward-only.');
    }
};
