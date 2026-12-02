<?php

use App\Models\LegalDocumentVersion;
use App\Models\User;
use App\Models\UserConsent;
use App\Services\Legal\ConsentService;
use App\Services\Legal\LegalDocumentRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

/**
 * `consents:backfill` records the acceptance the imported accounts gave at registration (O-107).
 * The `material_change` reach limit this file was written for is retired by O-114: the owner
 * confirms the acceptance covers every consent document as it stands, so nothing decides how far
 * the claim may reach. One guard survives and is what these cases now hold in place — an
 * unpublished version is never claimed, because there is no archived text to seal it against.
 */
function publishMaterialVersion(string $document, string $version, bool $requiresReacceptance = true): void
{
    $renderer = app(LegalDocumentRenderer::class);
    config(['legal.versions.'.$document => $version]);

    // The shape a real material publication leaves: the archive of the version in force holds the
    // live text, and it is in force today whatever date its label carries — `privacy 2026-09-19`
    // shipped on 2026-09-18 exactly that way. An archive that disagrees with the live text is what
    // `seals()` refuses, so a divergent fixture here would prove the refusal, not the reach.
    $content = $renderer->renderAllLocales($document);

    LegalDocumentVersion::query()->updateOrCreate(
        ['document' => $document, 'version' => $version],
        [
            'effective_at' => Carbon::now(),
            'published_at' => Carbon::now(),
            'material_change' => true,
            'requires_reacceptance' => $requiresReacceptance,
            'change_summary' => null,
            'content' => $content,
            'content_hash' => $renderer->hash($content),
        ],
    );
}

function backfilledUser(): User
{
    return User::factory()->create(['registered_via' => 'email', 'email_verified_at' => now()]);
}

it('backfills the version in force for every configured document', function (): void {
    publishLegalArchive();
    $user = backfilledUser();

    $this->artisan('consents:backfill --apply')->assertExitCode(0);

    $held = UserConsent::query()->where('user_id', $user->getKey())->pluck('version', 'document')->all();

    expect($held)->toBe([
        'offer' => (string) config('legal.versions.offer'),
        'privacy' => (string) config('legal.versions.privacy'),
        'terms' => (string) config('legal.versions.terms'),
    ]);
});

it('reaches past a clause published as requiring re-acceptance', function (): void {
    publishLegalArchive();
    $user = backfilledUser();

    publishMaterialVersion('offer', '2026-09-19');

    $this->artisan('consents:backfill --apply')->assertExitCode(0);

    $offers = UserConsent::query()
        ->where('user_id', $user->getKey())
        ->where('document', 'offer')
        ->pluck('version')
        ->all();

    expect($offers)->toBe(['2026-09-19']);
});

it('reaches past a material change that does not require re-acceptance', function (): void {
    publishLegalArchive();
    $user = backfilledUser();

    // Derived, not literal: the version in force moves whenever a document is republished.
    $next = Carbon::parse((string) config('legal.versions.privacy'))->addDay()->toDateString();
    publishMaterialVersion('privacy', $next, requiresReacceptance: false);

    $this->artisan('consents:backfill --apply')->assertExitCode(0);

    $held = UserConsent::query()
        ->where('user_id', $user->getKey())
        ->where('document', 'privacy')
        ->pluck('version')
        ->all();

    expect($held)->toBe([$next]);
});

it('leaves the re-consent gate nothing to ask about', function (): void {
    publishLegalArchive();
    $user = backfilledUser();

    publishMaterialVersion('offer', '2026-09-19');

    $this->artisan('consents:backfill --apply')->assertExitCode(0);

    expect(app(ConsentService::class)->missingDocuments($user->refresh()))->toBe([]);
});

it('writes a document whose only published version is material', function (): void {
    publishLegalArchive(['privacy', 'terms']);
    $user = backfilledUser();

    publishMaterialVersion('offer', '2026-09-19');

    $this->artisan('consents:backfill --apply')->assertExitCode(0);

    $held = UserConsent::query()->where('user_id', $user->getKey())->pluck('version', 'document')->all();

    expect($held)->toHaveKey('offer')
        ->and($held['offer'])->toBe('2026-09-19');
});

