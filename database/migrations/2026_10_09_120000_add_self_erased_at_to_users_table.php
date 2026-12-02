<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || Schema::hasColumn('users', 'self_erased_at')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('self_erased_at')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The self-erasure marker is forward-only: dropping it would let an admin restore an account its owner erased.');
    }
};
