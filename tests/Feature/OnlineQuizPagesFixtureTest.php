<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function onlineQuizPageMain(string $html): string
{
    $start = strpos($html, '<main');
    expect($start)->not->toBeFalse();

    $end = strrpos($html, '</main>');
    expect($end)->not->toBeFalse();

    $main = substr($html, $start, $end - $start + strlen('</main>'));

    // The CSP nonce is per response; the fixture is about structure, so it is normalised away.
    return (string) preg_replace('/nonce="[^"]*"/', 'nonce="fixture"', $main);
}

it('keeps the browser fixture equal to the rendered live and join pages', function (): void {
    $pages = [
        'live' => '/uz/games/online-quiz/live',
        'room' => '/uz/games/online-quiz/room',
    ];

    $rendered = [];

    foreach ($pages as $name => $path) {
        $response = $this->get($path);
        $response->assertOk();
        $rendered[$name] = onlineQuizPageMain($response->getContent());
    }

    $path = base_path('tests/browser/support/online-quiz-pages.fixture.json');

    if (env('ONLINE_QUIZ_PAGES_FIXTURE_WRITE')) {
        file_put_contents($path, json_encode($rendered, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)."\n");
    }

    expect(file_exists($path))->toBeTrue();

    $stored = json_decode((string) file_get_contents($path), true);

    expect($stored)->toBeArray();
    expect(array_keys($stored))->toEqualCanonicalizing(array_keys($rendered));

    foreach ($rendered as $name => $markup) {
        expect($stored[$name])->toBe($markup, "The {$name} page fixture is stale: re-run with ONLINE_QUIZ_PAGES_FIXTURE_WRITE=1.");
    }
});
