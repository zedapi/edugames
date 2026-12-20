<?php

use App\Models\LegalDocumentVersion;
use App\Models\User;
use App\Models\UserConsent;
use App\Services\Legal\ConsentContext;
use App\Services\Legal\ConsentService;
use App\Services\Legal\LegalDocumentRenderer;
use App\Support\LegalDocuments;
use App\Support\Localization;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Lang;

uses(RefreshDatabase::class);

function publishedHashFor(string $document): string
{
    $renderer = app(LegalDocumentRenderer::class);

    return $renderer->hash($renderer->renderAllLocales($document));
}

// `terms` is this file's fixture document because its label is the day it took effect. `cookies`
// and `privacy` are both labelled a day ahead of theirs, so publishing either without naming the
// date is refused for a future effective date — a different refusal than any case here is about.
it('publishes the snapshot at the version config names, under the hash of the rendered text', function (): void {
    $this->artisan('legal:publish-version', ['document' => 'terms', '--apply' => true])
        ->assertSuccessful();

    $row = LegalDocumentVersion::current('terms');

    expect($row)->not->toBeNull()
        ->and($row->version)->toBe(LegalDocuments::version('terms'))
        ->and($row->content_hash)->toBe(publishedHashFor('terms'))
        ->and($row->effective_at->toDateString())->toBe(LegalDocuments::version('terms'))
        ->and($row->published_at)->not->toBeNull()
        ->and($row->material_change)->toBeFalse()
        ->and($row->requires_reacceptance)->toBeFalse()
        ->and($row->change_summary)->toBeNull();
});

it('captures every enabled locale, each in its own language', function (): void {
    // `legal.versions.privacy` names the change, not the day it takes effect, and it is
    // currently labelled a day ahead of the date it was published on. Publishing it here
    // without naming the date would be refused for a future effective date, which is a
    // different refusal than any case in this file is about.
    $this->artisan('legal:publish-version', ['document' => 'privacy', '--apply' => true, '--effective-at' => now()->toDateString()])
        ->assertSuccessful();

    $row = LegalDocumentVersion::current('privacy');
    $titles = [];

    foreach (Localization::enabledLocales() as $locale) {
        $snapshot = $row->contentFor($locale);

        expect($snapshot)->not->toBeNull("the {$locale} text is missing from the snapshot")
            ->and($snapshot['title'])->toBe(Lang::get('legal.pages.privacy.title', [], $locale, false))
            ->and($snapshot['sections'])->not->toBeEmpty();

        $titles[] = $snapshot['title'];
    }

    // Five documents, not one document copied five times: a fallback locale would archive
    // the English text as the German one and the count would drop.
    expect($titles)->toHaveCount(5)
        ->and(array_unique($titles))->toHaveCount(5);
});

it('archives the substituted retention window, not the placeholder', function (): void {
    config()->set('legal.identifier_retention_days', 400);

    $this->artisan('legal:publish-version', ['document' => 'privacy', '--apply' => true, '--effective-at' => now()->toDateString()])
        ->assertSuccessful();

    $sections = LegalDocumentVersion::current('privacy')->contentFor('uz')['sections'];
    $lines = collect($sections)->flatMap(fn (array $section): array => array_merge([$section['body']], $section['items']));

    expect($lines->contains(fn (string $line): bool => str_contains($line, '400')))->toBeTrue()
        ->and($lines->contains(fn (string $line): bool => str_contains($line, ':days')))->toBeFalse();
});

it('refuses to rewrite a published version once the text behind it changed', function (): void {
    $this->artisan('legal:publish-version', ['document' => 'privacy', '--apply' => true, '--effective-at' => now()->toDateString()])
        ->assertSuccessful();

    $published = LegalDocumentVersion::current('privacy');

    // The published retention window is rendered into the text, so moving it changes the
    // document without touching `legal.versions.privacy` - the drift the archive exists to catch.
    config()->set('legal.identifier_retention_days', 999);

    expect(publishedHashFor('privacy'))->not->toBe($published->content_hash);

    $this->artisan('legal:publish-version', ['document' => 'privacy', '--apply' => true, '--effective-at' => now()->toDateString()])
        ->assertFailed();

    $stored = LegalDocumentVersion::current('privacy');

    expect(LegalDocumentVersion::query()->forDocument('privacy')->count())->toBe(1)
        ->and($stored->content_hash)->toBe($published->content_hash)
        ->and($stored->content)->toBe($published->content);
});

it('writes nothing on a second run over unchanged text', function (): void {
    $this->artisan('legal:publish-version', ['document' => 'terms', '--apply' => true])
        ->assertSuccessful();

    $published = LegalDocumentVersion::current('terms');

    // The second run is two days later, so a silent overwrite moves `published_at` where an
    // immediate re-run would have written the same second back.
    $this->travel(2)->days();

    $this->artisan('legal:publish-version', ['document' => 'terms', '--apply' => true])
        ->assertSuccessful();

    $stored = LegalDocumentVersion::current('terms');

    expect(LegalDocumentVersion::query()->forDocument('terms')->count())->toBe(1)
        ->and($stored->published_at->equalTo($published->published_at))->toBeTrue()
        ->and($stored->updated_at->equalTo($published->updated_at))->toBeTrue();
});

