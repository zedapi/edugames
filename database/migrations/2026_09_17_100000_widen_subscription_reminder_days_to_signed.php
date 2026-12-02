<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `days` counted only forward — days remaining before the period ends — so an
     * unsigned column held every value it could take. The post-expiry win-back
     * sequence (O-28) counts the other way, and an unsigned column would either
     * reject `-1` or fold it onto `0`, which is the "ends today" reminder and
     * already claimed for the same period. Widening to signed is what lets the two
     * directions share one claim table and one unique key.
     */
    public function up(): void
    {
        if (! Schema::hasTable('subscription_reminder_sends')
            || ! Schema::hasColumn('subscription_reminder_sends', 'days')) {
            return;
        }

        Schema::table('subscription_reminder_sends', function (Blueprint $table): void {
            $table->smallInteger('days')->change();
        });
    }

    /**
     * Forward-only, unconditionally. A row-count guard passes on the whole first day after
     * deploy, before any win-back has been claimed, and narrowing back then leaves the new
     * writer inserting negative offsets into an unsigned column — where MySQL's `IGNORE`
     * clamps them to 0 and reports success, consuming the day-0 claim and sending the wrong
     * notice. That is the failure this migration exists to remove, so `down()` never re-opens it.
     */
    public function down(): void
    {
        throw new RuntimeException(
            'The subscription-reminder signedness migration is forward-only and cannot be rolled back.'
        );
    }
};
