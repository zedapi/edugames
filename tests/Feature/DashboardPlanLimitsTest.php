<?php

use App\Enums\SubscriptionStatus;
use App\Models\FeatureUsage;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Cache::flush();
    config()->set('plans.game_set_enforced', true);
});

it('names the free game-set allowance as one per surface, not one in total', function (): void {
    $user = User::factory()->create(['locale' => 'uz']);
    app(FreeSubscriptionService::class)->ensure($user);

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertSee(__('pricing.features_scoped.game_set', ['count' => 1, 'questions' => 10]))
        ->assertDontSee(__('pricing.features.game_set', ['count' => 1]));
});

it('shows a paid game-set allowance as unlimited with no usage bar', function (): void {
    $user = User::factory()->create(['locale' => 'uz']);
    $start = now()->subDays(3);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'vip')->value('id'),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => $start,
        'ends_at' => now()->addDays(300),
        'current_period_starts_at' => $start,
        'current_period_ends_at' => now()->addDays(300),
    ]);

    FeatureUsage::query()->create([
        'user_id' => $user->getKey(),
        'subscription_id' => $subscription->getKey(),
        'feature_key' => 'game_set',
        'period_starts_at' => $start,
        'period_ends_at' => now()->addDays(300),
    ])->forceFill(['used_count' => 6])->save();

    $response = $this->actingAs($user)->get('/uz/dashboard')->assertOk();
    $card = collect($response->viewData('dashboardFeatureCards'))->firstWhere('icon', 'layout-grid');

    expect($card['title'])->toBe(__('pricing.features_unlimited.game_set'))
        ->and($card['detail'])->toBe(__('pricing.feature_details.game_set_questions', ['count' => 60]))
        ->and($card['unlimited'])->toBeTrue()
        ->and($card['limit'])->toBeNull()
        ->and($card['statusLabel'])->toBe(__('dashboard.unlimited'));

    $response->assertDontSee(__('pricing.features.game_set', ['count' => 40]))
        ->assertDontSee(__('pricing.features.game_set', ['count' => 0]));
});

it('counts the free game-set panel against every surface, not one bucket', function (): void {
    $user = User::factory()->create(['locale' => 'uz']);
    app(FreeSubscriptionService::class)->ensure($user);

    $quota = app(GameSetQuota::class);
    $quota->consume($user, GameContentService::GAME_TUG_OF_WAR);
    $user->unsetRelation('activeSubscription');
    $quota->consume($user, GameSetQuota::SURFACE_ONLINE_QUIZ);

    $cards = collect($this->actingAs($user)->get('/uz/dashboard')->assertOk()->viewData('dashboardFeatureCards'));
    $card = $cards->firstWhere('icon', 'layout-grid');

    // Two surfaces spent out of the eight the free tier grants. Reading a single
    // usage row would report 1, and the plan's own limit_value would report 1.
    expect($card['used'])->toBe('2')
        ->and($card['limit'])->toBe((string) count($quota->surfaces()));
});

it('renders access-only features without a usage counter', function (): void {
    $user = User::factory()->create(['locale' => 'uz']);
    app(FreeSubscriptionService::class)->ensure($user);

    // game_free and support are never consumed, so a "0 / ∞" counter
    // would be meaningless — they must read as plain access instead.
    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertSee(__('dashboard.access_included'))
        ->assertDontSee('title="'.__('dashboard.unlimited').'"', false);
});

it('names an unlimited allowance on the dashboard with the pricing card wording in every locale', function (string $locale, string $word): void {
    app()->setLocale($locale);

    expect(__('dashboard.unlimited'))->toBe($word)
        ->and(mb_stripos(__('pricing.features_unlimited.game_set'), mb_substr($word, 0, 8)))->not->toBeFalse();
})->with([
    'uz' => ['uz', 'Cheksiz'],
    'en' => ['en', 'Unlimited'],
    'ru' => ['ru', 'Безлимитно'],
    'de' => ['de', 'Unbegrenzt'],
    'es' => ['es', 'Ilimitado'],
]);

it('opens the pricing page at the plan its upgrade button names', function (): void {
    $user = User::factory()->create(['locale' => 'uz']);
    app(FreeSubscriptionService::class)->ensure($user);

    $html = (string) $this->actingAs($user)->get('/uz/dashboard')->assertOk()->getContent();

    expect($html)->toMatch('#<a href="/uz/pricing\#plan-plus"[^>]*>(?:(?!</a>).)*'.preg_quote(e(__('dashboard.upgrade_to', ['plan' => 'PLUS'])), '#').'#s');
    $this->get('/uz/pricing')->assertOk()->assertSee('id="plan-plus"', false);
});
