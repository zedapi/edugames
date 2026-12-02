<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('education_subjects', function (Blueprint $table): void {
            if (! Schema::hasColumn('education_subjects', 'name_de')) {
                $table->string('name_de')->nullable()->after('name_en');
            }

            if (! Schema::hasColumn('education_subjects', 'name_es')) {
                $table->string('name_es')->nullable()->after('name_de');
            }
        });
    }

    public function down(): void
    {
        Schema::table('education_subjects', function (Blueprint $table): void {
            $table->dropColumn(['name_de', 'name_es']);
        });
    }
};
