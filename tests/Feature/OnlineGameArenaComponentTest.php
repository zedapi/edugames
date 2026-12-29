<?php

use Illuminate\Support\Facades\Blade;

function arenaHtml(string $markup): string
{
    return str_replace(rtrim(url('/'), '/').'/', '/', Blade::render($markup));
}

function arenaNode(string $html): DOMXPath
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8">'.$html);
    libxml_clear_errors();

    return new DOMXPath($document);
}

function arenaFixture(): array
{
    return [
        'live' => arenaHtml('<x-online-game.arena :live="true" moment="scene" />'),
        'still' => arenaHtml('<x-online-game.arena :live="false" moment="scene" />'),
        'win' => arenaHtml('<x-online-game.arena :live="false" moment="red-win" />'),
    ];
}

it('is one picture for a screen reader and carries the marks of the page', function (): void {
    $xpath = arenaNode(arenaHtml('<x-online-game.arena :live="true" text="Ko\'k jamoa 2 qadam oldinda" />'));
    $root = $xpath->query('//div[@data-part="arena"]')->item(0);

    expect($root->getAttribute('role'))->toBe('img')
        ->and($root->getAttribute('aria-label'))->toBe("Ko'k jamoa 2 qadam oldinda")
        ->and($root->getAttribute('data-moment'))->toBe('scene')
        ->and($root->getAttribute('data-live'))->toBe('1');

    foreach ($xpath->query('//img') as $image) {
        expect($image->getAttribute('alt'))->toBe('')
            ->and($image->getAttribute('decoding'))->toBe('async')
            ->and($image->getAttribute('width'))->not->toBe('')
            ->and($image->getAttribute('height'))->not->toBe('');
    }
});

it('names itself in the language of the page when no text is given', function (string $locale): void {
    app()->setLocale($locale);

    $root = arenaNode(arenaHtml('<x-online-game.arena :live="false" />'))->query('//div[@data-part="arena"]')->item(0);

    expect($root->getAttribute('aria-label'))->toBe(__('games.online_title'))->not->toBe('games.online_title')
        ->and($root->getAttribute('data-live'))->toBe('0');
})->with(['uz', 'ru', 'en', 'de', 'es']);

it('loads only the first moment with the page', function (string $moment): void {
    $xpath = arenaNode(arenaHtml('<x-online-game.arena moment="'.$moment.'" />'));
    $frames = $xpath->query('//img[@data-frame]');

    expect($frames->length)->toBe(5);

    foreach ($frames as $frame) {
        $name = $frame->getAttribute('data-frame');
        $eager = $name === $moment;
        $set = "/images/games/online-tug/{$name}-700.webp 700w, /images/games/online-tug/{$name}.webp 1100w";

        expect($frame->getAttribute($eager ? 'src' : 'data-src'))->toBe("/images/games/online-tug/{$name}.webp")
            ->and($frame->getAttribute($eager ? 'srcset' : 'data-srcset'))->toBe($set)
            ->and($frame->getAttribute($eager ? 'sizes' : 'data-sizes'))->not->toBe('')
            ->and($frame->hasAttribute('src'))->toBe($eager)
            ->and($frame->hasAttribute('srcset'))->toBe($eager)
            ->and($frame->hasAttribute('loading'))->toBeFalse();
    }
})->with(['scene', 'blue-win']);

it('falls back to the balance for a moment it does not know', function (): void {
    $root = arenaNode(arenaHtml('<x-online-game.arena moment="green-win" />'))->query('//div[@data-part="arena"]')->item(0);

    expect($root->getAttribute('data-moment'))->toBe('scene');
});

it('ships every picture it names at the stated size', function (): void {
    preg_match_all('#/images/games/online-tug/([a-z0-9-]+)\.webp#', implode('', arenaFixture()), $found);
    $names = array_unique($found[1]);

    expect($names)->toHaveCount(12);

    foreach ($names as $name) {
        $path = public_path("images/games/online-tug/{$name}.webp");

        expect(is_file($path))->toBeTrue("{$name} is missing");

        $width = str_starts_with($name, 'ground') ? (str_ends_with($name, '-900') ? 900 : 1400) : (str_ends_with($name, '-700') ? 700 : 1100);

        expect(getimagesize($path)[0])->toBe($width);
    }
});

it('keeps the markup of the browser harness equal to the component', function (): void {
    $path = base_path('tests/browser/support/online-tug-arena.fixture.json');
    $current = json_encode(arenaFixture(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

    if (getenv('UPDATE_ARENA_FIXTURE') === '1') {
        file_put_contents($path, $current);
    }

    expect(file_get_contents($path))->toBe($current);
});
