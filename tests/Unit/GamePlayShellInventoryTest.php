<?php

use Symfony\Component\Finder\Finder;

const GAMES_WITHOUT_A_RESULT_WINDOW = [
    'baraban.blade.php' => 'the wheel has no end',
    'chess/lesson.blade.php' => 'the lesson ends in its own column, beside the board',
    'online-quiz-live.blade.php' => 'the places keep their stage for the class',
    'online/create.blade.php' => 'the setup of an online match, before any round',
    'online/partials/match.blade.php' => 'the online match hands over to online/partials/result.blade.php',
];

const GAMES_DRAWN_IN_PARTIALS = [
    'online/partials/match.blade.php',
    'online/partials/result.blade.php',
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

    foreach (GAMES_DRAWN_IN_PARTIALS as $part) {
        $pages[$part] = (string) file_get_contents($root.'/'.$part);
    }

    ksort($pages);

    return $pages;
}

it('finds the play page of every game', function (): void {
    expect(array_keys(gamePlayPages()))->toContain(
        'baraban.blade.php', 'chess/bot.blade.php', 'chess/game.blade.php', 'chess/lesson.blade.php', 'free/colors.blade.php',
        'free/flags.blade.php', 'free/memory.blade.php', 'free/mental-arithmetic.blade.php', 'grouping-play.blade.php', 'jeopardy-play.blade.php',
        'match-pairs.blade.php', 'odd-one-out.blade.php', 'online-quiz-live.blade.php', 'online/create.blade.php',
        'online/partials/match.blade.php', 'online/partials/result.blade.php', 'speed-reading-board.blade.php', 'tickets-play.blade.php', 'true-false.blade.php', 'tug-of-war.blade.php',
    );
});

it('draws the online match and its end on both pages that play it', function (): void {
    $pages = gamePlayPages();

    expect($pages['online/partials/result.blade.php'])->toContain('<x-game.result-window')
        ->and($pages['online/partials/match.blade.php'])->toContain('<x-game.settings-card')->toContain('view-controls--card');

    foreach (['room', 'watch'] as $page) {
        expect((string) file_get_contents(dirname(__DIR__, 2).'/resources/views/pages/games/online/'.$page.'.blade.php'))
            ->toContain("@include('pages.games.online.partials.match'")
            ->toContain("@include('pages.games.online.partials.result'");
    }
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