it('cannot hold two rows for one document version', function (): void {
    $this->artisan('legal:publish-version', ['document' => 'terms', '--apply' => true])
        ->assertSuccessful();

    $published = LegalDocumentVersion::current('terms');

    expect(fn () => LegalDocumentVersion::query()->create([
        'document' => $published->document,
        'version' => $published->version,
        'effective_at' => $published->effective_at,
        'published_at' => now(),
        'material_change' => false,
        'requires_reacceptance' => false,
        'change_summary' => null,
        'content' => $published->content,
        'content_hash' => $published->content_hash,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('previews without writing', function (): void {
    $this->artisan('legal:publish-version', ['document' => 'terms'])
        ->assertSuccessful();

    expect(LegalDocumentVersion::query()->count())->toBe(0);
});

it('publishes a snapshot for every document config/legal.php names a version for', function (): void {
    // `--effective-at` describes one document, so the run over all of them cannot carry it:
    // privacy and cookies, whose labels run a day ahead of the date they took effect, name
    // their date first and the sweep then finds them already published.
    $this->artisan('legal:publish-version', ['document' => 'cookies', '--apply' => true, '--effective-at' => now()->toDateString()])
        ->assertSuccessful();

    $this->artisan('legal:publish-version', ['document' => 'privacy', '--apply' => true, '--effective-at' => now()->toDateString()])
        ->assertSuccessful();

    $this->artisan('legal:publish-version', ['--apply' => true])
        ->assertSuccessful();

    $configured = LegalDocuments::versions();

    expect($configured)->not->toBeEmpty();

    foreach ($configured as $document => $version) {
        $row = LegalDocumentVersion::current($document);

        expect($row)->not->toBeNull("the archive holds no published {$document} at {$version}")
            ->and($row->version)->toBe($version)
            ->and($row->content_hash)->toBe(publishedHashFor($document));
    }

    expect(LegalDocumentVersion::query()->count())->toBe(count($configured));
});

it('records the change tier and the per-locale summary the re-consent screen shows', function (): void {
    foreach (Localization::enabledLocales() as $locale) {
        Lang::get('legal.contact_email', [], $locale, false);
        Lang::addLines(['legal.test_change_summary' => 'summary-'.$locale], $locale);
    }

    $this->artisan('legal:publish-version', [
        'document' => 'terms',
        '--apply' => true,
        '--material-change' => true,
        '--requires-reacceptance' => true,
        '--summary-key' => 'legal.test_change_summary',
    ])->assertSuccessful();

    $row = LegalDocumentVersion::current('terms');

    expect($row->material_change)->toBeTrue()
        ->and($row->requires_reacceptance)->toBeTrue()
        ->and(array_keys($row->change_summary))->toHaveCount(5)
        ->and($row->summaryFor('uz'))->toBe('summary-uz')
        ->and($row->summaryFor('de'))->toBe('summary-de');
});

it('refuses to restate the tier of a version that is already published', function (): void {
    foreach (Localization::enabledLocales() as $locale) {
        Lang::get('legal.contact_email', [], $locale, false);
        Lang::addLines(['legal.test_change_summary' => 'summary-'.$locale], $locale);
    }

    $this->artisan('legal:publish-version', ['document' => 'terms', '--apply' => true])
        ->assertSuccessful();

    $this->artisan('legal:publish-version', [
        'document' => 'terms',
        '--apply' => true,
        '--material-change' => true,
        '--requires-reacceptance' => true,
        '--summary-key' => 'legal.test_change_summary',
    ])->assertFailed();

    $row = LegalDocumentVersion::current('terms');

    expect($row->material_change)->toBeFalse()
        ->and($row->requires_reacceptance)->toBeFalse()
        ->and($row->change_summary)->toBeNull();
});

it('refuses a re-acceptance tier that publishes no change summary', function (): void {
    $this->artisan('legal:publish-version', [
        'document' => 'terms',
        '--apply' => true,
        '--material-change' => true,
        '--requires-reacceptance' => true,
    ])->assertFailed();

    expect(LegalDocumentVersion::query()->count())->toBe(0);
});

/**
 * DB-06: MySQL normalizes a `json` column and hands the keys back in its own order, so a
 * digest taken over insertion order cannot be recomputed from the archived row — the seal
 * would verify only against the locale files the archive exists to outlive. Proved against
 * the live MySQL row on 2026-09-17: the stored snapshot rehashed to a different digest.
 * SQLite preserves order, so the property is asserted directly instead of through a driver.
 */
it('hashes a snapshot the same however the stored object orders its keys', function (): void {
    $renderer = app(LegalDocumentRenderer::class);
    $content = $renderer->renderAllLocales('privacy');

    $shuffled = [];

    foreach ($content as $locale => $document) {
        $shuffled[$locale] = array_reverse($document, true);
    }

    // The reversal has to actually move a key, or the case proves nothing.
    expect(array_keys($shuffled['uz']))->not->toBe(array_keys($content['uz']))
        ->and($renderer->hash($shuffled))->toBe($renderer->hash($content));

    // Section and item order carries meaning and must still change the digest.
    $resequenced = $content;
    $resequenced['uz']['sections'] = array_reverse($resequenced['uz']['sections']);

    expect($renderer->hash($resequenced))->not->toBe($renderer->hash($content));
});

it('refuses to publish a version that takes effect in the future', function (): void {
    // Every archive page states that a version is either in force or superseded, and a date
    // still to come is neither, so both sentences would be false for such a row.
    $this->artisan('legal:publish-version cookies --apply --effective-at='.now()->addDay()->toDateString())
        ->assertExitCode(1);

    expect(LegalDocumentVersion::query()->forDocument('cookies')->exists())->toBeFalse();

    $this->artisan('legal:publish-version cookies --apply --effective-at='.now()->toDateString())
        ->assertExitCode(0);

    expect(LegalDocumentVersion::current('cookies'))->not->toBeNull();
});

it('reads the effective date of a published version off the row, not off its version label', function (): void {
    // A version may be labelled with a date later than the day it takes effect: the label names the
    // change, `--effective-at` names the day. Once the row exists that date is stored and immutable,
    // so recomputing it from the label makes `--check` refuse a correctly published archive until
    // the label's own date arrives, and a deploy gated on the command stays red for no reason.
    $tomorrow = now()->addDay()->toDateString();
    config(['legal.versions.cookies' => $tomorrow]);

    $this->artisan('legal:publish-version cookies --apply --effective-at='.now()->toDateString())
        ->assertExitCode(0);

    expect(LegalDocumentVersion::current('cookies')->version)->toBe($tomorrow);

    $this->artisan('legal:publish-version cookies --check')->assertExitCode(0);
});

it('exits non-zero under --check while a configured version is unpublished', function (): void {
    // A drifted version already fails, but an unpublished one only "would publish": without this
    // the command reports success in the exact state that refuses every acceptance (O-109).
    $this->artisan('legal:publish-version --check')->assertExitCode(1);

    // Published under an explicit date because their labels run a day ahead of it. The sweep
    // below must read those stored dates and not the labels, or --check stays red on an archive
    // that is complete.
    $this->artisan('legal:publish-version privacy --apply --effective-at='.now()->toDateString())->assertExitCode(0);
    $this->artisan('legal:publish-version cookies --apply --effective-at='.now()->toDateString())->assertExitCode(0);

    $this->artisan('legal:publish-version --check')->assertExitCode(1);

    $this->artisan('legal:publish-version --apply')->assertExitCode(0);

    $this->artisan('legal:publish-version --check')->assertExitCode(0);
    $this->artisan('legal:publish-version --check --apply')->assertExitCode(1);
});

it('reports a consent row whose seal no longer agrees with the archive', function (): void {
    publishLegalArchive();

    $user = User::factory()->create(['email_verified_at' => now()]);
    app(ConsentService::class)->recordRegistrationAcceptance($user, new ConsentContext('registration', 'uz'));

    $this->artisan('legal:verify-consents')->assertExitCode(0);

    $row = UserConsent::query()->where('user_id', $user->getKey())->firstOrFail();
    $row->forceFill(['content_hash' => str_repeat('a', 64)])->save();

    $this->artisan('legal:verify-consents')->assertExitCode(1);

    // A row written before the seal existed is a known gap, not a contradiction, so it fails the
    // run only when the caller asks for it.
    $row->forceFill(['content_hash' => null])->save();

    $this->artisan('legal:verify-consents')->assertExitCode(0);
    $this->artisan('legal:verify-consents --strict')->assertExitCode(1);
});

/*
 * SEC-07: `seals()` refuses a row naming an unpublished version at write time, and this command is
 * the one reader that can find one afterwards — but it counted such rows and still passed, so the
 * failure the seal exists to prevent had no after-the-fact detector.
 */
it('fails --strict on a consent row naming a version the archive never published', function (): void {
    publishLegalArchive();

    $user = User::factory()->create(['email_verified_at' => now()]);
    app(ConsentService::class)->recordRegistrationAcceptance($user, new ConsentContext('registration', 'uz'));

    $row = UserConsent::query()->where('user_id', $user->getKey())->where('document', 'offer')->firstOrFail();

    // The row keeps a real seal; only the version it names is one the archive does not hold, which
    // is exactly the shape a hand-written or mis-migrated row would have.
    $row->forceFill(['version' => '1999-01-01'])->save();

    $this->artisan('legal:verify-consents')->assertExitCode(0);
    $this->artisan('legal:verify-consents --strict')->assertExitCode(1);
});
