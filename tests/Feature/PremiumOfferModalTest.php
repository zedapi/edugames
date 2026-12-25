<?php

use App\Models\Plan;
use App\Models\PremiumOffer;
use App\Models\PremiumOfferCampaign;
use App\Models\User;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Billing\PremiumOfferService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // The country prompt opens on the dashboard for a profile with no country and the offer
    // stands down behind it, so these cases state which dialog the render is about.
    config()->set('profile.country_prompt.enabled', false);

    $this->seed(PlansSeeder::class);

    Plan::query()->where('code', 'vip')->update(['price_minor' => 19_900_000]);

    $this->plan = Plan::query()->where('code', 'vip')->firstOrFail();

    PremiumOfferCampaign::query()->create([
        'key' => 'ladder-2026-12',
        'plan_id' => $this->plan->getKey(),
        'is_active' => true,
        'rollout_percentage' => 100,
        'granted_cap' => 1000,
        'offer_lifetime_hours' => 72,
        'stage_gap_days' => 7,
        'cooldown_days' => 30,
        'min_charge_minor' => 1_000_000,
    ]);

    // Eligible under the owner's activity rule: used the product, came back inside the window.
    $this->buyer = User::factory()->create(['last_login_at' => now()]);

    Illuminate\Support\Facades\DB::table('daily_user_activity_stats')->insert([
        'stat_date' => now()->subDays(2)->toDateString(),
        'actor_key' => 'u:'.$this->buyer->getKey(),
        'user_id' => $this->buyer->getKey(),
        'event_key' => App\Services\Analytics\DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT,
        'context_key' => '',
        'total_count' => 3,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

it('renders the modal on an allowlisted route with figures from one quote', function (): void {
    $this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'uz']))
        ->assertOk()
        ->assertSee(__('premium_offer.stages.30.headline'))
        ->assertSee('139 300')
        ->assertSee('199 000')
        ->assertSee('−30%', false)
        ->assertSee('11 609');
});

it('grants and shows exactly one impression however often the page is opened', function (): void {
    foreach (range(1, 3) as $ignored) {
        $this->actingAs($this->buyer)->get(route('dashboard', ['locale' => 'uz']))->assertOk();
    }

    $offer = PremiumOffer::query()->where('user_id', $this->buyer->getKey())->firstOrFail();

    expect(PremiumOffer::query()->where('user_id', $this->buyer->getKey())->count())->toBe(1)
        ->and($offer->events()->where('event', 'shown')->count())->toBe(1)
        ->and($offer->status)->toBe(PremiumOffer::STATUS_SHOWN);
});

it('never renders the generated code into the page', function (): void {
    $this->actingAs($this->buyer)->get(route('dashboard', ['locale' => 'uz']))->assertOk();

    $code = PremiumOffer::query()->where('user_id', $this->buyer->getKey())->firstOrFail()->promoCode->code;

    $this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'uz']))
        ->assertOk()
        ->assertDontSee($code, false);
});

it('does not render on a route outside the allowlist', function (): void {
    $this->actingAs($this->buyer)
        ->get(route('games.mine', ['locale' => 'uz']))
        ->assertOk()
        ->assertDontSee(__('premium_offer.stages.30.headline'));

    expect(PremiumOffer::query()->where('user_id', $this->buyer->getKey())->count())->toBe(0);
});

it('renders nothing for a buyer the campaign does not admit', function (): void {
    PremiumOfferCampaign::query()->update(['rollout_percentage' => 0]);

    $this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'uz']))
        ->assertOk()
        ->assertDontSee(__('premium_offer.stages.30.headline'));
});

it('records a dismissal and stops rendering the modal', function (): void {
    $this->actingAs($this->buyer)->get(route('dashboard', ['locale' => 'uz']))->assertOk();

    $offer = PremiumOffer::query()->where('user_id', $this->buyer->getKey())->firstOrFail();

    $this->actingAs($this->buyer)
        ->postJson(route('premium-offer.dismiss', ['locale' => 'uz']), ['offer' => $offer->public_id])
        ->assertNoContent();

    expect($offer->fresh()->status)->toBe(PremiumOffer::STATUS_DISMISSED)
        ->and($offer->fresh()->next_stage_at)->not->toBeNull();

    $this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'uz']))
        ->assertOk()
        ->assertDontSee(__('premium_offer.stages.30.headline'));
});

