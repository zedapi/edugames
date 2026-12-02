<?php

use App\Models\User;
use App\Models\UserConsent;
use App\Services\Legal\ConsentContext;
use App\Services\Legal\ConsentService;
use App\Support\LegalDocuments;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

function acceptEveryCurrentDocument(User $user): void
{
    app(ConsentService::class)->recordAcceptance(
        $user,
        new ConsentContext('registration', 'uz', '203.0.113.1', 'PestBrowser/1.0'),
    );
}

function enableReconsentGate(int $percentage = 100): void
{
    config()->set('legal.reconsent.frozen', false);
    config()->set('legal.reconsent.enabled', true);
    config()->set('legal.reconsent.percentage', $percentage);
}

it('leaves an account without consent records alone while the gate is off', function (): void {
    config()->set('legal.reconsent.enabled', false);

    $this->actingAs(User::factory()->create())
        ->get('/uz/dashboard')
        ->assertOk();
});

it('sends an account with no current-version record to the consent screen once the gate is on', function (): void {
    enableReconsentGate();

    $this->actingAs(User::factory()->create())
        ->get('/uz/dashboard')
        ->assertRedirect('/uz/legal-consent');
});

it('lets an account that already accepted the current versions through the gate', function (): void {
    enableReconsentGate();

    $user = User::factory()->create();
    acceptEveryCurrentDocument($user);

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk();
});

it('does not gate a stale acceptance out of reach: a bumped version asks again', function (): void {
    enableReconsentGate();

    $user = User::factory()->create();
    acceptEveryCurrentDocument($user);

    config()->set('legal.versions.privacy', '2099-01-01');

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertRedirect('/uz/legal-consent');
});

it('keeps the legal documents, the consent screen and sign-out reachable from behind the gate', function (): void {
    enableReconsentGate();

    $user = User::factory()->create();

    $this->actingAs($user)->get('/uz/privacy')->assertOk();
    $this->actingAs($user)->get('/uz/legal-consent')->assertOk();
    $this->actingAs($user)->get('/uz/profile')->assertOk();
    $this->actingAs($user)->post('/uz/logout')->assertRedirect();
});

it('keeps both language controls reachable from behind the gate', function (): void {
    enableReconsentGate();

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withHeaders(browserApiHeaders())
        ->patchJson('/api/v1/me/locale', ['locale' => 'ru'])
        ->assertOk();

    $this->actingAs($user)
        ->withHeaders(browserApiHeaders())
        ->patchJson('/api/v1/locale', ['locale' => 'ru'])
        ->assertOk();
});

it('never gates the admin panel, which authenticates on its own guard', function (): void {
    enableReconsentGate();

    // 403 is the panel's own authorization answering: the request reached Filament rather than
    // being redirected out of the panel by the consent gate.
    $response = $this->actingAs(User::factory()->create(), 'admin')
        ->get('/'.config('admin.panel.path').'/settings')
        ->assertStatus(403);

    expect((string) $response->headers->get('Location'))->not->toContain('legal-consent');
});

it('answers a blocked JSON request with a consent code instead of a redirect', function (): void {
    enableReconsentGate();

    $response = $this->actingAs(User::factory()->create())
        ->getJson('/api/v1/me/devices')
        ->assertStatus(403)
        ->assertJsonPath('code', 'legal_consent_required');

    expect($response->json('data.consent_url'))->toEndWith('/legal-consent');
});

it('records the acceptance from the consent screen and lets the account back in', function (): void {
    enableReconsentGate();

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.55', 'HTTP_USER_AGENT' => 'PestBrowser/1.0'])
        ->post('/uz/legal-consent', ['consent' => '1'])
        ->assertRedirect('/uz/dashboard');

    $rows = UserConsent::query()->where('user_id', $user->getKey())->get();
    $expected = LegalDocuments::consentVersions();

    expect($rows)->toHaveCount(count($expected));

    foreach ($expected as $document => $version) {
        $row = $rows->firstWhere('document', $document);

        expect($row)->not->toBeNull()
            ->and($row->version)->toBe($version)
            ->and($row->accepted_via)->toBe('reconsent')
            ->and($row->withdrawn_at)->toBeNull();
    }

    $this->actingAs($user)->get('/uz/dashboard')->assertOk();
});

it('refuses an acceptance that carries no ticked box and writes nothing', function (): void {
    enableReconsentGate();

    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/legal-consent', [])
        ->assertSessionHasErrors('consent');

    expect(UserConsent::query()->where('user_id', $user->getKey())->exists())->toBeFalse();
});

it('sends a signed-in account with nothing missing away from the consent screen', function (): void {
    enableReconsentGate();

    $user = User::factory()->create();
    acceptEveryCurrentDocument($user);

    $this->actingAs($user)
        ->get('/uz/legal-consent')
        ->assertRedirect('/uz/dashboard');
});

it('asks nobody while the rollout percentage is zero, even with the flag on', function (): void {
    enableReconsentGate(0);

    $this->actingAs(User::factory()->create())
        ->get('/uz/dashboard')
        ->assertOk();
});

it('reaches only the accounts inside the rollout bucket', function (): void {
    $user = User::factory()->create();
    $bucket = crc32('legal-reconsent:'.$user->getKey()) % 100;

    enableReconsentGate($bucket);

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk();

    enableReconsentGate($bucket + 1);

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertRedirect('/uz/legal-consent');
});

it('returns the account to where it was going once it accepts', function (): void {
    enableReconsentGate();

    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/uz/dashboard/blog')
        ->assertRedirect('/uz/legal-consent');

    $this->actingAs($user)
        ->post('/uz/legal-consent', ['consent' => '1'])
        ->assertRedirect('/uz/dashboard/blog');
});

it('names the missing documents and the ways out on the consent screen', function (): void {
    enableReconsentGate();

    $this->actingAs(User::factory()->create())
        ->get('/uz/legal-consent')
        ->assertOk()
        ->assertSee(__('legal.consent.changed_intro'))
        ->assertSee(__('legal.consent.exit_intro'))
        ->assertSee(__('legal.consent.exit_logout'))
        ->assertSee(__('legal.consent.exit_delete'))
        ->assertSee(LegalDocuments::updatedOn('privacy'));
});

it('keeps the gate unreachable while the freeze holds, whatever the rollout dial says', function (): void {
    config()->set('legal.reconsent.frozen', true);
    config()->set('legal.reconsent.enabled', true);
    config()->set('legal.reconsent.percentage', 100);

    $this->actingAs(User::factory()->create())
        ->get('/uz/dashboard')
        ->assertOk();
});
