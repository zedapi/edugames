<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->legacyUsersSqlPath = storage_path('framework/testing/legacy-missing-users-'.Str::uuid().'.sql');

    File::ensureDirectoryExists(dirname($this->legacyUsersSqlPath));
    File::put(
        $this->legacyUsersSqlPath,
        File::get(base_path('tests/Fixtures/legacy-users/users.sql'))
        .PHP_EOL
        .File::get(base_path('tests/Fixtures/legacy-users/user_country_preferences.sql')),
    );
});

afterEach(function (): void {
    File::delete($this->legacyUsersSqlPath);
});

it('imports missing users through the non destructive legacy command', function (): void {
    User::factory()->create([
        'id' => 1,
        'name' => 'Current User',
        'username' => 'current-user',
        'email' => 'current@example.com',
    ]);

    $this->artisan('legacy:import-missing', [
        '--source' => $this->legacyUsersSqlPath,
        '--only' => ['users'],
        '--apply' => true,
    ])
        ->expectsOutputToContain('APPLIED')
        ->assertSuccessful();

    expect(DB::table('users')->count())->toBe(7)
        ->and(DB::table('users')->where('id', 1)->value('email'))->toBe('current@example.com')
        ->and(DB::table('users')->where('id', 2)->exists())->toBeTrue();
});

it('runs tug content through the non destructive legacy command', function (): void {
    User::factory()->create([
        'id' => 5,
        'name' => 'Owner Five',
        'username' => 'owner-five',
        'email' => 'owner-five@example.com',
        'locale' => 'uz',
    ]);
    User::factory()->create([
        'id' => 6,
        'name' => 'Owner Six',
        'username' => 'owner-six',
        'email' => 'owner-six@example.com',
        'locale' => 'ru',
    ]);

    $path = base_path('tests/Fixtures/legacy-content/edugames.sql');

    $this->artisan('legacy:import-missing', [
        '--source' => $path,
        '--only' => ['tug-content'],
        '--apply' => true,
    ])->assertSuccessful();

    $setId = DB::table('content_sets')->value('id');
    DB::table('content_sets')->where('id', $setId)->update(['title' => 'Current title']);
    DB::table('content_items')->where('set_id', $setId)->delete();

    $this->artisan('legacy:import-missing', [
        '--source' => $path,
        '--only' => ['tug-content'],
        '--apply' => true,
    ])->assertSuccessful();

    expect(DB::table('content_sets')->where('id', $setId)->value('title'))->toBe('Current title')
        ->and(DB::table('content_items')->where('set_id', $setId)->count())->toBe(0);
});
