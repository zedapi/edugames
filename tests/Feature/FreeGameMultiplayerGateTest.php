<?php

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-16 12:00:00'));
    $this->seed(PlansSeeder::class);
});

const MULTIPLAYER_MARKERS = [
    'name="mp-count"',
    'name="mp-minutes"',
    'data-setup-step="match"',
    'data-mp-names',
    'data-mp-name-row',
    'id="mp-stage"',
    'id="mp-stop"',
    'id="mp-countdown"',
    'id="mp-scores"',
    'id="mp-stop-modal"',
    'id="mpResultWindow"',
];

function freeSignedInUser(): User
{
    $user = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($user);

    return $user;
}

function paidSignedInUser(): User
{
    $user = User::factory()->create();
    $starts = now()->subDay();

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'vip')->value('id'),
        'status' => 'active',
        'source' => 'admin',
        'starts_at' => $starts,
        'ends_at' => $starts->copy()->addDays(30),
        'current_period_starts_at' => $starts,
        'current_period_ends_at' => $starts->copy()->addDays(30),
    ]);

    return $user;
}

function multiplayerPage(object $test, string $game, ?User $user = null): string
{
    $request = $user ? $test->actingAs($user) : $test;

    return $request->get('/uz/games/'.$game)->assertOk()->getContent();
}

function togetherOption(string $html): string
{
    preg_match('/<input[^>]*name="mp-mode"[^>]*value="together"[^>]*>/', $html, $option);

    return $option[0] ?? '';
}

function expectMultiplayerMarkup(string $html): void
{
    foreach (MULTIPLAYER_MARKERS as $marker) {
        expect($html)->toContain($marker);
    }

    expect(togetherOption($html))->not->toBe('')
        ->and(togetherOption($html))->not->toMatch('/\sdisabled[\s=>]/')
        ->and($html)->not->toContain(__('games.free_games.multiplayer.plus_action', [], 'uz'));
}

function expectNoMultiplayerMarkup(string $html): void
{
    foreach (MULTIPLAYER_MARKERS as $marker) {
        expect($html)->not->toContain($marker);
    }

    expect(togetherOption($html))->toMatch('/\sdisabled[\s=>]/');

    $link = '<a href="/uz/pricing">'.e(__('games.free_games.multiplayer.plus_action', [], 'uz')).'</a>';

    expect($html)->toContain(__('games.free_games.multiplayer.plus_only', ['link' => $link], 'uz'));
}

it('serves multi-player markup to a guest while the key is off', function (): void {
    config(['games.free_games_multiplayer.plus_only' => false]);

    foreach (['colors', 'memory'] as $game) {
        expectMultiplayerMarkup(multiplayerPage($this, $game));
    }
});

it('serves multi-player markup to a free-plan user while the key is off', function (): void {
    config(['games.free_games_multiplayer.plus_only' => false]);
    $user = freeSignedInUser();

    foreach (['colors', 'memory'] as $game) {
        expectMultiplayerMarkup(multiplayerPage($this, $game, $user));
    }
});

it('serves multi-player markup to a paid user while the key is off', function (): void {
    config(['games.free_games_multiplayer.plus_only' => false]);
    $user = paidSignedInUser();

    foreach (['colors', 'memory'] as $game) {
        expectMultiplayerMarkup(multiplayerPage($this, $game, $user));
    }
});

it('withholds all multi-player markup from a guest while the key is on', function (): void {
    config(['games.free_games_multiplayer.plus_only' => true]);

    foreach (['colors', 'memory'] as $game) {
        expectNoMultiplayerMarkup(multiplayerPage($this, $game));
    }
});

it('withholds all multi-player markup from a free-plan user while the key is on', function (): void {
    config(['games.free_games_multiplayer.plus_only' => true]);
    $user = freeSignedInUser();

    expect($user->activeSubscription()->exists())->toBeTrue();

    foreach (['colors', 'memory'] as $game) {
        expectNoMultiplayerMarkup(multiplayerPage($this, $game, $user));
    }
});

it('serves multi-player markup to a paid user while the key is on', function (): void {
    config(['games.free_games_multiplayer.plus_only' => true]);
    $user = paidSignedInUser();

    foreach (['colors', 'memory'] as $game) {
        expectMultiplayerMarkup(multiplayerPage($this, $game, $user));
    }
});
