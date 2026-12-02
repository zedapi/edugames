<?php

use App\Models\Country;
use App\Models\Profile;
use App\Models\User;
use App\Services\Auth\IpLocationService;
use App\Services\Profile\ProfileCountryBackfill;
use App\Support\LegacySqlDumpReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $GLOBALS['country_backfill_files'] = [];

    foreach (['UZ' => 'Uzbekistan', 'KZ' => 'Kazakhstan', 'DE' => 'Germany', 'IN' => 'India', 'US' => 'United States'] as $code => $name) {
        Country::query()->firstOrCreate(['code' => $code], ['name' => $name]);
    }

    app()->instance(IpLocationService::class, new class extends IpLocationService
    {
        private const MAP = [
            '213.230.1.1' => 'UZ',
            '213.230.2.2' => 'UZ',
            '95.56.1.1' => 'KZ',
            '88.1.1.1' => 'DE',
            '49.1.1.1' => 'IN',
            '8.8.8.8' => 'US',
            '185.1.1.1' => 'QQ',
        ];

        public function details(string $ipAddress): array
        {
            $ip = trim($ipAddress);
            $valid = filter_var($ip, FILTER_VALIDATE_IP) !== false;
            $public = $valid && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;

            return [
                'ip' => $ip,
                'is_valid' => $valid,
                'is_public' => $public,
                'country_code' => $public ? (self::MAP[$ip] ?? null) : null,
            ];
        }
    });
});

afterEach(function (): void {
    foreach ($GLOBALS['country_backfill_files'] ?? [] as $path) {
        @unlink($path);
    }
});

function countryBackfillPath(string $suffix): string
{
    $path = sys_get_temp_dir().'/country-backfill-'.bin2hex(random_bytes(6)).$suffix;
    $GLOBALS['country_backfill_files'][] = $path;

    return $path;
}

function countryBackfillSql(mixed $value): string
{
    return $value === null ? 'NULL' : (is_int($value) ? (string) $value : "'".addslashes((string) $value)."'");
}

/**
 * @param  list<array{id: int, created_at: string, last_login_ip?: string|null, last_login_at?: string|null}>  $users
 * @param  list<array{user_id: int, ip: string, status: string, created_at: string}>  $logins
 */
function countryBackfillDump(array $users, array $logins = []): string
{
    $userRows = array_map(fn (array $user): string => '('.implode(', ', array_map('countryBackfillSql', [
        $user['id'], 'Legacy '.$user['id'], 'legacy'.$user['id'], 'legacy'.$user['id'].'@example.test', null,
        $user['last_login_at'] ?? null, $user['last_login_ip'] ?? null, null, 'hash', 'local', null, 'user', 1,
        null, null, $user['created_at'], $user['created_at'],
    ])).')', $users);

    $loginRows = array_map(fn (array $login, int $index): string => '('.implode(', ', array_map('countryBackfillSql', [
        $index + 1, $login['user_id'], 'legacy'.$login['user_id'], $login['ip'], 'UA', 'desktop', $login['status'], $login['created_at'],
    ])).')', $logins, array_keys($logins));

    $sql = "INSERT INTO `users` (`id`, `name`, `username`, `email`, `email_verified_at`, `last_login_at`, `last_login_ip`, `password_changed_at`, `password_hash`, `auth_provider`, `google_sub`, `role`, `plan_id`, `subscription_start`, `subscription_end`, `created_at`, `updated_at`) VALUES\n"
        .implode(",\n", $userRows).";\n";

    if ($loginRows !== []) {
        $sql .= "INSERT INTO `login_logs` (`id`, `user_id`, `username`, `ip_address`, `user_agent`, `device`, `status`, `created_at`) VALUES\n"
            .implode(",\n", $loginRows).";\n";
    }

    $path = countryBackfillPath('.sql');
    file_put_contents($path, $sql);

    return $path;
}

function countryBackfillUser(string $createdAt = '2026-01-10 09:00:00', array $attributes = []): User
{
    return User::factory()->create(['created_at' => $createdAt, ...$attributes]);
}

function countryBackfillConsent(User $user, string $ip, string $acceptedAt): void
{
    DB::table('user_consents')->insert([
        'user_id' => $user->getKey(),
        'document' => 'terms',
        'version' => 'v-'.bin2hex(random_bytes(3)),
        'accepted_at' => $acceptedAt,
        'accepted_via' => 'registration',
        'locale' => 'uz',
        'ip' => $ip,
        'created_at' => $acceptedAt,
        'updated_at' => $acceptedAt,
    ]);
}

