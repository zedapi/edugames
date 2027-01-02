<?php

use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Plans\Pages\EditPlan;
use App\Filament\Resources\Plans\PlanResource;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PremiumOffer;
use App\Models\PremiumOfferCampaign;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Lessons\LessonAccess;
use App\Services\Organizations\OrganizationUsageService;
use App\Services\Support\Ai\AiSupportKnowledge;
use App\Services\Support\Ai\AiSupportPlanQuery;
use App\Services\Support\Ai\AiSupportPrompt;
use App\Support\Pricing\PublicPricingFactsBuilder;
use App\Support\PlanFeatureCopy;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Organizations\OrganizationTestSupport;
use Tests\Support\LanguageLesson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

dataset('lesson switch', ['off' => [false], 'on' => [true]]);

function lessonSwitch(bool $on): void
{
    config()->set('edugames.lessons.enabled', $on);
}

function lessonSubscriber(string $plan = 'plus'): User
{
    $user = User::factory()->create(['locale' => 'uz']);
    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', $plan)->sole()->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(20),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addDays(20),
    ]);

    return $user;
}

function expectLessonLine(TestResponse $response, bool $on, string $locale = 'uz'): void
{
    $line = __('pricing.features.lesson', locale: $locale);

    $response->assertOk()->assertSee(__('pricing.features.library', locale: $locale));
    $on ? $response->assertSee($line) : $response->assertDontSee($line)->assertDontSee(__('pricing.feature_names.lesson', locale: $locale));
}

it('keeps the lesson row in the catalogue only while the section is on', function (bool $on): void {
    lessonSwitch($on);
    $plan = fn (string $code) => Plan::query()->where('code', $code)->sole();
    $keys = $plan('plus')->catalogFeatures()->pluck('feature_key')->all();

    expect(in_array(LessonAccess::FEATURE_KEY, $keys, true))->toBe($on)
        ->and(array_values(array_diff($keys, [LessonAccess::FEATURE_KEY])))
        ->toBe(['worksheet', 'math_crossword', 'crossword', 'topic', 'presentation', 'game_set', 'game_free', 'library', 'support'])
        ->and($plan('free')->catalogFeatures()->pluck('feature_key'))->not->toContain(LessonAccess::FEATURE_KEY)
        ->and($plan('gift')->catalogFeatures()->pluck('feature_key'))->not->toContain(LessonAccess::FEATURE_KEY);
})->with('lesson switch');

it('names lessons in the price facts and on the price list only while the section is on', function (bool $on, string $locale): void {
    lessonSwitch($on);
    $facts = app(PublicPricingFactsBuilder::class)->build($locale);
    $named = collect($facts->plans)->filter(fn ($plan): bool => collect($plan->features)->contains('key', LessonAccess::FEATURE_KEY))->pluck('code')->all();

    expect($named)->toBe($on ? ['plus', 'premium', 'vip'] : []);
    expectLessonLine($this->get("/{$locale}/pricing"), $on, $locale);
    expectLessonLine($this->get("/{$locale}"), $on, $locale);
})->with('lesson switch')->with(['uz', 'en', 'ru', 'de', 'es']);

it('names lessons in the team plan only while the section is on', function (bool $on): void {
    lessonSwitch($on);
    config()->set('organizations.enabled', true);
    $facts = app(PublicPricingFactsBuilder::class)->build('uz');

    expect(collect($facts->team->features)->contains('key', LessonAccess::FEATURE_KEY))->toBe($on);

    $page = $this->get('/uz/pricing');
    $page->assertSee('pricing-panel-team', false);
    expectLessonLine($page, $on);
})->with('lesson switch');

it('names lessons on the dashboard as access without a counter only while the section is on', function (bool $on): void {
    lessonSwitch($on);
    $response = $this->actingAs(lessonSubscriber())->get('/uz/dashboard');
    expectLessonLine($response, $on);
    $card = collect($response->viewData('dashboardFeatureCards'))->firstWhere('title', __('pricing.features.lesson'));

    expect($card !== null)->toBe($on)
        ->and($card['access'] ?? null)->toBe($on ? true : null);
})->with('lesson switch');

