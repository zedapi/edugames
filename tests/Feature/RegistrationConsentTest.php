<?php

use App\Enums\MailSendResult;
use App\Exceptions\GoogleRegistrationRequiredException;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Models\User;
use App\Models\UserConsent;
use App\Services\Auth\AuthCodeMailService;
use App\Services\Auth\UserAuthService;
use App\Services\Legal\ConsentContext;
use App\Services\Legal\ConsentService;
use App\Services\Profile\AccountDeletionService;
use App\Support\LegalDocuments;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

function consentRegistrationPayload(): array
{
    return [
        'name' => 'Consent Owner',
        'username' => 'consent_owner',
        'email' => 'consent-owner@example.com',
        'password' => 'secret123',
        'password2' => 'secret123',
    ];
}

it('records acceptance of every configured document at registration', function (): void {
    $this->mock(AuthCodeMailService::class)
        ->shouldReceive('sendTo')
        ->once()
        ->andReturn(MailSendResult::Sent);

    $this->withServerVariables([
        'REMOTE_ADDR' => '203.0.113.10',
        'HTTP_USER_AGENT' => 'PestBrowser/1.0',
    ])->post('/uz/register', consentRegistrationPayload())
        ->assertRedirect('/uz/register/verify');

    $user = User::query()->where('email', 'consent-owner@example.com')->firstOrFail();
    $consents = UserConsent::query()->where('user_id', $user->getKey())->get();
    $expected = LegalDocuments::consentVersions();

    expect($expected)->not->toBeEmpty()
        ->and($consents)->toHaveCount(count($expected));

    foreach ($expected as $document => $version) {
        $row = $consents->firstWhere('document', $document);

        expect($row)->not->toBeNull()
            ->and($row->version)->toBe($version)
            ->and($row->accepted_via)->toBe('registration')
            ->and($row->locale)->toBe('uz')
            ->and($row->ip)->toBe('203.0.113.10')
            ->and($row->user_agent)->toBe('PestBrowser/1.0')
            ->and($row->withdrawn_at)->toBeNull();
    }
});

/*
 * Owner row O-124, 2026-09-19: the tick is gone — continuing *is* the acceptance, the way the offer
 * and the terms have always described it. The form must therefore neither ask for a consent field
 * nor refuse one that is absent, while the act itself is still recorded for every configured
 * document, so the evidence the tick used to carry survives without it.
 */
