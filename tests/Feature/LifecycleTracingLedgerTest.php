<?php

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Organizations\OrganizationService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * `AGENTS.md` → `Lifecycle Tracing`, the three rules retro-07 added that have no schema-level signal
 * to hang a gate on. Retro-06's correctness rule failed because it was a principle with nothing to
 * check off; each test below turns one of the new rules into something that fails a build.
 */

// --- Sibling entry paths -------------------------------------------------------------------
// "A change that adds a required capture to one entry path enumerates the sibling paths that reach
// the same state." Consent is the capture; account creation is the state.

function matchesUserCreationIdiom(string $body): bool
{
    $family = 'create|firstOrCreate|updateOrCreate|forceCreate|insert';

    // The lookbehind keeps `AdminUser::create(` out while leaving `\App\Models\User::create(` in.
    $idioms = '/(?<!\w)User::(?:'.$family.')\('
        .'|(?<!\w)User::query\(\)[^;]*?->(?:'.$family.')\('
        .'|new User\('
        .'|DB::table\((["\'])users\1\)[^;]*?->(?:'.$family.')\('
        .'/s';

    return preg_match($idioms, $body) === 1;
}

function productionUserCreators(): array
{
    $found = [];

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app')));

    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        if (! matchesUserCreationIdiom((string) file_get_contents($file->getPathname()))) {
            continue;
        }

        $found[] = trim(str_replace([str_replace('\\', '/', base_path()), '\\'], ['', '/'], str_replace('\\', '/', $file->getPathname())), '/');
    }

    sort($found);

    return $found;
}

// Every registered path names the runtime cases in RegistrationConsentTest that prove its consent
// write. `exempt` is the group that writes none; its reason is the ledger's record of why.
function ledgerConsentRegister(): array
{
    return [
        'capturing' => [
            'app/Services/Auth/UserAuthService.php' => [
                'reason' => '`createPasswordUser()` (e-mail) and `findOrCreateGoogleUser()` (Google) both call `ConsentService::recordAcceptance()` inside the same transaction.',
                'cases' => [
                    'records acceptance of every configured document at registration',
                    'records acceptance when a Google account is created',
                ],
            ],
        ],
        'pinned' => [
            'app/Filament/Resources/Users/Pages/CreateUser.php' => [
                'reason' => 'The panel creates the record through the Filament resource, so no idiom the scan knows reaches it; `afterCreate()` is pinned by name instead.',
                'cases' => ['records acceptance for an account an admin creates in the panel'],
            ],
        ],
        'exempt' => [
            'app/Support/LegacyUsersSqlImporter.php' => [
                'reason' => 'Writes no consent at all. One-shot import into an empty table; the row arrives later from `consents:backfill --apply`, which covers both routes the importer writes.',
                'cases' => ['backfills the registration consent every imported account gave'],
            ],
        ],
    ];
}

it('matches every verb and shape the entry-path scan claims to cover', function (): void {
    // Both registered files trip the scan through one alternative each, so a typo in any other
    // alternative would keep the suite green and reopen the gap. These fixtures are its only proof.
    $missed = [];

    foreach (['create', 'firstOrCreate', 'updateOrCreate', 'forceCreate', 'insert'] as $verb) {
        $shapes = [
            'User::' => "\$user = User::{$verb}(\$payload);",
            'User::query()->' => "\$user = User::query()\n    ->where('email', \$email)\n    ->{$verb}(\$payload);",
            "DB::table('users')->" => "DB::table('users')\n    ->{$verb}(\$payload);",
        ];

        foreach ($shapes as $shape => $fixture) {
            if (! matchesUserCreationIdiom($fixture)) {
                $missed[] = $shape.$verb;
            }
        }
    }

    foreach ([
        'new User(' => '$user = new User([\'email\' => $email]);',
        'DB::table("users")->' => 'DB::table("users")->insert($rows);',
        // The lookbehind must admit a leading namespace separator, or a fully-qualified
        // call site would create accounts with no consent and never trip the scan.
        '\App\Models\User::create(' => '\App\Models\User::create($payload);',
    ] as $shape => $fixture) {
        if (! matchesUserCreationIdiom($fixture)) {
            $missed[] = $shape;
        }
    }

    $falsePositives = [];

    foreach ([
        // Not a prefix match on the table name: `user_consents` is a different fact.
        'DB::table(\'user_consents\')->insert($rows);',
        'AdminUser::create($payload);',
        'User::query()->whereKey($id)->update([\'is_ban\' => true]);',
        '$user->profile()->updateOrCreate([], $data);',
    ] as $fixture) {
        if (matchesUserCreationIdiom($fixture)) {
            $falsePositives[] = $fixture;
        }
    }

    expect($missed)->toBe([])->and($falsePositives)->toBe([]);
});

