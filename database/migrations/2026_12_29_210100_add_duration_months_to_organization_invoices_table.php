<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('organization_invoices', 'duration_months')) {
            return;
        }

        Schema::table('organization_invoices', function (Blueprint $table): void {
            $table->unsignedSmallInteger('duration_months')->nullable()->after('seats');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The organization invoice term column is forward-only and cannot be rolled back.');
    }
};
