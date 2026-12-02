<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_transactions') && ! Schema::hasColumn('payment_transactions', 'fee_returned')) {
            Schema::table('payment_transactions', function (Blueprint $table): void {
                $table->boolean('fee_returned')->default(false)->after('amount_minor');
            });
        }

        if (! Schema::hasTable('payments') || Schema::hasColumn('payments', 'net_minor')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table): void {
            $table->bigInteger('gross_minor')->nullable()->after('amount_minor');
            $table->bigInteger('tax_minor')->nullable()->after('gross_minor');
            $table->bigInteger('fee_minor')->nullable()->after('tax_minor');
            $table->bigInteger('net_minor')->nullable()->after('fee_minor');
            $table->json('settlement')->nullable()->after('net_minor');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('payment_transactions') && Schema::hasColumn('payment_transactions', 'fee_returned')) {
            Schema::table('payment_transactions', function (Blueprint $table): void {
                $table->dropColumn('fee_returned');
            });
        }

        if (! Schema::hasTable('payments') || ! Schema::hasColumn('payments', 'net_minor')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropColumn(['gross_minor', 'tax_minor', 'fee_minor', 'net_minor', 'settlement']);
        });
    }
};
