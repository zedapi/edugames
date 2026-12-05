<?php

use App\Enums\SubscriptionStatus;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameSetQuota;
use App\Services\Materials\MaterialUsageService;
use App\Support\PlanFeatureCopy;
use App\Support\Pricing\PublicPricingFactsBuilder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Cache::flush();
    config()->set('plans.game_set_enforced', true);
});

/**
 * The row only an admin plan edit can produce: the limit box left blank while the
 * unlimited toggle stays off. The seeder never writes it, so every case builds it.
 */
function blankLimitGameSetRow(string $planCode): PlanFeature
{
    $feature = PlanFeature::query()
        ->where('plan_id', Plan::query()->where('code', $planCode)->value('id'))
        ->where('feature_key', GameSetQuota::FEATURE)
        ->firstOrFail();

    $feature->forceFill(['unlimited' => false, 'limit_value' => null])->save();

    return $feature->refresh();
}

function blankLimitSubscriber(string $planCode): User
{
    $user = User::factory()->create(['locale' => 'uz']);

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', $planCode)->value('id'),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subDays(3),
        'ends_at' => now()->addDays(27),
        'current_period_starts_at' => now()->subDays(3),
        'current_period_ends_at' => now()->addDays(27),
    ]);

    return $user;
}

/**
 * `@js()` emits `JSON.parse('<json>')` with the JSON encoded a second time for the
 * JavaScript string literal, so a substring assertion reads nothing: both layers
 * are decoded back into an array instead.
 *
 * @return array<int, array{key: string, unlimited: bool, label: string}>
 */
function blankLimitCheckoutFeatures(string $content, string $planCode): array
{
    expect(preg_match("/plans:\\s*JSON\\.parse\\('(.+?)'\\)/s", $content, $matches))->toBe(1);

    $decoded = json_decode((string) json_decode('"'.$matches[1].'"'), true);

    return collect($decoded)->firstWhere('code', $planCode)['features'];
}

it('reads a blank paid game-set limit the way the meter does, not as unlimited', function (): void {
    $feature = blankLimitGameSetRow('plus');
    $snapshot = app(MaterialUsageService::class)->snapshot(
        blankLimitSubscriber('plus'),
        GameSetQuota::FEATURE,
    );

    expect($snapshot['limit'])->toBe(0)
        ->and($snapshot['allowed'])->toBeFalse()
        ->and(PlanFeatureCopy::isUnlimited($feature))->toBe($snapshot['limit'] === null)
        ->and(PlanFeatureCopy::isUnlimited($feature))->toBeFalse()
        ->and(PlanFeatureCopy::label($feature, 'plus'))
        ->toBe(__('pricing.features_monthly.game_set', ['count' => 0]));
});

it('publishes a blank paid game-set limit as a number on the pricing page', function (string $locale): void {
    blankLimitGameSetRow('plus');

    $fact = collect(app(PublicPricingFactsBuilder::class)->build($locale)->plans)
        ->firstWhere('code', 'plus')
        ->features;
    $gameSet = collect($fact)->firstWhere('key', GameSetQuota::FEATURE);

    expect($gameSet->unlimited)->toBeFalse()
        ->and($gameSet->limit)->toBe(0)
        ->and($gameSet->label)->toBe(__('pricing.features_monthly.game_set', ['count' => 0], $locale));

    $content = $this->get('/'.$locale.'/pricing')->assertOk()->getContent();

    expect($content)->toContain(e(__('pricing.features_monthly.game_set', ['count' => 0], $locale)))
        ->and($content)->not->toContain(e(__('pricing.features_monthly.game_set', ['count' => '∞'], $locale)));
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('carries the blank paid game-set limit into the checkout plan payload as not unlimited', function (): void {
    blankLimitGameSetRow('plus');
    activeLocalPaymentProviders();

    $features = blankLimitCheckoutFeatures(
        $this->actingAs(User::factory()->create())->get('/en/checkout/panel')->assertOk()->getContent(),
        'plus',
    );
    $gameSet = collect($features)->firstWhere('key', GameSetQuota::FEATURE);

    expect($gameSet['unlimited'])->toBeFalse()
        ->and($gameSet['label'])->toBe(__('pricing.features_monthly.game_set', ['count' => 0], 'en'));
});

it('does not mark a blank paid game-set limit with the infinity icon on the payment result page', function (): void {
    blankLimitGameSetRow('plus');

    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => PaymentProvider::query()->firstOrCreate(
            ['code' => 'click'],
            ['name' => 'Click', 'is_active' => true],
        )->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'metadata' => [],
        'expires_at' => now()->addHour(),
    ]);

    $content = $this->actingAs($user)
        ->get(route('payments.return', ['locale' => 'uz', 'provider' => 'click', 'intent' => $intent->public_id]))
        ->assertOk()
        ->getContent();

    expect($content)->toContain(e(__('pricing.features_monthly.game_set', ['count' => 0])))
        ->and(substr_count($content, 'M7.75 15.25C5.95507'))->toBe(0);
});

it('shows a blank free game-set limit as zero on the dashboard instead of unlimited', function (): void {
    blankLimitGameSetRow(FreeSubscriptionService::PLAN_CODE);

    $user = User::factory()->create(['locale' => 'uz']);
    app(FreeSubscriptionService::class)->ensure($user);

    $card = collect($this->actingAs($user)->get('/uz/dashboard')->assertOk()->viewData('dashboardFeatureCards'))
        ->firstWhere('icon', 'layout-grid');

    expect($card['unlimited'])->toBeFalse()
        ->and($card['limit'])->toBe('0')
        ->and($card['title'])->toBe(__('pricing.features_scoped.game_set', ['count' => 0, 'questions' => 10]))
        ->and($card['statusLabel'])->toBe(__('dashboard.status_exhausted'));
});