it('asks for no consent field and still records the act when none is sent', function (): void {
    $this->mock(AuthCodeMailService::class)
        ->shouldReceive('sendTo')
        ->once()
        ->andReturn(MailSendResult::Sent);

    $this->get('/uz/register')
        ->assertOk()
        ->assertDontSee('name="privacy_consent"', false)
        ->assertDontSee('type="checkbox"', false);

    $payload = consentRegistrationPayload();

    expect($payload)->not->toHaveKey('privacy_consent');

    $this->post('/uz/register', $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect('/uz/register/verify');

    $user = User::query()->where('email', 'consent-owner@example.com')->firstOrFail();

    expect(UserConsent::query()->where('user_id', $user->getKey())->pluck('document')->sort()->values()->all())
        ->toBe(collect(config('legal.consent_documents'))->sort()->values()->all());
});

/*
 * QA-02 of `reports/production-readiness/2026-09-19-qa.md`: an unpublished or drifted archive is an
 * operator fault the Google branch already answers as one, and it reached the applicant as a 500 on
 * the one path every e-mail account takes.
 */
it('answers the registration form, not a 500, when the archive cannot seal the act', function (): void {
    // The published text is the locale files plus the substituted config values, so moving the
    // retention window drifts the live text away from the archive without touching a file.
    config()->set('legal.identifier_retention_days', 400);

    // The message, not only the key: a typo'd key returns the literal `auth.messages.…` string,
    // which still lands in the bag and still renders, so a key-only assertion stays green.
    $this->from('/uz/register')
        ->post('/uz/register', consentRegistrationPayload())
        ->assertRedirect('/uz/register')
        ->assertSessionHasErrors(['registration' => __('auth.messages.registration_unavailable')]);

    expect(User::withTrashed()->where('email', 'consent-owner@example.com')->exists())->toBeFalse()
        ->and(UserConsent::query()->count())->toBe(0);
});

it('rolls the account back when the consent record cannot be written', function (): void {
    config()->set('legal.consent_documents', []);

    expect(fn () => app(UserAuthService::class)->createPasswordUser([
        'name' => 'Broken Consent',
        'username' => 'broken_consent',
        'email' => 'broken-consent@example.com',
        'password' => 'secret123',
    ], new ConsentContext('registration', 'uz')))->toThrow(RuntimeException::class);

    expect(User::withTrashed()->where('email', 'broken-consent@example.com')->exists())->toBeFalse();
});

it('records acceptance when a Google account is created', function (): void {
    $user = app(UserAuthService::class)->findOrCreateGoogleUser([
        'sub' => 'google-consent-owner',
        'email' => 'google-consent@example.com',
        'name' => 'Google Consent Owner',
    ], new ConsentContext('google_notice', 'en', '198.51.100.7', 'PestBrowser/2.0'));

    $consents = UserConsent::query()->where('user_id', $user->getKey())->get();

    expect($consents)->toHaveCount(count(LegalDocuments::consentVersions()))
        ->and($consents->pluck('accepted_via')->unique()->all())->toBe(['google_notice'])
        ->and($consents->pluck('locale')->unique()->all())->toBe(['en']);
});

it('records acceptance for an account an admin creates in the panel', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    $role = Role::query()->where('name', config('admin.roles.user'))->firstOrFail();

    Livewire::actingAs($admin, 'admin')
        ->test(CreateUser::class)
        ->fillForm([
            'name' => 'Admin Created',
            'username' => 'admin_created',
            'email' => 'admin-created@example.com',
            'locale' => 'ru',
            'password' => 'secret123',
            'roles' => $role->getKey(),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = User::query()->where('email', 'admin-created@example.com')->firstOrFail();
    $consents = UserConsent::query()->where('user_id', $created->getKey())->get();

    expect($consents)->toHaveCount(count(LegalDocuments::consentVersions()))
        ->and($consents->pluck('accepted_via')->unique()->all())->toBe(['admin_created'])
        ->and($consents->pluck('locale')->unique()->all())->toBe(['ru']);
});

/**
 * O-110: the One Tap card presents fewer documents than registration requires, so it signs an
 * existing account in and records nothing, and an unknown identity is refused rather than
 * registered on a partial acceptance.
 */
it('records no consent on the One Tap sign-in path and refuses to register there', function (): void {
    $existing = User::factory()->create(['email' => 'one-tap@example.com', 'registered_via' => 'email']);

    $signedIn = app(UserAuthService::class)->findGoogleUserForSignIn([
        'sub' => 'google-one-tap-owner',
        'email' => 'one-tap@example.com',
        'name' => 'One Tap Owner',
    ]);

    expect($signedIn->getKey())->toBe($existing->getKey())
        ->and(UserConsent::query()->count())->toBe(0);

    expect(fn () => app(UserAuthService::class)->findGoogleUserForSignIn([
        'sub' => 'google-one-tap-stranger',
        'email' => 'one-tap-stranger@example.com',
        'name' => 'One Tap Stranger',
    ]))->toThrow(GoogleRegistrationRequiredException::class);

    expect(User::withTrashed()->where('email', 'one-tap-stranger@example.com')->exists())->toBeFalse()
        ->and(UserConsent::query()->count())->toBe(0);
});

/**
 * O-107: the imported accounts accepted the same offer, terms and privacy text at the
 * old platform's registration form, on both routes into it, so the backfill records
 * that act at the current versions and the acceptance is never asked for again. The
 * row is stamped at the account's own `created_at`, because that is when it happened.
 */
it('backfills the registration consent every imported account gave', function (): void {
    $emailAccount = User::factory()->create(['registered_via' => 'email', 'locale' => 'ru']);
    $googleAccount = User::factory()->create(['registered_via' => 'google']);

    $this->artisan('consents:backfill')->assertSuccessful();
    expect(UserConsent::query()->count())->toBe(0);

    $this->artisan('consents:backfill --apply')->assertSuccessful();
    // Re-running must not add a second act beside the first.
    $this->artisan('consents:backfill --apply')->assertSuccessful();

    $rows = UserConsent::query()
        ->where('user_id', $emailAccount->getKey())
        ->get()
        ->keyBy('document');

    $versions = LegalDocuments::consentVersions();

    expect($rows->keys()->sort()->values()->all())->toBe(collect($versions)->keys()->sort()->values()->all())
        ->and($rows['offer']->version)->toBe($versions['offer'])
        ->and($rows['offer']->accepted_via)->toBe('register')
        ->and($rows['offer']->locale)->toBe('ru')
        ->and($rows['offer']->ip)->toBeNull()
        ->and($rows['offer']->accepted_at->toDateTimeString())->toBe($emailAccount->created_at->toDateTimeString())
        // The Google route carried the same text on the old platform, so it is covered too.
        ->and(UserConsent::query()->where('user_id', $googleAccount->getKey())->count())->toBe(count($versions))
        // Nothing is left for the consent gate to ask about, which is the point of the backfill.
        ->and(app(ConsentService::class)->missingDocuments($emailAccount->fresh()))->toBe([])
        ->and(app(ConsentService::class)->missingDocuments($googleAccount->fresh()))->toBe([]);
});

/**
 * An account that recorded its own acceptance directly keeps it; the backfill never
 * writes a second, weaker act beside a real one.
 */
it('leaves an account that already recorded its own acceptance alone', function (): void {
    $recorded = User::factory()->create(['registered_via' => 'email']);

    app(ConsentService::class)->recordAcceptance($recorded, new ConsentContext('registration', 'uz'));

    $before = UserConsent::query()->where('user_id', $recorded->getKey())->get();

    $this->artisan('consents:backfill --apply')->assertSuccessful();

    $after = UserConsent::query()->where('user_id', $recorded->getKey())->get();

    expect($after)->toHaveCount($before->count())
        ->and($after->pluck('accepted_via')->unique()->all())->toBe(['registration']);
});

it('keeps the consent evidence but clears the identifiers when the account is deleted', function (): void {
    $user = User::factory()->create(['email' => 'deleting-owner@example.com']);

    app(ConsentService::class)->recordAcceptance(
        $user,
        new ConsentContext('registration', 'uz', '203.0.113.10', 'PestBrowser/1.0'),
    );

    app(AccountDeletionService::class)->delete($user);

    $consents = UserConsent::query()->where('user_id', $user->getKey())->get();

    expect($consents)->toHaveCount(count(LegalDocuments::consentVersions()));

    foreach ($consents as $row) {
        expect($row->ip)->toBeNull()
            ->and($row->user_agent)->toBeNull()
            ->and($row->accepted_at)->not->toBeNull();
    }
});

it('refuses a hard delete of an account rather than taking its consent evidence with it', function (): void {
    $user = User::factory()->create();

    app(ConsentService::class)->recordAcceptance(
        $user,
        new ConsentContext('registration', 'uz', '203.0.113.11', 'PestBrowser/1.0'),
    );

    // The deletion service deliberately keeps these rows, but a cascading owner column
    // let any hard delete drop them silently and destroy the evidence the design
    // requires to survive.
    expect(fn () => $user->forceDelete())->toThrow(Illuminate\Database\QueryException::class);

    expect(UserConsent::query()->where('user_id', $user->getKey())->exists())->toBeTrue();
});

/**
 * SEC-01: the account-creating paths must accept the whole configured set. A narrowed
 * context is the shape the One Tap card produced before O-110 removed it, so it is
 * refused at the entry point rather than left to whichever caller remembers.
 */
it('refuses a registration acceptance that covers fewer than every configured document', function (): void {
    $user = User::factory()->create();
    $consents = app(ConsentService::class);

    expect(fn () => $consents->recordRegistrationAcceptance(
        $user,
        new ConsentContext('registration', 'uz', null, null, ['terms']),
    ))->toThrow(RuntimeException::class);

    expect(UserConsent::query()->where('user_id', $user->getKey())->exists())->toBeFalse();

    // The renewal re-acceptance narrows the set on purpose and keeps the open entry point.
    $consents->recordAcceptance($user, new ConsentContext('renewal', 'uz', null, null, ['offer']));

    expect(UserConsent::query()->where('user_id', $user->getKey())->pluck('document')->all())->toBe(['offer']);
});