it('names lessons in the checkout panel only while the section is on', function (bool $on): void {
    lessonSwitch($on);
    publishLegalArchive();
    activeLocalPaymentProviders();
    $page = (string) $this->actingAs(User::factory()->create())->get('/uz/checkout/panel')->assertOk()->getContent();

    expect($page)->toContain(__('pricing.features.library'))
        ->and(str_contains($page, __('pricing.features.lesson')))->toBe($on);
})->with('lesson switch');

it('names lessons in the payment result only while the section is on', function (bool $on): void {
    lessonSwitch($on);
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->sole();
    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => PaymentProvider::query()->firstOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => true])->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'metadata' => [],
        'expires_at' => now()->addHour(),
    ]);

    expectLessonLine($this->actingAs($user)->get(route('payments.return', ['locale' => 'uz', 'provider' => 'click', 'intent' => $intent->public_id])), $on);
})->with('lesson switch');

it('never names lessons in the premium offer window', function (bool $on): void {
    lessonSwitch($on);
    config()->set('profile.country_prompt.enabled', false);
    $plan = Plan::query()->where('code', 'vip')->sole();
    PremiumOfferCampaign::query()->create([
        'key' => 'ladder-2026-12',
        'plan_id' => $plan->getKey(),
        'is_active' => true,
        'rollout_percentage' => 100,
        'granted_cap' => 1000,
        'offer_lifetime_hours' => 72,
        'stage_gap_days' => 7,
        'cooldown_days' => 30,
        'min_charge_minor' => 1_000_000,
    ]);
    $buyer = User::factory()->create(['last_login_at' => now()]);
    DB::table('daily_user_activity_stats')->insert([
        'stat_date' => now()->subDays(2)->toDateString(),
        'actor_key' => 'u:'.$buyer->getKey(),
        'user_id' => $buyer->getKey(),
        'event_key' => DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT,
        'context_key' => '',
        'total_count' => 3,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $page = (string) $this->actingAs($buyer)->get('/uz/dashboard')->assertOk()->getContent();

    expect(PremiumOffer::query()->count())->toBe(1)
        ->and($page)->toContain('premium-offer-title')
        ->and($page)->not->toContain(__('pricing.features.lesson'));
})->with('lesson switch');

it('names lessons to the support assistant only while the section is on', function (bool $on): void {
    lessonSwitch($on);
    $tools = collect(app(AiSupportPrompt::class)->tools())->keyBy('name');
    $features = $tools['get_my_allowance']['input_schema']['properties']['feature']['enum'];
    $knowledge = app(AiSupportKnowledge::class)->current('uz');

    expect($features)->toBe(array_values(array_filter(config('plans.feature_keys'), fn (string $key): bool => $on || $key !== LessonAccess::FEATURE_KEY)))
        ->and(in_array(LessonAccess::FEATURE_KEY, $features, true))->toBe($on)
        ->and($knowledge->text)->toContain(__('pricing.features.library'))
        ->and(str_contains($knowledge->text, __('pricing.features.lesson')))->toBe($on);
})->with('lesson switch');

it('drops the words about Uzbek in a language whose section is open', function (string $locale): void {
    lessonSwitch(true);
    publishLegalArchive();
    activeLocalPaymentProviders();
    $closed = __('pricing.features.lesson', locale: $locale);
    $open = __('pricing.features_open.lesson', locale: $locale);
    $buyer = User::factory()->create(['locale' => $locale]);
    $plan = Plan::query()->where('code', 'premium')->sole();
    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $buyer->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => PaymentProvider::query()->firstOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => true])->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'metadata' => [],
        'expires_at' => now()->addHour(),
    ]);
    $subscriber = lessonSubscriber();
    $subscriber->update(['locale' => $locale]);
    $places = function () use ($locale, $buyer, $subscriber, $intent): array {
        app()->setLocale($locale);
        $guest = (string) $this->get("/{$locale}/pricing")->assertOk()->getContent();
        $shown = fn (User $person, string $url): string => (string) $this->actingAs($person)->get($url)->assertOk()->getContent();
        $pages = [
            'price list' => $guest,
            'checkout' => $shown($buyer, "/{$locale}/checkout/panel"),
            'result' => $shown($buyer, route('payments.return', ['locale' => $locale, 'provider' => 'click', 'intent' => $intent->public_id])),
            'dashboard' => $shown($subscriber, "/{$locale}/dashboard"),
            'assistant' => app(AiSupportKnowledge::class)->current($locale)->text,
        ];
        auth()->logout();

        return array_map(fn (string $page): string => (string) preg_replace_callback('/\\\\+u([0-9a-f]{4})/i', fn (array $code): string => mb_chr(hexdec($code[1])), html_entity_decode($page)), $pages);
    };
    $lessons = fn (string $language): array => array_map(fn (string $slug) => LanguageLesson::create($language, $slug), ['one', 'two', 'three']);

    $lessons($locale === 'en' ? 'de' : 'en');
    foreach ($places() as $name => $page) {
        expect($page)->toContain($closed)->not->toContain($open, $name);
    }

    $lessons($locale);
    foreach ($places() as $name => $page) {
        expect($page)->toContain($open)->not->toContain($closed, $name);
    }
})->with(['en', 'ru', 'de', 'es']);

