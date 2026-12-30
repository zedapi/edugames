<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organization_licence_entries')) {
            Schema::create('organization_licence_entries', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('organization_subscription_id');
                $table->string('kind', 16);
                $table->unsignedTinyInteger('part')->default(1);
                $table->unsignedBigInteger('payment_id')->nullable();
                $table->unsignedBigInteger('organization_invoice_id')->nullable();
                $table->unsignedBigInteger('granted_by_admin_id')->nullable();
                $table->string('grant_key', 64)->nullable();
                $table->string('received_via', 16)->nullable();
                $table->unsignedSmallInteger('seats');
                $table->unsignedSmallInteger('months')->nullable();
                $table->unsignedBigInteger('unit_price_minor')->default(0);
                $table->unsignedBigInteger('total_price_minor')->default(0);
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('ends_at')->nullable();
                $table->string('status', 16);
                $table->string('reason', 64)->nullable();
                $table->timestamp('applied_at')->nullable();
                $table->timestamp('reversed_at')->nullable();
                $table->unsignedBigInteger('decided_by_admin_id')->nullable();
                $table->timestamps();
            });
        }

        $uniques = [
            'org_lic_entries_payment_unique' => ['payment_id', 'kind', 'part'],
            'org_lic_entries_invoice_unique' => ['organization_invoice_id', 'kind', 'part'],
            'org_lic_entries_grant_unique' => ['grant_key'],
        ];

        foreach ($uniques as $name => $columns) {
            $this->addUnlessPresent($name, fn (Blueprint $table) => $table->unique($columns, $name));
        }

        $indexes = [
            'org_lic_entries_term_idx' => ['organization_subscription_id', 'status', 'kind', 'ends_at'],
            'org_lic_entries_review_idx' => ['status', 'reason'],
        ];

        foreach ($indexes as $name => $columns) {
            $this->addUnlessPresent($name, fn (Blueprint $table) => $table->index($columns, $name));
        }

        $foreigns = [
            'org_lic_entries_sub_fk' => ['organization_subscription_id', 'organization_subscriptions', 'restrict'],
            'org_lic_entries_payment_fk' => ['payment_id', 'payments', 'restrict'],
            'org_lic_entries_invoice_fk' => ['organization_invoice_id', 'organization_invoices', 'restrict'],
            'org_lic_entries_granter_fk' => ['granted_by_admin_id', 'users', 'set null'],
            'org_lic_entries_decider_fk' => ['decided_by_admin_id', 'users', 'set null'],
        ];
        // SQLite keeps no names of foreign keys, so they are told apart by their column.
        $present = array_merge([], ...array_column(Schema::getForeignKeys('organization_licence_entries'), 'columns'));

        foreach ($foreigns as $name => [$column, $parent, $onDelete]) {
            if (! in_array($column, $present, true)) {
                Schema::table('organization_licence_entries', fn (Blueprint $table) => $table
                    ->foreign($column, $name)->references('id')->on($parent)->onDelete($onDelete));
            }
        }
    }

    private function addUnlessPresent(string $index, Closure $add): void
    {
        if (! Schema::hasIndex('organization_licence_entries', $index)) {
            Schema::table('organization_licence_entries', $add);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The organization licence entry migration is forward-only and cannot be rolled back.');
    }
};
