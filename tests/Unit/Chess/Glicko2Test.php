<?php

use App\Services\Chess\Glicko2;
use App\Services\Chess\ChessIdentity;

it('reproduces the worked example of the Glicko-2 paper', function (): void {
    $next = (new Glicko2(0.5))->update(1500, 200, 0.06, [
        [1400, 30, 1.0],
        [1550, 100, 0.0],
        [1700, 300, 0.0],
    ]);

    expect($next['rating'])->toEqualWithDelta(1464.06, 0.01)
        ->and($next['deviation'])->toEqualWithDelta(151.52, 0.01)
        ->and($next['volatility'])->toEqualWithDelta(0.05999, 0.00001);
});

it('moves an unrated pair by 162 points after one decisive game', function (): void {
    $glicko = new Glicko2(0.5, 45);

    $winner = $glicko->update(1000, 350, 0.06, [[1000, 350, 1.0]]);
    $loser = $glicko->update(1000, 350, 0.06, [[1000, 350, 0.0]]);

    expect(round($winner['rating']))->toBe(1162.0)
        ->and(round($loser['rating']))->toBe(838.0);
});

it('never lets the deviation fall under the configured floor', function (): void {
    $next = (new Glicko2(0.5, 45))->update(1500, 46, 0.06, [[1500, 46, 0.5], [1500, 46, 0.5], [1500, 46, 0.5], [1500, 46, 0.5]]);

    expect($next['deviation'])->toBeGreaterThanOrEqual(45.0);
});

it('only grows the deviation when no game was played in the period', function (): void {
    $next = (new Glicko2(0.5, 45))->update(1200, 100, 0.06, []);

    expect($next['rating'])->toEqualWithDelta(1200.0, 0.0001)
        ->and($next['deviation'])->toBeGreaterThan(100.0);
});

it('maps public ids to account ids and back, and refuses malformed ones', function (): void {
    expect(ChessIdentity::pid(11))->toBe('100011')
        ->and(ChessIdentity::userIdFromPid('100011'))->toBe(11)
        ->and(ChessIdentity::userIdFromPid('100000'))->toBeNull()
        ->and(ChessIdentity::userIdFromPid('abc123'))->toBeNull()
        ->and(ChessIdentity::userIdFromPid('99999'))->toBeNull()
        ->and(ChessIdentity::handle(11, ''))->toBe('user-100011')
        ->and(ChessIdentity::handle(11, 'malika.sh'))->toBe('malika.sh');
});
