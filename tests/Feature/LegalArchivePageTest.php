<?php

use App\Models\LegalDocumentVersion;
use App\Services\Legal\LegalDocumentRenderer;
use App\Support\LegalDocuments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;

uses(RefreshDatabase::class);

/**
 * @param  array<string, array<string, mixed>>|null  $content
 * @param  array<string, string>|null  $summary
 */
function archivedLegalVersion(string $document, string $version, ?array $content = null, ?array $summary = null): LegalDocumentVersion
{
    return LegalDocumentVersion::query()->create([
        'document' => $document,
        'version' => $version,
        'effective_at' => Carbon::parse($version),
        'published_at' => Carbon::parse($version),
        'material_change' => false,
        'requires_reacceptance' => false,
        'change_summary' => $summary,
        'content' => $content ?? [
            'ru' => [
                'title' => 'Архив '.$version,
                'description' => 'Описание '.$version,
                'sections' => [['title' => 'Раздел '.$version, 'body' => 'Текст '.$version, 'items' => []]],
            ],
        ],
        'content_hash' => str_repeat('0', 64),
    ]);
}

it('lists every published version newest first and marks the one in force, in the locale the URL binds', function (): void {
    // The version in force is the older row, so a marker tied to list position rather than to
    // `legal.versions.cookies` lands on the wrong entry.
    config()->set('legal.versions.cookies', '2026-01-10');

    archivedLegalVersion('cookies', '2026-01-10', null, ['uz' => 'Xulosa UZ 2026-01-10', 'ru' => 'Сводка RU 2026-01-10']);
    archivedLegalVersion('cookies', '2026-06-20', null, ['uz' => 'Xulosa UZ 2026-06-20', 'ru' => 'Сводка RU 2026-06-20']);

    $response = $this->get('/ru/legal/cookies/archive')->assertOk();

    // `app.locale` stays uz for the test process, so a summary read from the configured locale
    // instead of the one the URL bound would print the uz text on this page.
    $response->assertSee('Сводка RU 2026-06-20')
        ->assertSee('Сводка RU 2026-01-10')
        ->assertDontSee('Xulosa UZ 2026-06-20')
        ->assertDontSee('Xulosa UZ 2026-01-10');

    $html = $response->getContent();
    $badge = Lang::get('legal.archive.current_badge', [], 'ru');

    // The badge sits above its own row's summary, so standing after the newer row's summary
    // is what places it on the older row.
    expect(substr_count($html, $badge))->toBe(1)
        ->and(strpos($html, 'Сводка RU 2026-06-20'))->toBeLessThan(strpos($html, 'Сводка RU 2026-01-10'))
        ->and(strpos($html, $badge))->toBeGreaterThan(strpos($html, 'Сводка RU 2026-06-20'));
});

it('renders the text stored on the archived row, not the text the locale files hold today', function (): void {
    archivedLegalVersion('cookies', '2026-01-10', [
        'ru' => [
            'title' => 'Заголовок из архива',
            'description' => 'Описание из архива',
            'sections' => [[
                'title' => 'Раздел из архива',
                'body' => 'Этот абзац существует только в архивной строке.',
                'items' => ['Пункт из архива'],
            ]],
        ],
    ]);

    // The live text is what the page prints if it reads `lang/*/legal.php` instead of the
    // snapshot, so the archived fixture has to say something the locale files never say.
    $liveSection = app(LegalDocumentRenderer::class)->render('cookies', 'ru')['sections'][0]['title'];

    expect($liveSection)->not->toBe('Раздел из архива');

    $response = $this->get('/ru/legal/cookies/archive/2026-01-10')->assertOk();

    app()->setLocale('ru');
    $notice = Lang::get('legal.archive.past_notice', ['date' => LegalDocuments::formatDate('2026-01-10')], 'ru');

    $response->assertSee('Заголовок из архива')
        ->assertSee('Раздел из архива')
        ->assertSee('Этот абзац существует только в архивной строке.')
        ->assertSee('Пункт из архива')
        ->assertSee($notice)
        ->assertDontSee($liveSection);
});

it('renders the empty state for a document with no published version', function (): void {
    $this->get('/ru/legal/cookies/archive')
        ->assertOk()
        ->assertSee(Lang::get('legal.archive.empty_title', [], 'ru'))
        ->assertSee(Lang::get('legal.archive.empty_text', [], 'ru'));
});

it('renders an explicit empty state when the archived row holds no text in the reader locale', function (): void {
    archivedLegalVersion('cookies', '2026-01-10', [
        'en' => [
            'title' => 'Archived title',
            'description' => 'Archived description',
            'sections' => [['title' => 'Archived section', 'body' => 'Archived body', 'items' => []]],
        ],
    ]);

    $this->get('/ru/legal/cookies/archive/2026-01-10')
        ->assertOk()
        ->assertSee(Lang::get('legal.archive.missing_locale_title', [], 'ru'))
        ->assertSee(Lang::get('legal.archive.missing_locale_text', [], 'ru'))
        ->assertDontSee('Archived body');
});

it('returns 404 for a version that was never published', function (): void {
    archivedLegalVersion('cookies', '2026-01-10');

    $this->get('/ru/legal/cookies/archive/2019-01-01')->assertNotFound();
});

it('says so when the only archived version is the one in force, instead of listing it as a previous version', function (): void {
    config()->set('legal.versions.cookies', '2026-01-10');
    archivedLegalVersion('cookies', '2026-01-10');

    $this->get('/ru/legal/cookies/archive')
        ->assertOk()
        ->assertSee(Lang::get('legal.archive.only_current', [], 'ru'));

    archivedLegalVersion('cookies', '2025-06-20');

    $this->get('/ru/legal/cookies/archive')
        ->assertOk()
        ->assertDontSee(Lang::get('legal.archive.only_current', [], 'ru'));
});

it('names the document in the archive title, so two documents do not share one', function (): void {
    archivedLegalVersion('cookies', '2026-01-10');

    $cookies = (string) Lang::get('legal.pages.cookies.title', [], 'ru');

    $this->get('/ru/legal/cookies/archive')
        ->assertOk()
        ->assertSee(Lang::get('legal.archive.title_for', ['document' => $cookies], 'ru'), false);

    $this->get('/ru/legal/cookies/archive/2026-01-10')
        ->assertOk()
        ->assertSee(Lang::get('legal.archive.version_title', [
            'document' => 'Архив 2026-01-10',
            'version' => '2026-01-10',
        ], 'ru'), false);
});

it('lists on the change page only a version that published what changed', function (): void {
    archivedLegalVersion('cookies', '2026-01-10');

    $this->get('/ru/legal/changes')
        ->assertOk()
        ->assertSee(Lang::get('legal.archive.changes.empty_title', [], 'ru'))
        ->assertDontSee(Lang::get('legal.archive.no_summary', [], 'ru'));

    archivedLegalVersion('cookies', '2026-06-20', null, ['uz' => 'Xulosa UZ', 'ru' => 'Сводка RU']);

    $this->get('/ru/legal/changes')
        ->assertOk()
        ->assertSee('Сводка RU')
        ->assertDontSee(Lang::get('legal.archive.changes.empty_title', [], 'ru'));
});
