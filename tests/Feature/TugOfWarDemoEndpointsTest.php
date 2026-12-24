<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    keepBrowserSession($this);
    $this->analyticsRedis = fakeAnalyticsRedis();
});

it('returns 404 for an unknown tug of war demo slug', function (): void {
    $this->get('/uz/games/tug-of-war/no-such-demo')
        ->assertNotFound();

    $this->getJson('/uz/games/tug-of-war/no-such-demo/questions')
        ->assertNotFound();
});

it('renders a known tug of war demo play page wired to its questions endpoint', function (): void {
    $html = $this->get('/uz/games/tug-of-war/biology')
        ->assertOk()
        ->getContent();

    // The play config is embedded as JSON, so slashes arrive escaped.
    expect(str_replace('\/', '/', $html))
        ->toContain('/uz/games/tug-of-war/biology/questions');
});

it('serves demo questions in the play shape and never caches them', function (): void {
    $response = $this->getJson('/uz/games/tug-of-war/biology/questions')
        ->assertOk();

    $questions = $response->json();

    expect($questions)->toBeArray()->not->toBeEmpty()
        ->and($questions[0])->toHaveKeys(['question', 'h', 'options'])
        ->and($questions[0]['options'])->toBeArray()->not->toBeEmpty();

    $cacheControl = (string) $response->headers->get('Cache-Control');

    expect($cacheControl)
        ->toContain('private')
        ->toContain('no-store');
});

it('keeps a separate play ceiling for each tug of war demo slug', function (): void {
    for ($i = 0; $i < 60; $i++) {
        $this->getJson('/uz/games/tug-of-war/biology/questions')->assertOk();
    }

    $this->getJson('/uz/games/tug-of-war/biology/questions')->assertStatus(429);

    $this->getJson('/uz/games/tug-of-war/math/questions')->assertOk();
});

it('refuses an impossible elapsed time on a round that started and ended in the same second', function (): void {
    $html = $this->get('/uz/games/tug-of-war/biology')->assertOk()->getContent();

    preg_match('/playToken:\s*"([a-f0-9]{40})"/', $html, $matches);
    $playToken = (string) ($matches[1] ?? '');

    expect($playToken)->not->toBe('');

    $round = $this->postJson('/uz/games/tug-of-war/biology/rounds', [
        'play_token' => $playToken,
    ])->assertOk()->json();

    // The whole round happens inside one wall-clock second, so the server-side
    // elapsed time is exactly zero: the hour this client claims still has to lose.
    $this->postJson('/uz/games/tug-of-war/biology/results', [
        'play_token' => (string) $round['play_token'],
        'round_token' => (string) $round['round_token'],
        'winner' => 'left',
        'reason' => 'rope',
        'elapsed_ms' => 3600000,
    ])
        ->assertStatus(422)
        ->assertJson(['ok' => false, 'error' => 'Invalid elapsed time']);
});

it('accepts an elapsed time the round could plausibly have taken', function (): void {
    $html = $this->get('/uz/games/tug-of-war/math')->assertOk()->getContent();

    preg_match('/playToken:\s*"([a-f0-9]{40})"/', $html, $matches);
    $playToken = (string) ($matches[1] ?? '');

    $round = $this->postJson('/uz/games/tug-of-war/math/rounds', [
        'play_token' => $playToken,
    ])->assertOk()->json();

    $this->postJson('/uz/games/tug-of-war/math/results', [
        'play_token' => (string) $round['play_token'],
        'round_token' => (string) $round['round_token'],
        'winner' => 'right',
        'reason' => 'score',
        'elapsed_ms' => 12000,
    ])
        ->assertOk()
        ->assertJson(['ok' => true, 'counted' => true]);
});

it('keeps the demos when the hub is filtered to the page language', function (): void {
    $html = $this->get('/en/games/tug-of-war?language=en')->assertOk()->getContent();

    expect($html)->toContain('/en/games/tug-of-war/geography"')
        ->and($html)->toContain('/en/games/tug-of-war/en"')
        ->and($html)->not->toContain('/en/games/tug-of-war/uz"')
        ->and($html)->not->toContain('/en/games/tug-of-war/ru"');
});
