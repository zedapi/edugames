<?php

use App\Enums\MailSendResult;
use App\Exceptions\LegalArchiveUnavailableException;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Models\LegalDocumentVersion;
use App\Models\User;
use App\Models\UserConsent;
use App\Services\Auth\AuthCodeMailService;
use App\Services\Auth\UserAuthService;
use App\Services\Legal\ConsentContext;
use App\Services\Legal\ConsentService;
use App\Support\LegalDocuments;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/**
 * One act: every row it wrote carries the same non-empty id, and each carries the digest of the
 * archived text for its own document — not a shared one and not an empty column.
 *
 * @param  array<int, string>|null  $documents
 */
function expectOneSealedAct(int $userId, ?array $documents = null): string
{
    $expected = LegalDocuments::consentVersions($documents);
    $rows = UserConsent::query()
        ->where('user_id', $userId)
        ->whereIn('document', array_keys($expected))
        ->get();

    expect($expected)->not->toBeEmpty()->and($rows)->toHaveCount(count($expected));

    $ids = $rows->pluck('consent_event_id')->unique();

    expect($ids)->toHaveCount(1)
        ->and($ids->first())->toBeString()
        ->and($ids->first())->not->toBe('');

    foreach ($expected as $document => $version) {
        $row = $rows->firstWhere('document', $document);
        $archived = LegalDocumentVersion::publishedVersion($document, $version);

        expect($archived)->not->toBeNull()
            ->and($row->content_hash)->toBe($archived->content_hash);
    }

    return (string) $ids->first();
}

it('records one e-mail registration as one act sealed against the archive', function (): void {
    publishLegalArchive();

    $this->mock(AuthCodeMailService::class)->shouldReceive('sendTo')->once()->andReturn(MailSendResult::Sent);

    $this->post('/uz/register', [
        'name' => 'Act Owner',
        'username' => 'act_owner',
        'email' => 'act-owner@example.com',
        'password' => 'secret123',
        'password2' => 'secret123',
        'privacy_consent' => '1',
    ])->assertRedirect('/uz/register/verify');

    $user = User::query()->where('email', 'act-owner@example.com')->firstOrFail();

    expectOneSealedAct((int) $user->getKey());

    expect(UserConsent::query()->where('user_id', $user->getKey())->pluck('accepted_at')->unique())
        ->toHaveCount(1);
});

it('records a Google registration as one act sealed against the archive', function (): void {
    publishLegalArchive();

    $user = app(UserAuthService::class)->findOrCreateGoogleUser([
        'sub' => 'google-act-1',
        'email' => 'act-google@example.com',
        'name' => 'Act Google',
    ], new ConsentContext('google', 'uz'));

    expectOneSealedAct((int) $user->getKey());
});

it('records an admin-created account as one act sealed against the archive', function (): void {
    publishLegalArchive();
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    Livewire::actingAs($admin, 'admin')->test(CreateUser::class)->fillForm([
        'name' => 'Panel Act',
        'username' => 'panel_act',
        'email' => 'panel-act@example.com',
        'locale' => 'uz',
        'password' => 'secret123',
        'roles' => Role::query()->where('name', config('admin.roles.user'))->firstOrFail()->getKey(),
    ])->call('create')->assertHasNoFormErrors();

    expectOneSealedAct((int) User::query()->where('email', 'panel-act@example.com')->firstOrFail()->getKey());
});

it('refuses the act, and creates no account, when the archive has not published a document being accepted', function (string $missing): void {
    // A dataset is built before the application boots, so the set cannot be read from config there.
    // Asserting it here keeps the enumeration honest: adding a consent document without adding its
    // case reddens every case rather than silently leaving the new document unproved (retro-13).
    expect(LegalDocuments::consentDocuments())->toBe(['offer', 'privacy', 'terms']);

    publishLegalArchive(array_values(array_diff(LegalDocuments::consentDocuments(), [$missing])));

    expect(fn () => app(UserAuthService::class)->createPasswordUser([
        'name' => 'Unsealed',
        'username' => 'unsealed_user',
        'email' => 'unsealed@example.com',
        'password' => 'secret123',
    ], new ConsentContext('registration', 'uz')))->toThrow(LegalArchiveUnavailableException::class);

    expect(User::withTrashed()->where('email', 'unsealed@example.com')->exists())->toBeFalse()
        ->and(UserConsent::query()->count())->toBe(0);
})->with(['offer', 'privacy', 'terms']);

it('refuses the act when the published snapshot and the text on the page disagree', function (): void {
    publishLegalArchive();

    // The published text is the locale files plus the substituted config values (REG-19), so moving
    // the retention window changes what the reader sees without any file being touched.
    config()->set('legal.identifier_retention_days', 400);

    expect(fn () => app(UserAuthService::class)->createPasswordUser([
        'name' => 'Drifted',
        'username' => 'drifted_user',
        'email' => 'drifted@example.com',
        'password' => 'secret123',
    ], new ConsentContext('registration', 'uz')))->toThrow(LegalArchiveUnavailableException::class);

    expect(UserConsent::query()->count())->toBe(0);
});

it('refuses the backfill until the archive is published, then seals each account as one act', function (): void {
    $user = User::factory()->create(['registered_via' => 'email', 'email_verified_at' => now()]);

    $this->artisan('consents:backfill --apply')->assertExitCode(1);

    expect(UserConsent::query()->count())->toBe(0);

    publishLegalArchive();

    $this->artisan('consents:backfill --apply')->assertExitCode(0);

    expectOneSealedAct((int) $user->getKey());
});