function countryBackfillCountryOf(User $user): ?string
{
    return Profile::query()->where('user_id', $user->getKey())->first()?->country?->code;
}

/**
 * @return list<array<string, string>>
 */
function countryBackfillLedger(string $path): array
{
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $header = explode("\t", (string) array_shift($lines));

    return array_map(fn (string $line): array => array_combine($header, explode("\t", $line)), $lines);
}

function countryBackfillRun(array $options, bool $confirm = true): mixed
{
    $expected = $options['__expect'] ?? null;
    unset($options['__expect']);
    $command = test()->artisan('profiles:backfill-country', $options);

    if ($expected !== null) {
        $command->expectsConfirmation(
            isset($options['--revert']) ? 'Clear the country of up to '.$expected.' profile(s) this ledger filled?' : 'Write a country to '.$expected.' profile(s)?',
            $confirm ? 'yes' : 'no',
        );
    }

    return $command;
}

it('reports without writing anything and records every profile without a country in the ledger', function (): void {
    $withoutProfile = countryBackfillUser();
    $emptyProfile = countryBackfillUser();
    Profile::query()->create(['user_id' => $emptyProfile->getKey(), 'display_name' => 'Empty']);
    $noIp = countryBackfillUser();
    countryBackfillConsent($withoutProfile, '213.230.1.1', '2026-10-09 10:00:00');
    countryBackfillConsent($emptyProfile, '88.1.1.1', '2026-10-09 10:00:00');
    $ledger = countryBackfillPath('.tsv');

    $this->artisan('profiles:backfill-country', ['--ledger' => $ledger])
        ->expectsOutputToContain('Report only. Nothing was written.')
        ->assertSuccessful();

    expect(Profile::query()->where('user_id', $withoutProfile->getKey())->exists())->toBeFalse()
        ->and(countryBackfillCountryOf($emptyProfile))->toBeNull();

    $rows = collect(countryBackfillLedger($ledger))->keyBy('user_id');
    expect($rows[$withoutProfile->getKey()])->toMatchArray(['country_code' => 'UZ', 'source' => 'consent', 'outcome' => 'would_fill', 'profile_created' => '1'])
        ->and($rows[$emptyProfile->getKey()])->toMatchArray(['country_code' => 'DE', 'outcome' => 'would_fill', 'profile_created' => '0'])
        ->and($rows[$noIp->getKey()])->toMatchArray(['country_code' => '', 'outcome' => 'no_ip']);
    expect(substr(sprintf('%o', fileperms($ledger)), -4))->toBe('0640');
});

it('fills only profiles without a country and never overwrites a chosen one', function (): void {
    $chosen = countryBackfillUser();
    Profile::query()->create(['user_id' => $chosen->getKey(), 'display_name' => 'Chosen', 'country_id' => Country::query()->where('code', 'KZ')->value('id')]);
    countryBackfillConsent($chosen, '213.230.1.1', '2026-10-09 10:00:00');

    $emptyProfile = countryBackfillUser();
    Profile::query()->create(['user_id' => $emptyProfile->getKey(), 'display_name' => 'Empty']);
    countryBackfillConsent($emptyProfile, '88.1.1.1', '2026-10-09 10:00:00');

    $withoutProfile = countryBackfillUser(attributes: ['name' => 'Fresh Teacher']);
    countryBackfillConsent($withoutProfile, '213.230.1.1', '2026-10-09 11:00:00');

    $private = countryBackfillUser();
    countryBackfillConsent($private, '10.0.0.5', '2026-10-09 11:00:00');

    $noIp = countryBackfillUser();
    $ledger = countryBackfillPath('.tsv');

    countryBackfillRun(['--apply' => true, '--ledger' => $ledger, '__expect' => 2])->assertSuccessful();

    expect(countryBackfillCountryOf($chosen))->toBe('KZ')
        ->and(countryBackfillCountryOf($emptyProfile))->toBe('DE')
        ->and(countryBackfillCountryOf($withoutProfile))->toBe('UZ')
        ->and(Profile::query()->where('user_id', $withoutProfile->getKey())->value('display_name'))->toBe('Fresh Teacher')
        ->and(Profile::query()->where('user_id', $private->getKey())->exists())->toBeFalse()
        ->and(Profile::query()->where('user_id', $noIp->getKey())->exists())->toBeFalse();

    $rows = collect(countryBackfillLedger($ledger))->keyBy('user_id');
    expect($rows->has($chosen->getKey()))->toBeFalse()
        ->and($rows[$emptyProfile->getKey()]['outcome'])->toBe('filled')
        ->and($rows[$withoutProfile->getKey()])->toMatchArray(['outcome' => 'filled', 'profile_created' => '1'])
        ->and($rows[$private->getKey()]['outcome'])->toBe('unresolved')
        ->and($rows[$noIp->getKey()]['outcome'])->toBe('no_ip');
});