it('ignores a dismissal aimed at another buyer offer', function (): void {
    $this->actingAs($this->buyer)->get(route('dashboard', ['locale' => 'uz']))->assertOk();

    $offer = PremiumOffer::query()->where('user_id', $this->buyer->getKey())->firstOrFail();
    $stranger = User::factory()->create();

    $this->actingAs($stranger)
        ->postJson(route('premium-offer.dismiss', ['locale' => 'uz']), ['offer' => $offer->public_id])
        ->assertNoContent();

    expect($offer->fresh()->status)->toBe(PremiumOffer::STATUS_SHOWN);
});

it('renders the stage the ladder has reached, in the buyer locale', function (): void {
    $service = app(PremiumOfferService::class);
    $service->dismiss($service->offerFor($this->buyer));
    $this->travel(7)->days();

    $this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'ru']))
        ->assertOk()
        ->assertSee(__('premium_offer.stages.50.headline', [], 'ru'))
        ->assertSee('99 500');
});

/**
 * The browser spec drives a harness copy of this markup, and nothing else keeps the two equal:
 * moving one of these hooks in the partial would leave all six of its cases green.
 */
it('keeps every hook the browser harness drives', function (): void {
    $html = $this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'uz']))
        ->assertOk()
        ->getContent();

    $hooks = [
        'x-data="premiumOfferModal(',
        'x-ref="dialog"',
        'data-po-initial',
        'role="dialog"',
        'aria-modal="true"',
        'backdrop-blur-sm',
        'x-show="failed"',
        'aria-labelledby="premium-offer-title"',
        'aria-describedby="premium-offer-body"',
    ];

    $spec = (string) file_get_contents(base_path('tests/browser/premium-offer-modal.spec.js'));

    foreach ($hooks as $hook) {
        expect($html)->toContain($hook)
            ->and($spec)->toContain($hook);
    }

    expect($html)->toContain('data-app-shell');
});

it('ranks itself above a deferrable country prompt and stands down only for a required one', function (): void {
    config()->set('profile.country_prompt.enabled', true);
    config()->set('profile.country_prompt.required', false);

    $this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'uz']))
        ->assertOk()
        ->assertSee('po-modal__panel', false)
        ->assertSee('z-[100150]', false);

    expect(PremiumOffer::query()->where('user_id', $this->buyer->getKey())->exists())->toBeTrue();

    config()->set('profile.country_prompt.required', true);
    $other = User::factory()->create(['last_login_at' => now()]);

    Illuminate\Support\Facades\DB::table('daily_user_activity_stats')->insert([
        'stat_date' => now()->subDays(2)->toDateString(),
        'actor_key' => 'u:'.$other->getKey(),
        'user_id' => $other->getKey(),
        'event_key' => App\Services\Analytics\DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT,
        'context_key' => '',
        'total_count' => 3,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($other)
        ->get(route('dashboard', ['locale' => 'uz']))
        ->assertOk()
        ->assertDontSee('po-modal__panel', false);

    expect(PremiumOffer::query()->where('user_id', $other->getKey())->exists())->toBeFalse();

    $this->actingAs($other)
        ->get(route('games.index', ['locale' => 'uz']))
        ->assertOk()
        ->assertSee('po-modal__panel', false);
});

it('keeps the page up when the impression write fails', function (): void {
    $this->app->bind(PremiumOfferService::class, function ($app) {
        return new class($app->make(App\Services\Billing\CheckoutService::class), $app->make(App\Services\Billing\PlanPriceCampaignService::class), $app->make(App\Services\Analytics\DailyAnalyticsService::class)) extends PremiumOfferService
        {
            public function markShown(PremiumOffer $offer): void
            {
                throw new RuntimeException('impression write failed');
            }
        };
    });

    $this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'uz']))
        ->assertOk()
        ->assertDontSee('po-modal__panel', false);

    $codes = Illuminate\Support\Facades\DB::table('promo_codes')->count();

    $this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'uz']))
        ->assertOk()
        ->assertDontSee('po-modal__panel', false);

    expect(Illuminate\Support\Facades\DB::table('promo_codes')->count())->toBe($codes);
    expect(PremiumOffer::query()->where('user_id', $this->buyer->getKey())->count())->toBe(1);
});

