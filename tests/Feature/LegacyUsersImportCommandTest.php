<?php

use App\Models\User;
use App\Support\LegacyUsersSqlImporter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->legacyUsersSqlPath = storage_path('framework/testing/legacy-users-'.Str::uuid().'.sql');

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

it('restores the social accounts table when the baseline table is missing', function (): void {
    Schema::dropIfExists('social_accounts');

    $migration = require database_path('migrations/2026_07_05_140000_restore_social_accounts_table.php');
    $migration->up();
    $migration->up();

    expect(Schema::hasColumns('social_accounts', [
        'id',
        'user_id',
        'provider',
        'provider_id',
        'email',
        'profile',
        'created_at',
        'updated_at',
    ]))->toBeTrue();
});

it('restores recognized historical country codes for legacy profiles', function (): void {
    DB::table('countries')->whereIn('code', ['AN', 'CS'])->delete();

    $migration = require database_path('migrations/2026_07_05_141000_add_legacy_country_codes.php');
    $migration->up();
    $migration->up();

    expect(DB::table('countries')->where('code', 'AN')->value('name'))->toBe('Netherlands Antilles (legacy)')
        ->and(DB::table('countries')->where('code', 'CS')->value('name'))->toBe('Serbia and Montenegro (legacy)');
});

it('previews normalized legacy users without writing or exposing pii', function (): void {
    $importer = new LegacyUsersSqlImporter(
        $this->legacyUsersSqlPath,
        CarbonImmutable::parse('2026-07-05 12:00:00', 'Asia/Tashkent'),
    );

    $report = $importer->preview();

    expect($report['users']['total'])->toBe(7)
        ->and($report['users']['synthetic_emails'])->toBe(3)
        ->and($report['users']['synthetic_usernames'])->toBe(0)
        ->and($report['users']['duplicate_emails'])->toBe(1)
        ->and($report['users']['duplicate_usernames'])->toBe(0)
        ->and($report['users']['invalid_emails'])->toBe(0)
        ->and($report['users']['missing_usernames'])->toBe(0)
        ->and($report['profiles']['with_country'])->toBe(6)
        ->and($report['profiles']['without_country'])->toBe(1)
        ->and($report['profiles']['total'])->toBe(6)
        ->and($report['social_accounts']['missing_google_sub'])->toBe(1)
        ->and($report['subscriptions']['skipped_free'])->toBe(2)
        ->and(DB::table('users')->count())->toBe(0)
        ->and(json_encode($report, JSON_THROW_ON_ERROR))->not->toContain('gwithsub@example.com')
        ->not->toContain('$2y$10$hash');
});

it('fails preview when the target schema misses the social account import contract', function (): void {
    Schema::dropIfExists('social_accounts');
    Schema::create('social_accounts', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('user_id')->constrained()->cascadeOnDelete();
        $table->string('provider', 40);
        $table->string('provider_id');
        $table->string('email')->nullable();
    });

    $importer = new LegacyUsersSqlImporter(
        $this->legacyUsersSqlPath,
        CarbonImmutable::parse('2026-07-05 12:00:00', 'Asia/Tashkent'),
    );

    expect(fn () => $importer->preview())
        ->toThrow(RuntimeException::class, 'Target table social_accounts is missing its required import contract.');
});

it('treats a malformed legacy email as invalid and synthesizes a safe placeholder', function (): void {
    $path = storage_path('framework/testing/legacy-invalid-'.Str::uuid().'.sql');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<'SQL'
INSERT INTO `users` (`id`, `name`, `username`, `email`, `email_verified_at`, `last_login_at`, `last_login_ip`, `password_changed_at`, `password_hash`, `auth_provider`, `google_sub`, `role`, `plan_id`, `subscription_start`, `subscription_end`, `created_at`, `updated_at`) VALUES
(1, 'Bad Email', 'bademail', 'not-an-email', '2026-01-01 00:00:00', NULL, NULL, NULL, '$2y$10$hashbad', 'password', NULL, 'user', 6, NULL, NULL, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
SQL);

    $importer = new LegacyUsersSqlImporter(
        $path,
        CarbonImmutable::parse('2026-07-05 12:00:00', 'Asia/Tashkent'),
    );

    $report = $importer->preview();
    $importer->apply();
    File::delete($path);

    expect($report['users']['invalid_emails'])->toBe(1)
        ->and($report['users']['missing_emails'])->toBe(0)
        ->and($report['users']['synthetic_emails'])->toBe(1)
        ->and(DB::table('users')->where('id', 1)->value('email'))->toBe('imported-user-1@users.edugames.invalid')
        ->and(DB::table('users')->where('id', 1)->value('email_verified_at'))->toBeNull();
});

