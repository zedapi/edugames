<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('announcements')) {
            Schema::create('announcements', function (Blueprint $table): void {
                $table->id();
                $table->string('type', 20)->default('info');
                $table->json('title');
                $table->json('body')->nullable();
                $table->string('link_url')->nullable();
                $table->json('link_label')->nullable();
                $table->boolean('is_active')->default(false);
                $table->boolean('is_dismissible')->default(true);
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('ends_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['is_active', 'starts_at', 'ends_at'], 'announcements_visibility_idx');
            });
        }

        if (! Schema::hasTable('announcement_dismissals')) {
            Schema::create('announcement_dismissals', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('announcement_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->timestamp('dismissed_at');

                $table->unique(['announcement_id', 'user_id'], 'announcement_dismissals_unique');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The announcements migration is forward-only and cannot be rolled back.');
    }
};