it('takes the newest geolocatable sign-in, ranks post-cutover sources above the legacy dump and ignores failed sign-ins', function (): void {
    $legacyOnly = countryBackfillUser('2025-12-01 08:00:00');
    $postCutover = countryBackfillUser('2025-12-02 08:00:00');
    $fallback = countryBackfillUser('2025-12-03 08:00:00');
    $sessionUser = countryBackfillUser('2025-12-04 08:00:00');

    $dump = countryBackfillDump([
        ['id' => $legacyOnly->getKey(), 'created_at' => '2025-12-01 08:00:00', 'last_login_ip' => '213.230.1.1', 'last_login_at' => '2026-03-01 10:00:00'],
        ['id' => $postCutover->getKey(), 'created_at' => '2025-12-02 08:00:00', 'last_login_ip' => '88.1.1.1', 'last_login_at' => '2026-10-09 04:00:00'],
        ['id' => $sessionUser->getKey(), 'created_at' => '2025-12-04 08:00:00', 'last_login_ip' => '95.56.1.1', 'last_login_at' => '2026-09-01 10:00:00'],
        ['id' => $fallback->getKey(), 'created_at' => '2025-12-03 08:00:00', 'last_login_ip' => null],
    ], [
        ['user_id' => $legacyOnly->getKey(), 'ip' => '95.56.1.1', 'status' => 'success', 'created_at' => '2026-05-01 10:00:00'],
        ['user_id' => $legacyOnly->getKey(), 'ip' => '49.1.1.1', 'status' => 'failed', 'created_at' => '2026-09-01 10:00:00'],
        ['user_id' => $fallback->getKey(), 'ip' => '88.1.1.1', 'status' => 'success', 'created_at' => '2026-02-01 10:00:00'],
        ['user_id' => $fallback->getKey(), 'ip' => '192.168.1.10', 'status' => 'success', 'created_at' => '2026-09-01 10:00:00'],
    ]);

    countryBackfillConsent($postCutover, '8.8.8.8', '2026-10-09 01:00:00');
    countryBackfillConsent($sessionUser, '88.1.1.1', '2026-10-09 01:00:00');
    DB::table('sessions')->insert([
        'id' => 'session-'.bin2hex(random_bytes(4)),
        'user_id' => $sessionUser->getKey(),
        'ip_address' => '213.230.2.2',
        'user_agent' => 'UA',
        'payload' => '',
        'last_activity' => now()->setDate(2026, 10, 10)->setTime(12, 0)->getTimestamp(),
    ]);

    countryBackfillRun(['--apply' => true, '--legacy-dump' => $dump, '--ledger' => countryBackfillPath('.tsv'), '__expect' => 4])->assertSuccessful();

    expect(countryBackfillCountryOf($legacyOnly))->toBe('KZ')
        ->and(countryBackfillCountryOf($postCutover))->toBe('US')
        ->and(countryBackfillCountryOf($sessionUser))->toBe('UZ')
        ->and(countryBackfillCountryOf($fallback))->toBe('DE');
});

it('ignores a legacy row whose id now belongs to an account created at a different time', function (): void {
    $reused = countryBackfillUser('2026-10-09 12:00:00');
    $dump = countryBackfillDump([
        ['id' => $reused->getKey(), 'created_at' => '2025-12-01 08:00:00', 'last_login_ip' => '213.230.1.1', 'last_login_at' => '2026-03-01 10:00:00'],
    ], [
        ['user_id' => $reused->getKey(), 'ip' => '95.56.1.1', 'status' => 'success', 'created_at' => '2026-05-01 10:00:00'],
    ]);

    $this->artisan('profiles:backfill-country', ['--legacy-dump' => $dump, '--ledger' => countryBackfillPath('.tsv')])
        ->expectsOutputToContain('Legacy id reused by another account')
        ->assertSuccessful();

    countryBackfillRun(['--apply' => true, '--legacy-dump' => $dump, '--ledger' => countryBackfillPath('.tsv')])->assertSuccessful();

    expect(countryBackfillCountryOf($reused))->toBeNull();
});