it('imports a google row without a subject as an email account and lower-cases the username', function (): void {
    $path = storage_path('framework/testing/legacy-nosub-'.Str::uuid().'.sql');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<'SQL'
INSERT INTO `users` (`id`, `name`, `username`, `email`, `email_verified_at`, `last_login_at`, `last_login_ip`, `password_changed_at`, `password_hash`, `auth_provider`, `google_sub`, `role`, `plan_id`, `subscription_start`, `subscription_end`, `created_at`, `updated_at`) VALUES
(1, 'No Subject', 'MixedCase', 'nosub@example.com', '2026-01-01 00:00:00', NULL, NULL, NULL, '$2y$10$hashnosub', 'google', NULL, 'user', 6, NULL, NULL, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
SQL);

    $importer = new LegacyUsersSqlImporter(
        $path,
        CarbonImmutable::parse('2026-07-05 12:00:00', 'Asia/Tashkent'),
    );

    $report = $importer->preview();
    $importer->apply();
    File::delete($path);

    expect($report['social_accounts']['missing_google_sub'])->toBe(1)
        ->and($report['social_accounts']['created'])->toBe(0)
        ->and($report['users']['email_registered'])->toBe(1)
        ->and($report['users']['google_registered'])->toBe(0)
        ->and(DB::table('users')->where('id', 1)->value('registered_via'))->toBe('email')
        ->and(DB::table('users')->where('id', 1)->value('username'))->toBe('mixedcase')
        ->and(DB::table('social_accounts')->count())->toBe(0);
});

it('synthesizes deterministic usernames for blank and duplicate legacy usernames', function (): void {
    $path = storage_path('framework/testing/legacy-duplicate-usernames-'.Str::uuid().'.sql');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<'SQL'
INSERT INTO `users` (`id`, `name`, `username`, `email`, `email_verified_at`, `last_login_at`, `last_login_ip`, `password_changed_at`, `password_hash`, `auth_provider`, `google_sub`, `role`, `plan_id`, `subscription_start`, `subscription_end`, `created_at`, `updated_at`) VALUES
(1, 'First User', 'sameuser', 'first@example.com', NULL, NULL, NULL, NULL, '$2y$10$hash1', 'password', NULL, 'user', 6, NULL, NULL, '2026-01-01 00:00:00', '2026-01-01 00:00:00'),
(2, 'Second User', 'sameuser', 'second@example.com', NULL, NULL, NULL, NULL, '$2y$10$hash2', 'password', NULL, 'user', 6, NULL, NULL, '2026-01-01 00:00:00', '2026-01-01 00:00:00'),
(3, 'Blank Username', '', 'blank@example.com', NULL, NULL, NULL, NULL, '$2y$10$hash3', 'password', NULL, 'user', 6, NULL, NULL, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
SQL);

    $importer = new LegacyUsersSqlImporter(
        $path,
        CarbonImmutable::parse('2026-07-05 12:00:00', 'Asia/Tashkent'),
    );

    $report = $importer->preview();
    $importer->apply();
    File::delete($path);

    expect($report['users']['synthetic_usernames'])->toBe(2)
        ->and($report['users']['duplicate_usernames'])->toBe(1)
        ->and($report['users']['missing_usernames'])->toBe(1)
        ->and(DB::table('users')->where('id', 1)->value('username'))->toBe('sameuser')
        ->and(DB::table('users')->where('id', 2)->value('username'))->toBe('imported-user-2')
        ->and(DB::table('users')->where('id', 3)->value('username'))->toBe('imported-user-3');
});