it('captures consent on every production path that creates an account', function (): void {
    $register = ledgerConsentRegister();

    $capturing = array_keys($register['capturing']);
    sort($capturing);

    // A new account-creating call site fails here until it is registered above and its consent write
    // is proven below. Never extend this list without the matching runtime assertion; a path that
    // writes no consent belongs in `exempt`, which the next test holds to a stricter bargain.
    $scannedWithoutExemptions = array_values(array_diff(productionUserCreators(), array_keys($register['exempt'])));

    expect($scannedWithoutExemptions)->toBe($capturing);

    // An account-creating path takes the strict entry point, which refuses a narrowed context
    // (SEC-01). The open `recordAcceptance()` is for a caller with a legitimate subset, such as
    // the renewal re-acceptance, and is never what a pinned creation site should hold.
    foreach (array_keys($register['pinned']) as $path) {
        expect(file_get_contents(base_path($path)))->toContain('recordRegistrationAcceptance');
    }
});

it('registers an exemption only with a reason, a covering case and the fact it rests on', function (): void {
    $exempt = ledgerConsentRegister()['exempt'];

    $exemptPaths = array_keys($exempt);
    sort($exemptPaths);

    // An exemption the scan no longer finds is a hole left open under a stale name.
    $stillFound = array_values(array_intersect(productionUserCreators(), $exemptPaths));
    sort($stillFound);

    expect($stillFound)->toBe($exemptPaths);

    foreach ($exempt as $entry) {
        expect(trim($entry['reason']))->not->toBe('')
            ->and($entry['cases'])->not->toBe([]);
    }

    // The importer's exemption holds only while the backfill covers every route it writes. O-107
    // states both carried the same acceptance; a route the importer creates but the backfill skips
    // would leave those accounts holding no consent at all.
    expect(config('legal.inferred.registered_via'))->toBe(['email', 'google']);
});

it('writes a consent row from every one of those paths', function (): void {
    // The runtime halves live in RegistrationConsentTest. Driven from the register itself, so a new
    // entry with no case of its own — or a renamed case — fails here.
    $cases = (string) file_get_contents(base_path('tests/Feature/RegistrationConsentTest.php'));

    $missing = [];

    foreach (ledgerConsentRegister() as $entries) {
        foreach ($entries as $path => $entry) {
            expect($entry['cases'])->not->toBe([]);

            foreach ($entry['cases'] as $case) {
                if (! str_contains($cases, $case)) {
                    $missing[] = $path.' → '.$case;
                }
            }
        }
    }

    expect($missing)->toBe([]);
});

// --- One fact, one writer ------------------------------------------------------------------
// "One fact stored in two places must be written by one path." The school's owner is stored as
// `organizations.owner_user_id` and again as the `owner` membership row.

it('keeps the owner column and the owner membership row equal across an owner change', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();

    $first = User::factory()->create();
    $second = User::factory()->create();

    $organization = app(OrganizationService::class)->create($first, [
        'name' => 'Ledger School',
        'type' => 'school',
        'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor',
        'contact_phone' => '+998901234567',
    ]);

    $ownerRow = fn (Organization $org): ?OrganizationMember => OrganizationMember::query()
        ->where('organization_id', $org->getKey())
        ->where('role', OrganizationRole::Owner->value)
        ->first();

    expect((int) $ownerRow($organization)?->user_id)->toBe((int) $first->getKey());

    $previousOwnerId = (int) $organization->owner_user_id;
    $organization->forceFill(['owner_user_id' => $second->getKey()])->save();
    app(OrganizationService::class)->syncOwnerMembership($organization, $previousOwnerId);

    // Both records of the one fact, after the single write path ran.
    expect((int) $organization->refresh()->owner_user_id)->toBe((int) $second->getKey())
        ->and((int) $ownerRow($organization)?->user_id)->toBe((int) $second->getKey())
        ->and(OrganizationMember::query()
            ->where('organization_id', $organization->getKey())
            ->where('role', OrganizationRole::Owner->value)
            ->count())->toBe(1);
});

// --- A disabled gate costs nothing ---------------------------------------------------------
// "A gate that ships disabled must cost nothing per request: resolve the flag before the query."

it('queries no organization table on an authenticated render while the feature is off', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();

    config()->set('organizations.enabled', false);

    $user = User::factory()->create(['email_verified_at' => now()]);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->actingAs($user)->get('/uz/dashboard')->assertOk();

    $organizationQueries = array_values(array_filter(
        $queries,
        static fn (string $sql): bool => str_contains($sql, 'organization_members')
            || str_contains($sql, 'organization_subscriptions'),
    ));

    expect($organizationQueries)->toBe([]);
});