it('skips soft-deleted and self-erased accounts and codes missing from the countries table', function (): void {
    $deleted = countryBackfillUser();
    countryBackfillConsent($deleted, '213.230.1.1', '2026-10-09 10:00:00');
    $deleted->delete();

    $erased = countryBackfillUser(attributes: ['self_erased_at' => now()]);
    countryBackfillConsent($erased, '213.230.1.1', '2026-10-09 10:00:00');

    $uncatalogued = countryBackfillUser();
    countryBackfillConsent($uncatalogued, '185.1.1.1', '2026-10-09 10:00:00');

    $ledger = countryBackfillPath('.tsv');
    $this->artisan('profiles:backfill-country', ['--ledger' => $ledger])
        ->expectsOutputToContain('Codes missing from the countries table')
        ->assertSuccessful();

    $rows = collect(countryBackfillLedger($ledger))->keyBy('user_id');
    expect($rows->has($deleted->getKey()))->toBeFalse()
        ->and($rows->has($erased->getKey()))->toBeFalse()
        ->and($rows[$uncatalogued->getKey()]['outcome'])->toBe('unresolved');
});

it('keeps a country the user chose between the plan and the write', function (): void {
    $emptyProfile = countryBackfillUser();
    Profile::query()->create(['user_id' => $emptyProfile->getKey(), 'display_name' => 'Empty']);
    countryBackfillConsent($emptyProfile, '213.230.1.1', '2026-10-09 10:00:00');
    $withoutProfile = countryBackfillUser();
    countryBackfillConsent($withoutProfile, '213.230.1.1', '2026-10-09 10:00:00');

    $backfill = app(ProfileCountryBackfill::class);
    $plan = $backfill->plan(null);
    $germany = Country::query()->where('code', 'DE')->value('id');

    Profile::query()->where('user_id', $emptyProfile->getKey())->update(['country_id' => $germany]);
    Profile::query()->create(['user_id' => $withoutProfile->getKey(), 'display_name' => 'Raced', 'country_id' => $germany]);

    foreach ([$emptyProfile, $withoutProfile] as $user) {
        $entry = $plan['eligible'][$user->getKey()];
        expect($backfill->fill($user->getKey(), $entry['has_profile'], $entry['best'])['outcome'])->toBe('changed');
    }

    expect(countryBackfillCountryOf($emptyProfile))->toBe('DE')
        ->and(countryBackfillCountryOf($withoutProfile))->toBe('DE');
});

it('writes nothing for an account deleted or erased between the plan and the write', function (): void {
    $erased = countryBackfillUser();
    countryBackfillConsent($erased, '213.230.1.1', '2026-10-09 10:00:00');
    $deleted = countryBackfillUser();
    Profile::query()->create(['user_id' => $deleted->getKey(), 'display_name' => 'Deleted']);
    countryBackfillConsent($deleted, '213.230.1.1', '2026-10-09 10:00:00');

    $backfill = app(ProfileCountryBackfill::class);
    $plan = $backfill->plan(null);

    User::query()->whereKey($erased->getKey())->update(['self_erased_at' => now()]);
    $deleted->delete();

    foreach ([$erased, $deleted] as $user) {
        $entry = $plan['eligible'][$user->getKey()];
        expect($backfill->fill($user->getKey(), $entry['has_profile'], $entry['best'])['outcome'])->toBe('account_gone');
    }

    expect(Profile::query()->where('user_id', $erased->getKey())->exists())->toBeFalse()
        ->and(Profile::withTrashed()->where('user_id', $deleted->getKey())->value('country_id'))->toBeNull();
});

it('stops after --limit fills and leaves the rest for the next run', function (): void {
    $users = collect(range(1, 3))->map(function (): User {
        $user = countryBackfillUser();
        countryBackfillConsent($user, '213.230.1.1', '2026-10-09 10:00:00');

        return $user;
    });

    countryBackfillRun(['--apply' => true, '--limit' => 2, '--ledger' => countryBackfillPath('.tsv'), '__expect' => 2])->assertSuccessful();
    expect($users->map(fn (User $user): ?string => countryBackfillCountryOf($user))->all())->toBe(['UZ', 'UZ', null]);

    countryBackfillRun(['--apply' => true, '--ledger' => countryBackfillPath('.tsv'), '__expect' => 1])->assertSuccessful();
    expect(countryBackfillCountryOf($users[2]))->toBe('UZ');
});