it('never logs the exception message from the render boundary', function (): void {
    $leaked = 'EDU-LEAKED-CODE-9931';

    $this->app->bind(PremiumOfferService::class, function ($app) use ($leaked) {
        return new class($app->make(App\Services\Billing\CheckoutService::class), $app->make(App\Services\Billing\PlanPriceCampaignService::class), $app->make(App\Services\Analytics\DailyAnalyticsService::class), $leaked) extends PremiumOfferService
        {
            public function __construct(
                App\Services\Billing\CheckoutService $checkout,
                App\Services\Billing\PlanPriceCampaignService $campaigns,
                App\Services\Analytics\DailyAnalyticsService $analytics,
                private readonly string $leaked,
            ) {
                parent::__construct($checkout, $campaigns, $analytics);
            }

            public function offerFor(?User $user): ?PremiumOffer
            {
                throw new Illuminate\Database\QueryException(
                    'sqlite',
                    'insert into "promo_codes" ("code") values (?)',
                    [$this->leaked],
                    new PDOException('UNIQUE constraint failed: promo_codes.code'),
                );
            }
        };
    });

    $captured = [];

    Illuminate\Support\Facades\Log::shouldReceive('error')
        ->once()
        ->andReturnUsing(function (string $event, array $context) use (&$captured): void {
            $captured = ['event' => $event, 'context' => $context];
        });

    $this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'uz']))
        ->assertOk()
        ->assertDontSee('po-modal__panel', false);

    expect($captured['event'])->toBe('offer.render_failed');
    expect(json_encode($captured['context']))->not->toContain($leaked);
    expect($captured['context'])->not->toHaveKey('message');
});

it('states the period the price buys from the plan, not a fixed word', function (): void {
    $this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'uz']))
        ->assertOk()
        ->assertSee('/ yil');

    $this->plan->forceFill(['duration_months' => 1])->save();

    $this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'uz']))
        ->assertOk()
        ->assertSee('/ oy')
        ->assertDontSee('/ yil');
});

it('renders the offer art from the hashed media manifest', function (): void {
    $html = $this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'uz']))
        ->assertOk()
        ->getContent();

    expect($html)->toContain(\App\Support\MediaAsset::url('premium-offer/gift.webp'))
        ->and($html)->toContain(\App\Support\MediaAsset::url('premium-offer/gift-still.webp'));
});

it('answers the offer click with the plan instead of a redirect, and still binds it', function (): void {
    $offer = app(App\Services\Billing\PremiumOfferService::class)->offerFor($this->buyer);

    $this->actingAs($this->buyer)
        ->postJson(route('checkout.select', ['locale' => 'uz']), [
            'plan_code' => $this->plan->code,
            'offer' => $offer->public_id,
        ])
        ->assertOk()
        ->assertExactJson(['plan' => $this->plan->code]);

    expect($offer->fresh()->status)->toBe(App\Models\PremiumOffer::STATUS_CLICKED)
        ->and(session('billing.selected_plan_code'))->toBe($this->plan->code);
});

it('carries the payment dialog on the page the offer appears on', function (): void {
    $html = $this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'uz']))
        ->assertOk()
        ->getContent();

    // The dialog's body is fetched on its first open, so what the page carries is the shell and
    // the panel's behaviour, not a buyer's quote.
    expect($html)->toContain('id="checkout-dialog-body"')
        ->and($html)->toContain('checkoutDialog({')
        ->and($html)->toContain('function billingCheckout(config)')
        ->and($html)->not->toContain('checkout-panel--modal');
});

it('leaves the hold open for a fetched dialog with no offer bound', function (): void {
    $html = $this->actingAs($this->buyer)
        ->get(route('checkout.panel', ['locale' => 'uz']))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('offerBound: false')
        ->and($html)->toContain('startsHoldOnLoad: true');
});

it('closes the hold once the offer is bound, because the rail refuses it then', function (): void {
    $offer = app(App\Services\Billing\PremiumOfferService::class)->offerFor($this->buyer);

    $this->actingAs($this->buyer)
        ->postJson(route('checkout.select', ['locale' => 'uz']), [
            'plan_code' => $this->plan->code,
            'offer' => $offer->public_id,
        ])
        ->assertOk();

    $html = $this->actingAs($this->buyer)
        ->get(route('checkout.panel', ['locale' => 'uz']))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('offerBound: true')
        ->and($html)->toContain('startsHoldOnLoad: false')
        ->and($html)->toContain('checkout-panel--modal');
});

