<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

if (! function_exists('playBucketKeys')) {
    /**
     * @return array<int, string>
     */
    function playBucketKeys(string $uri, string $method = 'GET'): array
    {
        $request = Request::create($uri, $method);
        $route = Route::getRoutes()->match($request);
        $request->setRouteResolver(fn () => $route);

        return array_map(
            fn (object $limit): string => (string) $limit->key,
            array_values((array) (RateLimiter::limiter('games.play'))($request)),
        );
    }
}

it('gives every demo slug its own play bucket', function (): void {
    $biology = playBucketKeys('/uz/games/tug-of-war/biology/questions');
    $math = playBucketKeys('/uz/games/tug-of-war/math/questions');

    expect($biology)->not->toBeEmpty()
        ->and($biology)->not->toBe($math)
        ->and($biology[0])->toContain('games.play|games.tug-of-war.demo.questions|biology')
        ->and($math[0])->toContain('games.play|games.tug-of-war.demo.questions|math');
});

it('separates a demo bucket from the content set bucket of the same game', function (): void {
    $demo = playBucketKeys('/uz/games/tug-of-war/biology/questions');
    $set = playBucketKeys('/uz/games/tug-of-war/2c1b6a6e-4f2f-4a1b-9d2e-8f7a6b5c4d3e/questions');

    expect($set)->not->toBe($demo)
        ->and($set[0])->toContain('games.play|games.tug-of-war.questions|2c1b6a6e-4f2f-4a1b-9d2e-8f7a6b5c4d3e');
});

it('keys a play route without a subject parameter on the route name, never on a shared literal', function (): void {
    $answer = playBucketKeys('/uz/games/baraban/answer', 'POST');
    $divide = playBucketKeys('/uz/api/baraban/rosters/2c1b6a6e-4f2f-4a1b-9d2e-8f7a6b5c4d3e/divide', 'POST');

    expect($answer[0])->toContain('games.play|games.baraban.answer')
        ->and($answer[0])->not->toContain('|set')
        ->and($answer)->not->toBe($divide)
        ->and($divide[0])->toContain('games.play|games.baraban.rosters.divide|2c1b6a6e-4f2f-4a1b-9d2e-8f7a6b5c4d3e');
});

it('gives one set one play bucket however its address is spelled', function (string $uri, string $method): void {
    $lower = playBucketKeys($uri, $method);
    $upper = playBucketKeys(str_replace('2c1b6a6e-4f2f', '2C1B6a6E-4F2f', $uri), $method);

    expect($lower)->not->toBeEmpty()->and($upper)->toBe($lower);
})->with([
    'a set' => ['/uz/games/tug-of-war/2c1b6a6e-4f2f-4a1b-9d2e-8f7a6b5c4d3e/questions', 'GET'],
    'a roster' => ['/uz/api/baraban/rosters/2c1b6a6e-4f2f-4a1b-9d2e-8f7a6b5c4d3e/divide', 'POST'],
]);

it('puts every spelling of an address in digits of another script into one play bucket', function (): void {
    $keys = fn (string $start): array => playBucketKeys('/uz/games/tug-of-war/'.rawurlencode($start).'c1b6a6e-4f2f-4a1b-9d2e-8f7a6b5c4d3e/questions');

    expect($keys('٢'))->not->toBeEmpty()
        ->and($keys('٢'))->toBe($keys('२'))
        ->and($keys('٢'))->not->toBe($keys('2'));
});