it('writes nothing when the operator declines the confirmation', function (): void {
    $user = countryBackfillUser();
    countryBackfillConsent($user, '213.230.1.1', '2026-10-09 10:00:00');

    countryBackfillRun(['--apply' => true, '--ledger' => countryBackfillPath('.tsv'), '__expect' => 1], confirm: false)->assertFailed();

    expect(Profile::query()->where('user_id', $user->getKey())->exists())->toBeFalse();
});

it('cancels --apply without a terminal unless --force is given', function (): void {
    $user = countryBackfillUser();
    countryBackfillConsent($user, '213.230.1.1', '2026-10-09 10:00:00');

    $this->artisan('profiles:backfill-country', ['--apply' => true, '--no-interaction' => true, '--ledger' => countryBackfillPath('.tsv')])->assertFailed();
    expect(Profile::query()->where('user_id', $user->getKey())->exists())->toBeFalse();

    $this->artisan('profiles:backfill-country', ['--apply' => true, '--force' => true, '--no-interaction' => true, '--ledger' => countryBackfillPath('.tsv')])->assertSuccessful();
    expect(countryBackfillCountryOf($user))->toBe('UZ');
});

it('refuses to append to an existing ledger', function (): void {
    $ledger = countryBackfillPath('.tsv');
    file_put_contents($ledger, "earlier run\n");

    $this->artisan('profiles:backfill-country', ['--ledger' => $ledger])->assertFailed();

    expect(file_get_contents($ledger))->toBe("earlier run\n");
});

it('reverts only the fills a later edit has not replaced', function (): void {
    $untouched = countryBackfillUser();
    countryBackfillConsent($untouched, '213.230.1.1', '2026-10-09 10:00:00');
    $edited = countryBackfillUser();
    countryBackfillConsent($edited, '213.230.1.1', '2026-10-09 10:00:00');
    $ledger = countryBackfillPath('.tsv');

    countryBackfillRun(['--apply' => true, '--ledger' => $ledger, '__expect' => 2])->assertSuccessful();
    Profile::query()->where('user_id', $edited->getKey())->update(['country_id' => Country::query()->where('code', 'KZ')->value('id')]);

    $this->artisan('profiles:backfill-country', ['--revert' => $ledger])
        ->expectsOutputToContain('Report only. Nothing was written.')
        ->assertSuccessful();
    expect(countryBackfillCountryOf($untouched))->toBe('UZ');

    countryBackfillRun(['--apply' => true, '--revert' => $ledger, '__expect' => 2])->assertSuccessful();

    expect(countryBackfillCountryOf($untouched))->toBeNull()
        ->and(countryBackfillCountryOf($edited))->toBe('KZ');
});

it('keeps a filled country the user has since saved on the profile page', function (): void {
    $repicked = countryBackfillUser();
    countryBackfillConsent($repicked, '213.230.1.1', '2026-10-09 10:00:00');
    $ledger = countryBackfillPath('.tsv');

    countryBackfillRun(['--apply' => true, '--ledger' => $ledger, '__expect' => 1])->assertSuccessful();
    expect(collect(countryBackfillLedger($ledger))->first()['written_at'])->not->toBe('');

    $this->travel(5)->seconds();
    app(\App\Services\Profile\ProfileSettingsService::class)->update($repicked, [
        'name' => 'Renamed Teacher',
        'username' => 'renamed_teacher',
        'country_id' => (int) Country::query()->where('code', 'UZ')->value('id'),
    ]);

    countryBackfillRun(['--apply' => true, '--revert' => $ledger, '__expect' => 1])->assertSuccessful();

    expect(countryBackfillCountryOf($repicked))->toBe('UZ');
});

it('rejects a file that is not a backfill ledger as a revert source', function (): void {
    $path = countryBackfillPath('.tsv');
    file_put_contents($path, "profile_id\tuser_id\n1\t2\n");

    $this->artisan('profiles:backfill-country', ['--revert' => $path, '--apply' => true])->assertFailed();
});

it('reads the legacy dump through the existing reader contract', function (): void {
    $user = countryBackfillUser('2025-12-01 08:00:00');
    $dump = countryBackfillDump([
        ['id' => $user->getKey(), 'created_at' => '2025-12-01 08:00:00', 'last_login_ip' => '49.1.1.1', 'last_login_at' => '2026-03-01 10:00:00'],
    ]);

    $plan = app(ProfileCountryBackfill::class)->plan(new LegacySqlDumpReader($dump));

    expect($plan['legacy'])->toMatchArray(['rows' => 1, 'verified' => 1, 'identity_mismatch' => 0])
        ->and($plan['eligible'][$user->getKey()]['best'])->toMatchArray(['code' => 'IN', 'source' => 'legacy_last_login']);
});
