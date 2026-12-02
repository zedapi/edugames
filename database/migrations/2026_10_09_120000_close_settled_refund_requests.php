<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('refund_requests')
            ->whereIn('status', ['pending', 'approved'])
            ->where(fn ($settled) => $settled
                ->whereIn('payment_id', DB::table('payments')->where('status', 'refunded')->select('id'))
                ->orWhereIn('refund_transaction_id', DB::table('payment_transactions')
                    ->where('type', 'refund')
                    ->where('status', 'refunded')
                    ->select('id')))
            ->update(['status' => 'refunded', 'updated_at' => now()]);
    }

    public function down(): void
    {
        throw new RuntimeException('Refund-request records are auditable and the migration is forward-only.');
    }
};
