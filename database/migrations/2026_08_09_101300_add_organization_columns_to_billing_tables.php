<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each statement carries its own guard. A block guarded only on its first
        // column would be skipped whole on a re-run after a partial failure, leaving
        // the index or the unique key permanently uncreated.
        foreach (['payment_intents', 'payments'] as $table) {
            if (! Schema::hasColumn($table, 'organization_subscription_id')) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->unsignedBigInteger('organization_subscription_id')->nullable()->after('subscription_id');
                });
            }

            if (! Schema::hasColumn($table, 'seats')) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->unsignedSmallInteger('seats')->nullable()->after('organization_subscription_id');
                });
            }

            $index = $table.'_org_sub_idx';

            if (! Schema::hasIndex($table, $index)) {
                Schema::table($table, function (Blueprint $blueprint) use ($index): void {
                    $blueprint->index('organization_subscription_id', $index);
                });
            }
        }

        if (! Schema::hasColumn('subscription_reminder_sends', 'organization_subscription_id')) {
            Schema::table('subscription_reminder_sends', function (Blueprint $table): void {
                $table->unsignedBigInteger('organization_subscription_id')->nullable()->after('subscription_id');
            });
        }

        if (! Schema::hasIndex('subscription_reminder_sends', 'reminder_sends_org_unique')) {
            Schema::table('subscription_reminder_sends', function (Blueprint $table): void {
                // Licence reminders claim their own idempotency key. The column is null
                // on every personal row, and a unique index ignores null groups, so the
                // existing per-subscription claim is untouched.
                $table->unique(
                    ['organization_subscription_id', 'days', 'period_key'],
                    'reminder_sends_org_unique',
                );
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The organization billing-column migration is forward-only and cannot be rolled back.');
    }
};
