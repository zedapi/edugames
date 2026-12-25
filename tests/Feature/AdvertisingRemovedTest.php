<?php

use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'edugames.ads.adsense.enabled' => true,
        'edugames.ads.adsense.client_id' => 'ca-pub-0000000000000000',
    ]);

    $this->seed(PlansSeeder::class);
});

function actAsAdViewer(string $viewer): void
{
    Auth::logout();

    if ($viewer === 'guest') {
        return;
    }

    $user = User::factory()->create();

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', $viewer)->firstOrFail()->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => $viewer === 'free' ? 'free' : 'payment',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    test()->actingAs($user);
}

function expectNoAdvertising(TestResponse $response): void
{
    $policy = (string) $response->headers->get('Content-Security-Policy');

    expect($policy)->toContain("script-src 'self'");

    foreach ([
        'adsbygoogle',
        'googlesyndication',
        'doubleclick',
        'adtrafficquality',
        'googleadservices',
        'googletagservices',
        'adservice.google',
        'fundingchoicesmessages',
        'csi.gstatic',
    ] as $marker) {
        expect((string) $response->getContent())->not->toContain($marker)
            ->and($policy)->not->toContain($marker);
    }
}

it('serves no advertising on a public page', function (string $viewer, string $url): void {
    actAsAdViewer($viewer);

    expectNoAdvertising($this->get($url)->assertOk());
})->with(['guest', 'free', 'premium'])->with([
    '/uz',
    '/uz/pricing',
    '/uz/games/mental-arithmetic',
]);

it('serves no advertising on the sign-in page', function (): void {
    expectNoAdvertising($this->get('/uz/login')->assertOk());
});

it('serves no advertising to a signed-in visitor the sign-in page turns away', function (string $viewer): void {
    actAsAdViewer($viewer);

    expectNoAdvertising($this->get('/uz/login')->assertRedirect());
})->with(['free', 'premium']);

it('serves no advertising on a game play screen', function (string $viewer, string $gameKey, string $slug): void {
    $this->seed(EducationSeeder::class);

    $set = GameSetFactory::create(User::factory()->create(), $gameKey, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);

    actAsAdViewer($viewer);

    expectNoAdvertising($this->get('/uz/games/'.$slug.'/'.$set->uuid)->assertOk());
})->with(['guest', 'free', 'premium'])->with([
    [GameContentService::GAME_TRUE_FALSE, 'true-false'],
    [GameContentService::GAME_BARABAN, 'baraban'],
    [GameContentService::GAME_TUG_OF_WAR, 'tug-of-war'],
    [GameContentService::GAME_MATCH_PAIRS, 'match-pairs'],
    [GameContentService::GAME_JEOPARDY, 'jeopardy'],
    [GameContentService::GAME_ODD_ONE_OUT, 'odd-one-out'],
]);

it('publishes no ads.txt', function (): void {
    expect(file_exists(public_path('ads.txt')))->toBeFalse();
});
