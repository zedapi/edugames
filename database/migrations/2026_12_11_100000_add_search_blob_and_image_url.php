<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('search_documents', function (Blueprint $table): void {
            $table->longText('search_blob')->nullable();
            $table->text('search_title')->nullable();
            $table->string('image_url', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('search_documents', function (Blueprint $table): void {
            $table->dropColumn(['search_blob', 'search_title', 'image_url']);
        });
    }
};