it('leaves the version of the support assistant as it was while the section is off', function (): void {
    $prompt = app(AiSupportPrompt::class);
    lessonSwitch(false);
    $closed = $prompt->agentVersion('claude-sonnet-5-5');
    config()->set('plans.feature_keys', array_values(array_diff(config('plans.feature_keys'), [LessonAccess::FEATURE_KEY])));

    expect($prompt->agentVersion('claude-sonnet-5-5'))->toBe($closed);
});

it('leaves the stored knowledge of the support assistant in use while the section is off', function (): void {
    lessonSwitch(false);
    $hash = fn (): string => app(PublicPricingFactsBuilder::class)->build('uz')->hash();
    $withLessons = $hash();
    $removed = DB::table('plan_features')->where('feature_key', LessonAccess::FEATURE_KEY)->delete();

    foreach (['plans.feature_keys', 'plans.access_features'] as $list) {
        config()->set($list, array_values(array_diff(config($list), [LessonAccess::FEATURE_KEY])));
    }

    expect($removed)->toBe(4)->and($hash())->toBe($withLessons);
});

it('answers the support assistant with the access the plan gives', function (string $plan, bool $access): void {
    lessonSwitch(true);

    expect(app(AiSupportPlanQuery::class)->allowance(lessonSubscriber($plan), LessonAccess::FEATURE_KEY, null))
        ->toBe(['feature' => LessonAccess::FEATURE_KEY, 'kind' => 'access', 'access' => $access]);
})->with([['plus', true], ['gift', false]]);

it('does not answer the support assistant about lessons while the section is off', function (): void {
    config()->set('edugames.lessons.enabled', false);

    expect(app(AiSupportPlanQuery::class)->allowance(User::factory()->create(), 'lesson', null))->toBe(['error' => 'unknown_feature']);
});

it('never counts lessons as usage of an organization', function (bool $on): void {
    lessonSwitch($on);
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $summary = app(OrganizationUsageService::class)->summary($organization);

    expect($summary['features'])->toContain('worksheet')->not->toContain(LessonAccess::FEATURE_KEY)
        ->and($summary['limits'])->not->toHaveKey(LessonAccess::FEATURE_KEY);
})->with('lesson switch');

it('keeps the lesson row when an administrator saves a plan', function (bool $on): void {
    lessonSwitch($on);
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');
    $plan = Plan::query()->where('code', 'plus')->sole();

    expect(PlanResource::featureOptions())->toHaveKey(LessonAccess::FEATURE_KEY);

    Livewire::test(EditPlan::class, ['record' => $plan->getKey()])->call('save')->assertHasNoFormErrors();

    expect($plan->features()->where('feature_key', LessonAccess::FEATURE_KEY)->where('unlimited', true)->count())->toBe(1);
})->with('lesson switch');

it('names the lesson access in every language without a number', function (string $locale): void {
    app()->setLocale($locale);
    $feature = Plan::query()->where('code', 'vip')->sole()->features()->where('feature_key', LessonAccess::FEATURE_KEY)->sole();
    $label = PlanFeatureCopy::label($feature, 'vip');

    expect(__('pricing.feature_names.lesson'))->not->toStartWith('pricing.')
        ->and($label)->not->toStartWith('pricing.')->not->toContain(':count')->not->toContain('∞')
        ->and(PlanFeatureCopy::isUnlimited($feature))->toBeFalse()
        ->and(PlanFeatureCopy::detail($feature, 'vip'))->toBeNull();
})->with(['uz', 'en', 'ru', 'de', 'es']);