it('imports legacy identities profiles and subscriptions without changing user ids or hashes', function (): void {
    $importer = new LegacyUsersSqlImporter(
        $this->legacyUsersSqlPath,
        CarbonImmutable::parse('2026-07-05 12:00:00', 'Asia/Tashkent'),
    );

    $report = $importer->apply();

    expect(DB::table('users')->orderBy('id')->pluck('id')->all())->toBe([1, 2, 3, 4, 5, 6, 7])
        ->and(DB::table('users')->where('id', 2)->value('password'))->toBe('$2y$10$hash2')
        ->and(DB::table('users')->where('id', 2)->value('registered_via'))->toBe('google')
        ->and(DB::table('users')->where('id', 3)->value('registered_via'))->toBe('email')
        ->and(DB::table('users')->where('id', 1)->value('locale'))->toBe('uz')
        ->and(DB::table('users')->where('id', 2)->value('locale'))->toBe('de')
        ->and(DB::table('users')->where('id', 3)->value('locale'))->toBe('uz')
        ->and(DB::table('users')->where('id', 4)->value('locale'))->toBe('es')
        ->and(DB::table('users')->where('id', 5)->value('locale'))->toBe('ru')
        ->and(DB::table('users')->where('id', 6)->value('locale'))->toBe('de')
        ->and(DB::table('users')->where('id', 7)->value('locale'))->toBe('es')
        ->and(DB::table('users')->where('id', 1)->value('email'))->toBe('imported-user-1@users.edugames.invalid')
        ->and(DB::table('users')->where('id', 4)->value('email'))->toBe('imported-user-4@users.edugames.invalid')
        ->and(DB::table('users')->where('id', 5)->value('email'))->toBe('imported-user-5@users.edugames.invalid')
        ->and(Schema::hasColumn('users', 'last_login_ip'))->toBeFalse()
        ->and(DB::table('profiles')->count())->toBe(6)
        ->and(DB::table('profiles')->where('user_id', 1)->exists())->toBeFalse()
        ->and(DB::table('profiles')->where('user_id', 2)->value('country_id'))
        ->toBe(DB::table('countries')->where('code', 'DE')->value('id'))
        ->and(DB::table('social_accounts')->where([
            'user_id' => 2,
            'provider' => 'google',
            'provider_id' => 'google-sub-2',
        ])->exists())->toBeTrue()
        ->and(DB::table('social_accounts')->count())->toBe(1)
        ->and(DB::table('subscriptions')->whereIn('user_id', [2, 3])->count())->toBe(0)
        ->and(DB::table('subscriptions')->where('user_id', 5)->value('plan_id'))
        ->toBe(DB::table('plans')->where('code', 'plus')->value('id'))
        ->and(DB::table('subscriptions')->where('user_id', 6)->value('status'))->toBe('expired')
        ->and(DB::table('subscriptions')->where('user_id', 7)->exists())->toBeFalse()
        ->and(DB::table('model_has_roles')->count())->toBe(0)
        ->and($report['subscriptions']['total'])->toBe(2)
        ->and($report['subscriptions']['skipped_dateless_paid'])->toBe(1);
});

it('rejects a non empty target without partial writes', function (): void {
    User::factory()->create([
        'id' => 99,
        'username' => 'existing-user',
        'email' => 'existing@example.com',
    ]);
    $importer = new LegacyUsersSqlImporter(
        $this->legacyUsersSqlPath,
        CarbonImmutable::parse('2026-07-05 12:00:00', 'Asia/Tashkent'),
    );

    expect(fn () => $importer->apply())
        ->toThrow(RuntimeException::class, 'Target table users must be empty');

    expect(DB::table('users')->count())->toBe(1)
        ->and(DB::table('users')->where('id', 2)->exists())->toBeFalse()
        ->and(DB::table('profiles')->where('user_id', 2)->exists())->toBeFalse()
        ->and(DB::table('subscriptions')->exists())->toBeFalse();
});

it('imports only missing legacy users without changing existing users', function (): void {
    User::factory()->create([
        'id' => 1,
        'name' => 'Current User',
        'username' => 'current-user',
        'email' => 'current@example.com',
    ]);
    DB::table('users')->where('id', 1)->update(['password' => 'current-password-hash']);

    $importer = new LegacyUsersSqlImporter(
        $this->legacyUsersSqlPath,
        CarbonImmutable::parse('2026-07-05 12:00:00', 'Asia/Tashkent'),
    );

    $report = $importer->applyMissing();

    expect($report['users']['existing'])->toBe(1)
        ->and($report['users']['inserted'])->toBe(6)
        ->and(DB::table('users')->count())->toBe(7)
        ->and(DB::table('users')->where('id', 1)->value('email'))->toBe('current@example.com')
        ->and(DB::table('users')->where('id', 1)->value('password'))->toBe('current-password-hash')
        ->and(DB::table('users')->where('id', 2)->value('registered_via'))->toBe('google')
        ->and(DB::table('profiles')->where('user_id', 1)->exists())->toBeFalse()
        ->and(DB::table('profiles')->where('user_id', 2)->exists())->toBeTrue()
        ->and(DB::table('social_accounts')->where('user_id', 2)->exists())->toBeTrue();
});

it('previews by default and writes only with apply', function (): void {
    $this->artisan('legacy:import-users', ['source' => $this->legacyUsersSqlPath])
        ->expectsOutputToContain('PREVIEW')
        ->assertSuccessful();

    expect(DB::table('users')->count())->toBe(0);

    $this->artisan('legacy:import-users', [
        'source' => $this->legacyUsersSqlPath,
        '--apply' => true,
    ])
        ->expectsOutputToContain('APPLIED')
        ->assertSuccessful();

    expect(DB::table('users')->count())->toBe(7);
});

it('fails safely when the source file is not readable', function (): void {
    $this->artisan('legacy:import-users', ['source' => 'tmp/users_for_migrate/missing.sql'])
        ->expectsOutputToContain('Legacy users SQL dump is not readable.')
        ->assertFailed();

    expect(DB::table('users')->count())->toBe(0);
});