it('loads the payment panel stylesheet on every page that carries the dialog', function (): void {
    // The surfaces are taken from what this installation answers: `library.index` registers only
    // while the library is unfrozen, and answers 404 when it is.
    $checked = 0;

    foreach (['dashboard', 'profile', 'games.index', 'materials.index', 'library.index'] as $route) {
        if (! Illuminate\Support\Facades\Route::has($route)) {
            continue;
        }

        $response = $this->actingAs($this->buyer)->get(route($route, ['locale' => 'uz']));

        if ($response->status() !== 200) {
            continue;
        }

        $html = $response->getContent();

        if (! str_contains($html, 'id="checkout-dialog-body"')) {
            continue;
        }

        expect($html)->toMatch('#<link[^>]+href="[^"]*materials[^"]*\\.css"#');
        $checked++;
    }

    expect($checked)->toBeGreaterThanOrEqual(3);
});

it('leaves the offer in granted while an administrator is impersonating the holder', function (): void {
    $admin = User::factory()->create();

    // Granted through the service rather than a render, so the offer carries its minted code and
    // has not been shown yet: the state in which the two writes are not idempotent.
    $offer = app(PremiumOfferService::class)->offerFor($this->buyer);

    expect($offer)->toBeInstanceOf(PremiumOffer::class)
        ->and($offer->status)->toBe(PremiumOffer::STATUS_GRANTED);

    $this->withSession([AdminImpersonationService::SESSION_IMPERSONATOR_ID => $admin->getKey()])
        ->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'uz']))
        ->assertOk()
        ->assertSee(__('premium_offer.stages.30.headline'));

    expect($offer->fresh()->status)->toBe(PremiumOffer::STATUS_GRANTED)
        ->and($offer->fresh()->first_shown_at)->toBeNull()
        ->and($offer->events()->where('event', 'shown')->count())->toBe(0);

    // The holder's own render still advances it, so the refusal is the impersonated session and
    // not an offer this page could never show.
    $this->flushSession();
    $this->actingAs($this->buyer)->get(route('dashboard', ['locale' => 'uz']))->assertOk();

    expect($offer->fresh()->status)->toBe(PremiumOffer::STATUS_SHOWN)
        ->and($offer->fresh()->first_shown_at)->not->toBeNull();
});

function premiumOfferLines(string $html): array
{
    preg_match('#<ul class="flex flex-col gap-2 border-t[^>]*>(.*?)</ul>#s', $html, $list);
    preg_match_all('#<li[^>]*>(.*?)</li>#s', $list[1] ?? '', $items);

    return array_map(
        static fn (string $item): string => trim(html_entity_decode((string) preg_replace('/\s+/', ' ', strip_tags($item)), ENT_QUOTES)),
        $items[1],
    );
}

it('names the game set and worksheet allowances the plan really carries', function (string $locale, array $expected): void {
    $html = $this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => $locale]))
        ->assertOk()
        ->getContent();

    expect(premiumOfferLines($html))->toBe($expected);
})->with([
    'en' => ['en', ['One payment — one year of VIP', '300 worksheets', 'Unlimited game sets', 'Every VIP feature']],
    'uz' => ['uz', ["Bir martalik to'lov — 1 yillik VIP", '300 Ishchi varaq', "Cheksiz o'yin to'plami", 'Barcha VIP imkoniyatlari']],
    'ru' => ['ru', ['Разовый платёж — год VIP', '300 рабочих листов', 'Безлимитные наборы игр', 'Все возможности VIP']],
    'de' => ['de', ['Einmalzahlung — ein Jahr VIP', '300 Arbeitsblätter', 'Unbegrenzte Spiel-Sets', 'Alle VIP-Funktionen']],
    'es' => ['es', ['Un solo pago: un año de VIP', '300 hojas de trabajo', 'Conjuntos de juegos ilimitados', 'Todas las funciones VIP']],
]);

it('follows a change of the plan allowance and leaves out one the plan does not carry', function (): void {
    $this->plan->features()->where('feature_key', 'worksheet')->update(['limit_value' => 120]);
    $this->plan->features()->where('feature_key', 'game_set')->update(['unlimited' => false, 'limit_value' => 40]);

    $lines = premiumOfferLines($this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'en']))
        ->assertOk()
        ->getContent());

    expect($lines)->toBe(['One payment — one year of VIP', '120 worksheets', '40 game sets', 'Every VIP feature']);

    $this->plan->features()->where('feature_key', 'worksheet')->delete();

    $lines = premiumOfferLines($this->actingAs($this->buyer)
        ->get(route('dashboard', ['locale' => 'en']))
        ->assertOk()
        ->getContent());

    expect($lines)->toBe(['One payment — one year of VIP', '40 game sets', 'Every VIP feature']);
});
