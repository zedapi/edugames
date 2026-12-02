<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('refund_requests') || Schema::hasColumn('refund_requests', 'support_ticket_id')) {
            return;
        }

        Schema::table('refund_requests', function (Blueprint $table): void {
            $table->foreignId('support_ticket_id')
                ->nullable()
                ->after('user_id')
                ->constrained('support_tickets')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Refund-request records are auditable and the migration is forward-only.');
    }
};