it('writes nothing for a document that has no published version', function (): void {
    publishLegalArchive(['privacy', 'terms']);
    $user = backfilledUser();

    $this->artisan('consents:backfill --apply')->assertExitCode(0);

    $documents = UserConsent::query()->where('user_id', $user->getKey())->pluck('document')->all();

    expect($documents)->not->toContain('offer')
        ->and($documents)->toContain('privacy')
        ->and($documents)->toContain('terms');
});

it('seals from the archived row when the version in force is not published', function (): void {
    publishLegalArchive();
    $published = (string) config('legal.versions.privacy');
    $archived = LegalDocumentVersion::query()
        ->where('document', 'privacy')
        ->where('version', $published)
        ->value('content_hash');

    $user = backfilledUser();

    // The privacy text renders the retention window (REG-19), so moving it changes what the document
    // says without touching a file. The version in force is now one nobody published, so the live
    // text genuinely differs from the archived text the claim has to point at.
    config()->set('legal.identifier_retention_days', 400);
    config()->set('legal.versions.privacy', Carbon::parse($published)->addDay()->toDateString());

    expect(app(LegalDocumentRenderer::class)->hash(app(LegalDocumentRenderer::class)->renderAllLocales('privacy')))
        ->not->toBe($archived);

    // The seal is the archived row's, and the claim is behind the version in force, so the rows
    // land and the command still refuses — the two halves QA-02 separated.
    $this->artisan('consents:backfill --apply')->assertExitCode(1);

    $row = UserConsent::query()
        ->where('user_id', $user->getKey())
        ->where('document', 'privacy')
        ->firstOrFail();

    expect($row->version)->toBe($published)
        ->and($row->content_hash)->toBe($archived);
});

/*
 * DB-08: every case above runs one account, so `chunkById`'s cursor and the insert batching — the
 * two mechanisms the cutover step depends on at 36 496 accounts — were never exercised.
 */
it('crosses chunk boundaries without skipping or re-writing an account', function (): void {
    publishLegalArchive();

    // 100 is the floor the command clamps `--chunk` to, so the page count is what makes the cursor
    // observable: 250 accounts is three pages, and the predicate turns false behind the cursor as
    // each page is written. An offset pager would skip the accounts the previous page displaced.
    $accounts = 250;
    User::factory()->count($accounts)->create(['registered_via' => 'email', 'email_verified_at' => now()]);

    $this->artisan('consents:backfill --apply --chunk=100')->assertExitCode(0);

    expect(UserConsent::query()->count())->toBe($accounts * 3)
        ->and(UserConsent::query()->distinct()->count('user_id'))->toBe($accounts);

    // Idempotent: the unique index is the guard, so a second pass offers the same rows and writes none.
    $this->artisan('consents:backfill --apply --chunk=100')->assertExitCode(0);

    expect(UserConsent::query()->count())->toBe($accounts * 3);
});

/*
 * SEC-06: the resolver may claim an older published version than the one in force, while
 * `gateState()` accepts only an exact match — two readers of one fact. A run that reported success
 * on a partial claim would leave G-25 reading the cutover step as complete.
 */
it('names the version it claims and refuses when it is behind the one in force', function (): void {
    publishLegalArchive();
    $inForce = (string) config('legal.versions.offer');

    $this->artisan('consents:backfill')
        ->expectsOutputToContain("offer: claiming {$inForce} (configured {$inForce}).")
        ->assertExitCode(0);

    // The version in force moves without an archive row, so the claim falls back to the published
    // one below it and no longer satisfies the gate.
    config()->set('legal.versions.offer', Carbon::parse($inForce)->addDay()->toDateString());
    $behind = (string) config('legal.versions.offer');

    $this->artisan('consents:backfill')
        ->expectsOutputToContain("offer: claiming {$inForce} (configured {$behind}).")
        ->expectsOutputToContain('Claiming an older version than the one in force for: offer.')
        ->assertExitCode(1);
});

/*
 * QA-02: the non-zero exit is what G-25 reads, and it may not cost the accounts the claim does
 * reach. The rows land and the command still refuses.
 */
it('writes the rows it can and still exits non-zero on a behind-version claim', function (): void {
    publishLegalArchive();
    $inForce = (string) config('legal.versions.offer');
    backfilledUser();
    backfilledUser();

    config()->set('legal.versions.offer', Carbon::parse($inForce)->addDay()->toDateString());

    $this->artisan('consents:backfill --apply')->assertExitCode(1);

    expect(UserConsent::query()->where('document', 'offer')->where('version', $inForce)->count())->toBe(2);
});
