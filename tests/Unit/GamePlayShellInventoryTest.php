<?php

use Symfony\Component\Finder\Finder;

const GAMES_WITHOUT_A_RESULT_WINDOW = [
    'baraban.blade.php' => 'the wheel has no end',
    'chess/lesson.blade.php' => 'the lesson ends in its own column, beside the board',
    'online-quiz-live.blade.php' => 'the places keep their stage for the class',
];

const RETIRED_SHELL_PARTS = [
    'view-controls-panel',
    'view-group--zoom',
    'view-group--background',
    'modal-score',
    'modal-stat',
    'new-record-text',
];

/** @return array<string, string> */
function gamePlayPages(): array
{
    $root = dirname(__DIR__, 2).'/resources/views/pages/games';
    $pages = [];

    foreach (Finder::create()->files()->in($root)->name('*.blade.php')->notPath('partials') as $file) {
        $source = $file->getContents();

        if (preg_match('/<x-games\.play-topbar[\s>]|class="[^"]*\bview-controls[\s"]|data-chess-page="(?:bot|game|lesson)"/', $source) === 1) {
            $pages[str_replace('\\', '/', $file->getRelativePathname())] = $source;
        }
    }

    ksort($pages);

    return $pages;
}

it('finds the play page of every game', function (): void {
    expect(array_keys(gamePlayPages()))->toContain(
        'baraban.blade.php', 'chess/bot.blade.php', 'chess/game.blade.php', 'chess/lesson.blade.php', 'free/colors.blade.php',
        'free/flags.blade.php', 'free/memory.blade.php', 'free/mental-arithmetic.blade.php', 'grouping-play.blade.php', 'jeopardy-play.blade.php',
        'match-pairs.blade.php', 'odd-one-out.blade.php', 'online-quiz-live.blade.php', 'online.blade.php',
        'speed-reading-board.blade.php', 'tickets-play.blade.php', 'true-false.blade.php', 'tug-of-war.blade.php',
    );
});

it('ends every game in the shared result window', function (): void {
    $own = array_filter(
        gamePlayPages(),
        fn (string $source, string $page): bool => ! isset(GAMES_WITHOUT_A_RESULT_WINDOW[$page]) && ! str_contains($source, '<x-game.result-window'),
        ARRAY_FILTER_USE_BOTH,
    );

    expect(array_keys($own))->toBe([]);
});

it('keeps the settings of every game in the shared card', function (): void {
    $own = array_filter(gamePlayPages(), fn (string $source): bool => preg_match('/class="[^"]*\bview-controls[\s"]/', $source) === 1
        && ! (str_contains($source, '<x-game.settings-card') && str_contains($source, 'view-controls--card')));

    expect(array_keys($own))->toBe([]);
});

it('brings no part of the retired window or settings row back', function (): void {
    $found = [];

    foreach (gamePlayPages() as $page => $source) {
        foreach (RETIRED_SHELL_PARTS as $part) {
            if (preg_match('/class="[^"]*\b'.preg_quote($part, '/').'\b/', $source) === 1) {
                $found[] = "{$page}: {$part}";
            }
        }
    }

    expect($found)->toBe([]);
});
