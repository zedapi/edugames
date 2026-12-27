<?php

use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders localized public pricing plans from the seeded plan data', function () {
    app(PlansSeeder::class)->run();

    $this->get('/uz/pricing')
        ->assertOk()
        ->assertSee('Tariflar')
        ->assertSee('FREE')
        ->assertSee('PLUS')
        ->assertSee('PREMIUM')
        ->assertSee('VIP')
        ->assertSee('Ommabop')
        ->assertSee('96 000')
        ->assertSee('Ishchi varaq')
        ->assertSee('Matematik krossvord')
        // The two payment group cards were replaced by the home page's rotating logo strip, so
        // the rails are named by their marks, not by a heading and a comma-separated list.
        ->assertDontSee('Click, Paynet, Uzcard va Humo')
        ->assertDontSee('Visa va MasterCard')
        ->assertSee('home-payment-marquee', false)
        ->assertSee('images/payments/uzcard-humo.webp', false)
        // The seeded international rail is inactive here, and O-119 (b) puts Visa and Mastercard on
        // that rail alone, so the local marks are all this page carries.
        ->assertDontSee('images/payments/master-card.png', false)
        ->assertDontSee('GIFT');
});

it('publishes the free game-set allowance as one per game, the paid ones per month, and vip as unlimited', function (string $locale) {
    app(PlansSeeder::class)->run();

    $content = $this->get('/'.$locale.'/pricing')
        ->assertOk()
        ->assertSee(__('pricing.features_scoped.game_set', ['count' => 1, 'questions' => 10], $locale))
        ->assertSee(__('pricing.features.game_free', [], $locale))
        ->assertDontSee(':questions')
        ->getContent();

    expect(substr_count($content, e(__('pricing.features_unlimited.game_set', [], $locale))))->toBe(1)
        ->and(substr_count($content, e(__('pricing.features_monthly.game_set', ['count' => 25], $locale))))->toBe(1)
        ->and(substr_count($content, e(__('pricing.features_monthly.game_set', ['count' => 100], $locale))))->toBe(1)
        ->and(substr_count($content, e(__('pricing.feature_details.game_set_questions', ['count' => 60], $locale))))->toBe(3);

    foreach ([1, 15, 40] as $count) {
        expect($content)->not->toContain(e(__('pricing.features.game_set', ['count' => $count], $locale)));
    }
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('publishes the team plan game sets as a monthly quota beside the personal plans', function (): void {
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
    App\Models\Plan::query()->where('code', 'team')->update(['is_public' => true]);
    Illuminate\Support\Facades\Cache::forget(App\Models\Plan::PAID_PLANS_CACHE_KEY);

    $content = $this->get('/uz/pricing?for=team')->assertOk()->getContent();

    expect(substr_count($content, e(__('pricing.features_unlimited.game_set', [], 'uz'))))->toBe(1)
        ->and(substr_count($content, e(__('pricing.features_monthly.game_set', ['count' => 100], 'uz'))))->toBe(2)
        ->and(substr_count($content, e(__('pricing.feature_details.game_set_questions', ['count' => 60], 'uz'))))->toBe(4)
        ->and($content)->not->toContain(e(__('pricing.features.game_set', ['count' => 40], 'uz')));
});

it('states on the pricing note that paid game sets renew monthly and never that they are all unlimited', function (string $locale, string $renews, string $stale) {
    app(PlansSeeder::class)->run();

    $content = $this->get('/'.$locale.'/pricing')->assertOk()->getContent();

    expect($content)->toContain(e($renews))
        ->and($content)->not->toContain(e($stale));
})->with([
    'uz' => ['uz', "Oylik o'yin to'plami limitlari har oy yangilanadi", "o'yin to'plami cheklanmagan"],
    'en' => ['en', 'Monthly game-set limits renew every month', 'Game sets are unlimited on paid plans'],
    'ru' => ['ru', 'Ежемесячные лимиты наборов игр обновляются каждый месяц', 'наборы игр не ограничены'],
    'de' => ['de', 'Monatliche Spielsatz-Limits erneuern sich jeden Monat', 'sind Spielsätze unbegrenzt'],
    'es' => ['es', 'Los límites mensuales de conjuntos de juegos se renuevan cada mes', 'son ilimitados en los planes de pago'],
]);

it('shows the free game-set line without a lifetime marker', function (string $locale, string $marker) {
    app(PlansSeeder::class)->run();

    $line = (string) __('pricing.features_scoped.game_set', ['count' => 1, 'questions' => 10], $locale);

    expect($line)->not->toContain($marker)
        ->and($this->get('/'.$locale.'/pricing')->assertOk()->getContent())->toContain(e($line));
})->with([
    'uz' => ['uz', 'umrbod'],
    'ru' => ['ru', 'навсегда'],
    'en' => ['en', 'lifetime'],
    'de' => ['de', 'einmalig'],
    'es' => ['es', 'de por vida'],
]);

it('labels each personal plan with its own game-set allowance in uzbek', function () {
    app(PlansSeeder::class)->run();

    $this->get('/uz/pricing')
        ->assertOk()
        ->assertSee("O'yin to'plami: 25 / oy")
        ->assertSee("O'yin to'plami: 100 / oy")
        ->assertSee("Cheksiz o'yin to'plami");
});

it('keeps plan names unchanged across locales', function () {
    app(PlansSeeder::class)->run();

    $this->get('/ru/pricing')
        ->assertOk()
        ->assertSee('Тарифы')
        ->assertSee('PREMIUM')
        ->assertSee('VIP')
        ->assertDontSee('ПРЕМИУМ');
});

it('names the international rail with the neutral checkout pointer exactly when that rail is on', function (string $path): void {
    app(PlansSeeder::class)->run();
    $note = (string) __('pricing.payments_groups.global.note', [], 'uz');

    // O-116 as re-scoped on 2026-10-14: the dearer price is disclosed at checkout; /pricing
    // only names the rail, and only while it is reachable.
    $this->get($path)->assertOk()->assertDontSee($note);

    Tests\Feature\Billing\LemonSqueezyTestSupport::configure();

    $this->get($path)->assertOk()->assertSee($note)->assertDontSee('qimmatroq');
})->with(['/uz/pricing', '/uz']);

it('redirects the non localized pricing path to the active locale', function () {
    $this->withCookie('locale', 'uz')
        ->get('/pricing')
        ->assertRedirect('/uz/pricing');
});

it('renders pricing and home when a plan feature has no limit and is not marked unlimited', function () {
    app(PlansSeeder::class)->run();

    App\Models\PlanFeature::query()
        ->where('feature_key', 'worksheet')
        ->update(['limit_value' => null, 'unlimited' => false]);

    Illuminate\Support\Facades\Cache::forget(App\Models\Plan::PAID_PLANS_CACHE_KEY);

    $this->get('/uz/pricing')
        ->assertOk()
        ->assertDontSee(':count');

    $this->get('/uz')
        ->assertOk()
        ->assertDontSee(':count');
});

it('never renders a plan feature the catalog has retired', function () {
    app(PlansSeeder::class)->run();

    App\Models\PlanFeature::query()->create([
        'plan_id' => App\Models\Plan::query()->where('code', 'premium')->value('id'),
        'feature_key' => 'wheel',
        'unlimited' => true,
        'period' => 'subscription',
    ]);

    Illuminate\Support\Facades\Cache::forget(App\Models\Plan::PAID_PLANS_CACHE_KEY);

    $this->get('/uz/pricing')
        ->assertOk()
        ->assertSee('PREMIUM')
        ->assertDontSee('Baraban')
        ->assertDontSee('pricing.features.wheel');
});

it('does not leak the :count placeholder for unlimited plan features', function () {
    app(PlansSeeder::class)->run();

    App\Models\PlanFeature::query()
        ->where('feature_key', 'worksheet')
        ->update(['unlimited' => true]);

    Illuminate\Support\Facades\Cache::forget(App\Models\Plan::PAID_PLANS_CACHE_KEY);

    $this->get('/uz/pricing')
        ->assertOk()
        ->assertDontSee(':count');
});

/*
 * UI-05 was one fact with two writers: `/pricing` advertised methods the checkout description for
 * the same rail did not name. The owner confirmed on 2026-09-18 that the hosted checkout genuinely
 * offers all four (O-119), so the rule is that the two surfaces state one list.
 */
it('advertises exactly the international methods the checkout description names', function (string $path): void {
    app(PlansSeeder::class)->run();
    Tests\Feature\Billing\LemonSqueezyTestSupport::configure();

    // The merchant of record is not a payment method, so its wordmark is the one mark the
    // description does not name. Visa and Mastercard are named as a pair rather than singly.
    $methods = ['Google Pay', 'PayPal', 'Cash App Pay'];
    $response = $this->get($path)->assertOk();

    foreach (['uz', 'en', 'ru', 'de', 'es'] as $locale) {
        $description = (string) __('billing.providers.lemon_squeezy.description', [], $locale);

        foreach ($methods as $method) {
            expect($description)->toContain($method);
        }
    }

    foreach ($methods as $method) {
        $response->assertSee('alt="'.$method.'"', false);
    }

    $response->assertSee('alt="Lemon Squeezy"', false)
        ->assertSee('alt="Visa"', false)
        ->assertSee('alt="MasterCard"', false);
})->with(['/uz/pricing', '/uz']);

it('advertises no international method while that rail is unreachable', function (): void {
    app(PlansSeeder::class)->run();

    $this->get('/uz/pricing')
        ->assertOk()
        ->assertDontSee('alt="Google Pay"', false)
        ->assertDontSee('alt="PayPal"', false)
        ->assertDontSee('alt="Cash App Pay"', false)
        ->assertDontSee('alt="Lemon Squeezy"', false)
        // O-119 (b): Click is an Uzcard/Humo rail and Paynet is a wallet, so with the international
        // rail off there is no way to pay here with either of these either.
        ->assertDontSee('alt="Visa"', false)
        ->assertDontSee('alt="MasterCard"', false)
        // The local marks stay, because the local rails are what is left.
        ->assertSee('alt="Click"', false)
        ->assertSee('alt="Uzcard / Humo"', false);
});

it('offers the free plan to a guest and the dashboard to a signed-in person', function (): void {
    $this->seed(PlansSeeder::class);
    $link = fn (string $label): string => '#href="([^"]+)"[^>]*>\s*<span>'.preg_quote(e($label), '#').'</span>#';

    $guest = (string) $this->get('/uz/pricing')->assertOk()->getContent();
    expect(preg_match($link(__('pricing.free_cta')), $guest, $matches))->toBe(1)
        ->and($matches[1])->toBe('/uz/register');

    $member = (string) $this->actingAs(App\Models\User::factory()->create())->get('/uz/pricing')->assertOk()->getContent();
    expect(preg_match($link(__('home.hero.dashboard_cta')), $member, $matches))->toBe(1)
        ->and($matches[1])->toBe('/uz/dashboard')
        ->and($member)->not->toContain('<span>'.__('pricing.free_cta').'</span>');
});
