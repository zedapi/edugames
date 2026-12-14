<?php

use App\Models\ReadingPassage;
use App\Services\Reading\ReadingPassageText;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * The reading screen's two dialogs are measured in a browser before a release, and the
 * markup they are measured on is this fixture: the shipped render of the board itself,
 * so a layout the Blade breaks cannot pass the browser spec. Only the board subtree is
 * stored — the document around it carries per-request tokens and asset tags whose
 * presence depends on what else ran in the process.
 *
 * Regenerate with SPEED_READING_FIXTURE_WRITE=1.
 */
uses(RefreshDatabase::class);

it('keeps the reading board fixture equal to the rendered board', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $body = "Kuz keldi. Bog'da olmalar pishdi. Barglar sarg'ayib, yerga tushmoqda. Anvar va Malika buvisiga yordam berishadi.";

    $passage = ReadingPassage::query()->create([
        'public_id' => '00000000-0000-4000-8000-000000000001',
        'user_id' => null,
        'title' => 'Kuz keldi',
        'language' => 'uz',
        'grade_label' => '3-sinf',
        'body' => $body,
        'word_count' => ReadingPassageText::wordCount($body),
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ]);

    $html = (string) $this->get('/uz/games/speed-reading/'.$passage->public_id)->assertOk()->getContent();

    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();

    $xpath = new DOMXPath($document);
    $board = $xpath->query('//div[contains(@class, "sread-board")]')->item(0);

    expect($board)->not->toBeNull();

    $markup = (string) $document->saveHTML($board);
    // The CSP nonce is minted per request; nothing else inside the board varies.
    $markup = (string) preg_replace('/ nonce="[^"]*"/', ' nonce="harness"', $markup);
    // Routes and assets render against this environment's app URL, which CI does not
    // share, and the harness serves everything from its own origin anyway.
    $markup = str_replace([url('/').'/', str_replace('/', '\/', url('/')).'\/'], ['/', '\/'], $markup);

    $fixture = [
        // The harness needs what the layout loads (Alpine and the shared dialog) as
        // well as the screen's own entry.
        'entries' => ['resources/css/app.css', 'resources/js/app.js', 'resources/js/speed-reading.js'],
        'board' => $markup,
    ];

    $path = base_path('tests/browser/support/speed-reading-board.fixture.json');

    if (getenv('SPEED_READING_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    $stored = json_decode((string) file_get_contents($path), true);

    if (($stored['board'] ?? null) !== $markup) {
        $storedBoard = (string) ($stored['board'] ?? '');
        $offset = strspn($storedBoard ^ $markup, "\0");
        fwrite(STDERR, "\nBOARD FIXTURE DIFF at {$offset}\n stored: ".substr($storedBoard, max(0, $offset - 80), 200)."\n render: ".substr($markup, max(0, $offset - 80), 200)."\n");
    }

    expect($stored)->toBe($fixture);
    expect($markup)->toContain('sread-prepare')
        ->toContain('sread-result__headline')
        ->toContain('sread-word');
});
