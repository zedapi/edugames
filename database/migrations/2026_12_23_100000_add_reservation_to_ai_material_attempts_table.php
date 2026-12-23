<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ai_material_attempts', 'feature_usage_id')) {
            Schema::table('ai_material_attempts', function (Blueprint $table): void {
                $table->unsignedBigInteger('feature_usage_id')->nullable()->after('quota_refunded_at')->instant();
            });
        }

        if (! Schema::hasColumn('ai_material_attempts', 'usage_unit')) {
            Schema::table('ai_material_attempts', function (Blueprint $table): void {
                $table->string('usage_unit', 8)->nullable()->after('feature_usage_id')->instant();
            });
        }
    }

    public function down(): void
    {
        foreach (['usage_unit', 'feature_usage_id'] as $column) {
            if (Schema::hasColumn('ai_material_attempts', $column)) {
                Schema::table('ai_material_attempts', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
