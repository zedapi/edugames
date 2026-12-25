<?php

use App\Models\ContentSet;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use App\Services\Organizations\SeatService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Organizations\OrganizationTestSupport;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    config()->set('plans.game_set_enforced', true);
    config()->set('organizations.enabled', true);

    $this->set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TUG_OF_WAR, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);
    Auth::logout();
});

/**
 * @return array<string, TestResponse>
 */
function tugOfferPages(ContentSet $set): array
{
    return [
        'demo' => test()->get('/uz/games/tug-of-war/biology')->assertOk(),
        'set' => test()->get('/uz/games/tug-of-war/'.$set->uuid)->assertOk(),
    ];
}

function expectTugOffer(ContentSet $set, bool $shown): void
{
    foreach (tugOfferPages($set) as $route => $page) {
        $html = (string) $page->getContent();

        expect(str_contains($html, 'data-result-offer'))->toBe($shown, $route);
        expect(str_contains($html, 'href="/uz/games/create?game=tug_of_war"'))->toBe($shown, $route);
    }
}

it('offers nothing to a guest', function (): void {
    expectTugOffer($this->set, false);
});

it('offers a signed-in user with an open slot their own game', function (): void {
    $this->actingAs(User::factory()->create());

    expectTugOffer($this->set, true);
});

it('keeps offering when only the slot of another game is used', function (): void {
    $user = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($user);
    app(GameSetQuota::class)->consume($user, GameContentService::GAME_JEOPARDY);
    $this->actingAs($user);

    expectTugOffer($this->set, true);
});

it('offers nothing once the slot of this game is used', function (): void {
    $user = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($user);
    app(GameSetQuota::class)->consume($user, GameContentService::GAME_TUG_OF_WAR);
    $this->actingAs($user);

    expectTugOffer($this->set, false);
});

it('offers a paid plan that can still create', function (): void {
    $user = User::factory()->create();
    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->firstOrFail()->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);
    $this->actingAs($user);

    expectTugOffer($this->set, true);
});

it('offers nothing to an organization seat that has lost the right to create', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);
    app(SeatService::class)->activate($member);
    app(SeatService::class)->suspend($member->refresh());
    $this->actingAs($teacher->refresh());

    expect($teacher->activeSubscription()->exists())->toBeFalse();
    expectTugOffer($this->set, false);
    $this->get('/uz/games/create?game=tug_of_war')->assertRedirect();
});

it('points a Russian page at the Russian builder', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get('/ru/games/tug-of-war/biology')
        ->assertOk()
        ->assertSee('href="/ru/games/create?game=tug_of_war"', false);
});

it('serves the page without the offer when the gate cannot be read', function (): void {
    $this->actingAs(User::factory()->create());
    $this->mock(GameSetQuota::class)->shouldReceive('creationGate')->andThrow(new RuntimeException('quota store is down'));
    Log::spy();

    expectTugOffer($this->set, false);

    Log::shouldHaveReceived('error')->with('tug_offer.lookup_failed', ['exception' => RuntimeException::class])->twice();
});
