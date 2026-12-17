<?php

require_once __DIR__.'/Support.php';

it('keeps config/chess.php equal to the shared contract', function (): void {
    $contract = chessContract();

    foreach ([
        'controls', 'queue_controls', 'arena_controls', 'modes', 'rated_modes', 'results', 'reasons',
        'rating_notes', 'phrases', 'report_reasons', 'leagues', 'provisional_games', 'min_rated_plies',
        'pair_limit', 'arena_min_draw_plies', 'lesson_slugs',
    ] as $key) {
        expect(config('chess.'.$key))->toBe($contract[$key], 'config/chess.php differs from the contract at ['.$key.']');
    }
});

it('derives the rating class of every control from the 600 second rule', function (): void {
    foreach (config('chess.controls') as $key => $control) {
        if ($control['initial'] === null) {
            expect($control['class'])->toBeNull();

            continue;
        }

        $expected = $control['initial'] + 40 * $control['increment'] < 600 ? 'blitz' : 'rapid';
        expect($control['class'])->toBe($expected, $key);
    }
});

it('derives the league borders as written in the brief', function (): void {
    $service = app(App\Services\Chess\ChessRatingService::class);

    expect($service->league(799))->toBe('pawn')
        ->and($service->league(800))->toBe('knight')
        ->and($service->league(999))->toBe('knight')
        ->and($service->league(1000))->toBe('bishop')
        ->and($service->league(1200))->toBe('rook')
        ->and($service->league(1400))->toBe('queen')
        ->and($service->league(1599))->toBe('queen')
        ->and($service->league(1600))->toBe('king');
});
