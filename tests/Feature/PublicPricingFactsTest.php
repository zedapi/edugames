<?php

use App\Models\AppSetting;
use App\Models\Plan;
use App\Support\Pricing\PlanFacts;
use App\Support\Pricing\PlanFeatureFact;
use App\Support\Pricing\PublicPricingFactsBuilder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
});

it('renders every personal plan fact the facts object carries', function (string $locale): void {
    $facts = app(PublicPricingFactsBuilder::class)->build($locale);

    expect($facts->plans)->not->toBeEmpty();

    $response = $this->get("/{$locale}/pricing")->assertOk();

    foreach ($facts->plans as $plan) {
        $response->assertSee($plan->name)->assertSee($plan->periodLabel);

        if (! $plan->isFree) {
            $response->assertSee($plan->price);
        }

        if ($plan->savings !== null) {
            $response->assertSee($plan->savings['amount']);
        }

        foreach ($plan->features as $feature) {
            $response->assertSee($feature->label);

            if ($feature->detail !== null) {
                $response->assertSee($feature->detail);
            }
        }
    }
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('renders the team quote and seat ladder from the facts object', function (): void {
    config()->set('organizations.enabled', true);
    Plan::query()->where('code', 'team')->firstOrFail()->forceFill(['is_public' => true])->save();

    $facts = app(PublicPricingFactsBuilder::class)->build('uz');

    expect($facts->organizationsEnabled)->toBeTrue()
        ->and($facts->team)->not->toBeNull()
        ->and($facts->team->ladder)->not->toBeEmpty()
        ->and($facts->team->quote['seats'])->toBe($facts->team->seatMin);

    $response = $this->get('/uz/pricing')
        ->assertOk()
        ->assertSee('pricing-panel-team', false)
        ->assertSee($facts->team->quote['total_gross'])
        ->assertSee($facts->team->periodLabel);

    foreach ($facts->team->ladder as $band) {
        $response->assertSee((string) $band['unit_price_minor'], false);
    }

    foreach ($facts->team->features as $feature) {
        $response->assertSee($feature->label);
    }
});

it('omits the team block when organizations are disabled', function (): void {
    config()->set('organizations.enabled', false);
    Plan::query()->where('code', 'team')->firstOrFail()->forceFill(['is_public' => true])->save();

    $facts = app(PublicPricingFactsBuilder::class)->build('uz');

    expect($facts->organizationsEnabled)->toBeFalse()
        ->and($facts->team)->toBeNull()
        ->and($facts->toCanonicalArray()['team'])->toBeNull();

    $this->get('/uz/pricing')->assertOk()->assertDontSee('pricing-panel-team', false);
});

it('reports the international rail exactly as checkout resolves it', function (): void {
    expect(app(PublicPricingFactsBuilder::class)->build('uz')->internationalRailAvailable)->toBeFalse();

    Tests\Feature\Billing\LemonSqueezyTestSupport::configure();

    expect(app(PublicPricingFactsBuilder::class)->build('uz')->internationalRailAvailable)->toBeTrue();
});

it('keeps the facts hash stable until a published price changes', function (): void {
    $builder = app(PublicPricingFactsBuilder::class);
    $before = $builder->build('uz');

    expect($builder->build('uz')->hash())->toBe($before->hash());

    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $plan->forceFill(['price_minor' => (int) $plan->price_minor + 100_000])->save();

    $after = $builder->build('uz');
    $plus = collect($after->plans)->first(fn (PlanFacts $fact): bool => $fact->code === 'plus');

    expect($after->hash())->not->toBe($before->hash())
        ->and($plus->priceMinor)->toBe((int) $plan->price_minor);
});

it('serializes canonically with sorted keys and no model identifiers', function (): void {
    config()->set('organizations.enabled', true);
    Plan::query()->where('code', 'team')->firstOrFail()->forceFill(['is_public' => true])->save();

    $canonical = app(PublicPricingFactsBuilder::class)->build('en')->toCanonicalArray();
    $keys = array_keys($canonical);
    $sorted = $keys;
    sort($sorted);

    expect($keys)->toBe($sorted)
        ->and($canonical['team']['quote'])->not->toHaveKey('plan_id')
        ->and(json_encode($canonical))->not->toContain('"plan_id"');
});

it('builds labels in the requested locale and restores the caller locale', function (): void {
    App::setLocale('uz');
    $builder = app(PublicPricingFactsBuilder::class);
    $worksheet = fn (string $locale): ?PlanFeatureFact => collect($builder->build($locale)->plans)
        ->flatMap(fn (PlanFacts $plan): array => $plan->features)
        ->first(fn (PlanFeatureFact $feature): bool => $feature->key === 'worksheet');

    $ru = $worksheet('ru');
    $uz = $worksheet('uz');

    expect(App::getLocale())->toBe('uz')
        ->and($ru)->not->toBeNull()
        ->and($uz)->not->toBeNull()
        ->and($ru->label)->not->toBe($uz->label);
});

it('shows every public plan on the home page pricing card, the free one included', function (): void {
    $facts = app(PublicPricingFactsBuilder::class)->build('uz');
    $free = collect($facts->plans)->first(fn (PlanFacts $plan): bool => $plan->isFree);

    expect($free)->not->toBeNull()
        ->and(collect($facts->paidPlans())->pluck('code'))->not->toContain($free->code);

    $response = $this->get('/uz')->assertOk()->assertSee(__('pricing.free_cta', [], 'uz'));

    foreach ($facts->paidPlans() as $plan) {
        $response->assertSee($plan->price);
    }
});

it('reads the stored organizations setting when the caller does not pass the flag', function (): void {
    config()->set('organizations.enabled', false);
    Plan::query()->where('code', 'team')->firstOrFail()->forceFill(['is_public' => true])->save();
    AppSetting::query()->updateOrCreate(
        ['group' => 'security', 'key' => 'organizations_enabled'],
        ['type' => 'bool', 'value' => '1', 'updated_by_id' => null],
    );
    Cache::flush();

    expect(app(PublicPricingFactsBuilder::class)->build('uz')->team)->not->toBeNull()
        ->and(app(PublicPricingFactsBuilder::class)->build('uz', organizationsEnabled: false)->team)->toBeNull();
});

it('hashes nested maps independently of their key order', function (): void {
    $builder = app(PublicPricingFactsBuilder::class);
    config()->set('plans.game_set_monthly_quotas', ['plus' => 25, 'premium' => 100, 'team' => 100]);
    $first = $builder->build('uz')->hash();

    config()->set('plans.game_set_monthly_quotas', ['team' => 100, 'premium' => 100, 'plus' => 25]);

    expect($builder->build('uz')->hash())->toBe($first);
});
