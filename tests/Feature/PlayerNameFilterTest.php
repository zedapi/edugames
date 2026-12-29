<?php

use App\Services\Games\FreeGameLeaderboardService;

function playerNameRefused(string $name): bool
{
    return (new ReflectionMethod(FreeGameLeaderboardService::class, 'containsBadWord'))
        ->invoke(app(FreeGameLeaderboardService::class), $name);
}

it('judges the shared table of player names as the room server and the browser do', function (): void {
    $names = json_decode((string) file_get_contents(base_path('tests/fixtures/player-names.json')), true, 512, JSON_THROW_ON_ERROR);

    expect(array_values(array_filter($names['allowed'], playerNameRefused(...))))->toBe([])
        ->and(array_values(array_filter($names['refused'], fn (string $name): bool => ! playerNameRefused($name))))->toBe([]);
});

it('hands the inside mark to the browser with the list', function (): void {
    $entries = $this->get('/uz/api/free-games/bad-words')->assertOk()->json();
    $marks = array_column($entries, 'inside', 'word');

    expect($marks['Jalab'] ?? null)->toBeTrue()
        ->and($marks)->not->toHaveKey('Mol')
        ->and(array_column($entries, 'word'))->toContain('mol');
});

it('publishes no name made of invisible letters', function (): void {
    $resolve = new ReflectionMethod(FreeGameLeaderboardService::class, 'resolveUsername');

    expect($resolve->invoke(app(FreeGameLeaderboardService::class), null, "\u{3164}\u{FFA0}\u{115F}\u{1160}\u{200B}"))->toBe('')
        ->and($resolve->invoke(app(FreeGameLeaderboardService::class), null, "Ka\u{3164}mola"))->toBe('Kamola');
});
