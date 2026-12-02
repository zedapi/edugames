<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            if (! Schema::hasColumn('plans', 'is_team')) {
                $table->boolean('is_team')->default(false)->after('is_recommended');
            }

            if (! Schema::hasColumn('plans', 'seat_min')) {
                $table->unsignedSmallInteger('seat_min')->default(1)->after('is_team');
            }

            if (! Schema::hasColumn('plans', 'seat_max')) {
                $table->unsignedSmallInteger('seat_max')->nullable()->after('seat_min');
            }
        });

        if (! $this->hasIndex('plans', 'plans_is_team_idx')) {
            Schema::table('plans', function (Blueprint $table): void {
                $table->index(['is_team', 'is_active', 'is_public'], 'plans_is_team_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The organization seat-plan migration is forward-only and cannot be rolled back.');
    }

    private function hasIndex(string $table, string $index): bool
    {
        return collect(Schema::getIndexes($table))
            ->contains(fn (array $definition): bool => ($definition['name'] ?? null) === $index);
    }
};
