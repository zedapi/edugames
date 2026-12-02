<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A licence reminder claims a row keyed on `organization_subscription_id`, and
     * `subscription_id` must be null on it: the personal unique index groups on that
     * column, so a shared placeholder value would let one school's reminder block
     * every other school expiring on the same date. Loosening the column is the only
     * way both claims can coexist in one table.
     */
    public function up(): void
    {
        Schema::table('subscription_reminder_sends', function (Blueprint $table): void {
            $table->unsignedBigInteger('subscription_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The reminder-claim nullability migration is forward-only and cannot be rolled back.');
    }
};
