<?php

use App\Support\EducationCatalogCorrections;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    public function up(): void
    {
        Log::info('Education catalog corrections applied.', app(EducationCatalogCorrections::class)->apply());
    }

    public function down(): void {}
};
