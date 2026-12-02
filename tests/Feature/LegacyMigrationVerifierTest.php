<?php

use App\Models\User;
use App\Support\LegacyMigrationVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('counts only dump country-preference users for imported profile coverage', function (): void {
    $path = storage_path('framework/testing/legacy-verifier-'.Str::uuid().'.sql');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<'SQL'
INSERT INTO `users` (`id`, `name`, `username`, `email`, `email_verified_at`, `last_login_at`, `last_login_ip`, `password_changed_at`, `password_hash`, `auth_provider`, `google_sub`, `role`, `plan_id`, `subscription_start`, `subscription_end`, `created_at`, `updated_at`) VALUES
(1, 'First User', 'first-user', 'first@example.test', NULL, NULL, NULL, NULL, '$2y$10$hash1', 'password', NULL, 'user', 6, NULL, NULL, '2026-01-01 00:00:00', '2026-01-01 00:00:00'),
(2, 'Second User', 'second-user', 'second@example.test', NULL, NULL, NULL, NULL, '$2y$10$hash2', 'password', NULL, 'user', 6, NULL, NULL, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `user_country_preferences` (`user_id`, `country_code`, `created_at`, `updated_at`) VALUES
(1, 'UZ', '2026-01-01 00:00:00', '2026-01-01 00:00:00');
SQL);

    try {
        User::factory()->create(['id' => 1, 'email' => 'first@example.test', 'username' => 'first-user']);
        User::factory()->create(['id' => 2, 'email' => 'second@example.test', 'username' => 'second-user']);

        DB::table('profiles')->insert([
            [
                'user_id' => 1,
                'country_id' => DB::table('countries')->where('code', 'UZ')->value('id'),
                'created_at' => '2026-01-01 00:00:00',
                'updated_at' => '2026-01-01 00:00:00',
            ],
            [
                'user_id' => 2,
                'country_id' => DB::table('countries')->where('code', 'US')->value('id'),
                'created_at' => '2026-09-03 00:19:21',
                'updated_at' => '2026-09-03 00:19:34',
            ],
        ]);

        $report = LegacyMigrationVerifier::make($path)->verify();
        $profiles = collect($report['coverage'])->firstWhere('domain', 'profiles');

        expect($profiles['database'])->toBe(1)
            ->and($profiles['status'])->toBe('OK');
    } finally {
        File::delete($path);
    }
});
