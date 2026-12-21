<?php

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function referralCodeIndexes(): array
{
    return collect(Schema::getIndexes('users'))
        ->filter(fn (array $index): bool => (string) ($index['name'] ?? '') === 'users_referral_code_unique')
        ->values()
        ->all();
}

it('puts the referral code unique index back when the first migration left none', function (): void {
    $migration = require base_path('database/migrations/2026_12_21_120000_ensure_users_referral_code_unique.php');

    expect(referralCodeIndexes())->toHaveCount(1);

    Schema::table('users', function (Blueprint $table): void {
        $table->dropUnique('users_referral_code_unique');
    });

    expect(referralCodeIndexes())->toHaveCount(0)
        ->and(Schema::hasColumn('users', 'referral_code'))->toBeTrue();

    User::factory()->create(['referral_code' => 'DUPLICATE1']);
    $duplicate = User::factory()->create(['referral_code' => 'DUPLICATE1']);

    expect(fn () => $migration->up())->toThrow(QueryException::class);

    $duplicate->forceDelete();

    $migration->up();

    $indexes = referralCodeIndexes();

    expect($indexes)->toHaveCount(1)
        ->and($indexes[0]['unique'])->toBeTrue();

    expect(fn () => User::factory()->create(['referral_code' => 'DUPLICATE1']))
        ->toThrow(QueryException::class);

    $migration->up();

    expect(referralCodeIndexes())->toHaveCount(1);
});
