<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function usersIndexNames(): array
{
    return collect(Schema::getIndexes('users'))
        ->map(fn (array $index): string => (string) ($index['name'] ?? ''))
        ->all();
}

it('puts the referral code unique index back when the first migration left none', function (): void {
    $migration = require base_path('database/migrations/2026_12_21_120000_ensure_users_referral_code_unique.php');

    expect(usersIndexNames())->toContain('users_referral_code_unique');

    Schema::table('users', function (Blueprint $table): void {
        $table->dropUnique('users_referral_code_unique');
    });

    expect(usersIndexNames())->not->toContain('users_referral_code_unique')
        ->and(Schema::hasColumn('users', 'referral_code'))->toBeTrue();

    $migration->up();

    expect(usersIndexNames())->toContain('users_referral_code_unique');

    $migration->up();

    expect(collect(usersIndexNames())->filter(fn (string $name): bool => $name === 'users_referral_code_unique')->count())
        ->toBe(1);
});