it('gives two backfilled accounts two different act ids', function (): void {
    publishLegalArchive();

    $first = User::factory()->create(['registered_via' => 'email', 'email_verified_at' => now()]);
    $second = User::factory()->create(['registered_via' => 'email', 'email_verified_at' => now()]);

    $this->artisan('consents:backfill --apply')->assertExitCode(0);

    expect(expectOneSealedAct((int) $first->getKey()))
        ->not->toBe(expectOneSealedAct((int) $second->getKey()));
});

/**
 * Every path that can create an account reaches the same refusal, and each must leave nothing
 * behind. The document dimension is enumerated above; this enumerates the entry paths, which is
 * the seam a per-document dataset cannot reach (retro-13): the panel commits its user before the
 * consent is written, so only a page-level transaction reverses it.
 */
it('creates no account on any entry path when the archive cannot seal the act', function (string $path): void {
    publishLegalArchive(['offer', 'terms']);

    $email = $path.'-unsealed@example.com';

    match ($path) {
        'password' => expect(fn () => app(UserAuthService::class)->createPasswordUser([
            'name' => 'Unsealed Password',
            'username' => 'unsealed_password',
            'email' => $email,
            'password' => 'secret123',
        ], new ConsentContext('registration', 'uz')))->toThrow(LegalArchiveUnavailableException::class),

        'google' => expect(fn () => app(UserAuthService::class)->findOrCreateGoogleUser([
            'sub' => 'google-unsealed',
            'email' => $email,
            'name' => 'Unsealed Google',
        ], new ConsentContext('google', 'uz')))->toThrow(LegalArchiveUnavailableException::class),

        'panel' => (function () use ($email): void {
            $this->seed(RolesAndPermissionsSeeder::class);

            $admin = User::factory()->create();
            $admin->assignRole(config('admin.roles.superadmin'));

            expect(fn () => Livewire::actingAs($admin, 'admin')->test(CreateUser::class)->fillForm([
                'name' => 'Unsealed Panel',
                'username' => 'unsealed_panel',
                'email' => $email,
                'locale' => 'uz',
                'password' => 'secret123',
                'roles' => Role::query()->where('name', config('admin.roles.user'))->firstOrFail()->getKey(),
            ])->call('create'))->toThrow(LegalArchiveUnavailableException::class);
        })->call($this),
    };

    expect(User::withTrashed()->where('email', $email)->exists())->toBeFalse()
        ->and(UserConsent::query()->count())->toBe(0);
})->with(['password', 'google', 'panel']);

it('completes an account that holds some of the documents but not all of them', function (): void {
    publishLegalArchive();

    $user = User::factory()->create(['registered_via' => 'email', 'email_verified_at' => now()]);

    // The shape the owner's own account was in: one document accepted at checkout, the rest never
    // recorded. Skipping on "holds any row" left it that way for good.
    UserConsent::query()->create([
        'user_id' => $user->getKey(),
        'document' => 'offer',
        'version' => LegalDocuments::consentVersions()['offer'],
        'consent_event_id' => '01JCHECKOUTACT000000000000',
        'content_hash' => LegalDocumentVersion::current('offer')->content_hash,
        'accepted_at' => Carbon::parse('2026-09-17 22:45:07'),
        'accepted_via' => 'checkout_renewal',
        'locale' => 'uz',
    ]);

    $this->artisan('consents:backfill --apply')->assertExitCode(0);

    $rows = UserConsent::query()->where('user_id', $user->getKey())->get();

    expect($rows)->toHaveCount(count(LegalDocuments::consentVersions()));

    $offer = $rows->firstWhere('document', 'offer');

    // The act it already held is untouched: same id, same via, same timestamp.
    expect($offer->consent_event_id)->toBe('01JCHECKOUTACT000000000000')
        ->and($offer->accepted_via)->toBe('checkout_renewal')
        ->and($offer->accepted_at->toDateTimeString())->toBe('2026-09-17 22:45:07');

    // The rows it was missing are one act of their own, stamped at registration.
    $added = $rows->where('document', '!=', 'offer');

    expect($added->pluck('consent_event_id')->unique())->toHaveCount(1)
        ->and($added->pluck('consent_event_id')->first())->not->toBe('01JCHECKOUTACT000000000000')
        ->and($added->pluck('accepted_via')->unique()->all())->toBe(['register']);

    foreach ($added as $row) {
        expect($row->content_hash)->toBe(LegalDocumentVersion::current($row->document)->content_hash);
    }
});

it('never revives a document a row already records as withdrawn', function (): void {
    publishLegalArchive();

    $user = User::factory()->create(['registered_via' => 'email', 'email_verified_at' => now()]);
    app(ConsentService::class)->recordRegistrationAcceptance($user, new ConsentContext('registration', 'uz'));

    // Nothing writes `withdrawn_at` any more (O-112), but a database written before that ruling
    // still holds rows that carry it, so the column is set directly here. A row marked withdrawn is
    // not an acceptance, and the completion pass must never be the path that reverses it.
    UserConsent::query()->where('user_id', $user->getKey())->where('document', 'privacy')
        ->update(['withdrawn_at' => Carbon::now()]);

    // Bumping the version leaves the current privacy genuinely missing, which is exactly the state
    // the completion pass looks for.
    config()->set('legal.versions.privacy', '2099-01-01');
    publishLegalArchive();

    $this->artisan('consents:backfill --apply')->assertExitCode(0);

    expect(UserConsent::query()->where('user_id', $user->getKey())->where('document', 'privacy')->count())->toBe(1)
        ->and(UserConsent::query()->where('user_id', $user->getKey())->where('document', 'privacy')->first()->withdrawn_at)->not->toBeNull();
});
