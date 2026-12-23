<?php

use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PlanProviderPrice;
use App\Models\User;
use App\Services\Auth\IpLocationService;
use App\Support\RequestCountry;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
    LemonSqueezyTestSupport::configure();
    countryPricedLookupReturns([
        '203.0.113.7' => ['country_code' => 'US'],
        '213.230.64.1' => ['country_code' => 'UZ'],
    ]);
});

/**
 * The resolver reads one lookup service, stubbed here so no case depends on a GeoIP database.
 * An address absent from the map resolves to nothing, which is the unresolved branch.
 */
function countryPricedLookupReturns(array $byIp): void
{
    app()->instance(IpLocationService::class, new class($byIp) extends IpLocationService
    {
        public function __construct(private readonly array $byIp) {}

        public function details(string $ipAddress): array
        {
            return $this->byIp[$ipAddress] ?? [];
        }
    });

    app()->forgetInstance(RequestCountry::class);
}

function countryPricedCountingLookup(): object
{
    $lookup = new class extends IpLocationService
    {
        public int $calls = 0;

        public function __construct() {}

        public function details(string $ipAddress): array
        {
            $this->calls++;

            return [];
        }
    };

    app()->instance(IpLocationService::class, $lookup);
    app()->forgetInstance(RequestCountry::class);

    return $lookup;
}

/**
 * A CSP nonce and the theme menu's element id are fresh per response. Livewire also injects its
 * assets only once per process, so a parallel worker can include them in either rendering.
 * Normalise those framework-owned differences before the business markup is compared byte for byte.
 */
function countryPricedStableHtml(string $html): string
{
    $html = (string) preg_replace('/<!-- Livewire Styles -->.*?(?=<\/head>)/s', '', $html);
    $html = (string) preg_replace('/<!-- Livewire Scripts -->.*?(?=<\/body>)/s', '', $html);
    $html = (string) preg_replace('/<script src="[^"]*\/livewire[^"]*"[^>]*><\/script>\s*/', '', $html);
    $html = (string) preg_replace('/nonce="[^"]*"/', 'nonce=""', $html);

    return (string) preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', 'uuid', $html);
}

/**
 * The dollar rendering is all or nothing for the card, so a case that wants it has to move
 * every paid plan to the dollar store, which is what OP-5 does in one step.
 */
function countryPricedWholeLadderInUsd(): void
{
    LemonSqueezyTestSupport::moveToUsdStore('plus', 499, 'variant-usd-plus');
    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199, 'variant-usd-premium');
    LemonSqueezyTestSupport::moveToUsdStore('vip', 3999, 'variant-usd-vip');
}

function countryPricedSoumLabel(string $locale): string
{
    return ['en' => 'UZS', 'uz' => "so'm", 'ru' => 'сум', 'de' => 'UZS', 'es' => 'UZS'][$locale];
}

/**
 * UI-19: a single figure is printed only in the currency the rail the checkout pre-selects
 * will quote, so the dollar card needs the rail preference on as well. Both switches move
 * together here, and the case below holds one of them to prove the dependency.
 */
function countryPricedPage(bool $enabled = true): void
{
    config([
        'edugames.payments.defaults.country_priced_pricing_page_enabled' => $enabled,
        'edugames.payments.rail_order_by_country_enabled' => $enabled,
    ]);
}

/**
 * The currency the checkout will actually quote the same visitor, read from the rail it
 * pre-selects and the plan it pre-selects, not from a rail this case names. `$session` carries
 * the rail a buyer chose on an earlier attempt, which is what `CheckoutController::store()`
 * writes and what SEC-29 showed the page never saw.
 */
function countryPricedCheckoutCurrency(object $test, string $ip, array $session = []): string
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $response = $test->actingAs($user)
        ->withSession($session)
        ->withServerVariables(['REMOTE_ADDR' => $ip])
        ->get('/uz/checkout/panel')
        ->assertOk();

    $plan = (string) $response->viewData('selectedPlan')->code;
    $provider = (string) $response->viewData('selectedProvider');

    return (string) $response->viewData('railPricesByPlan')[$plan][$provider]['currency'];
}

function countryPricedPricingPage(object $test, string $locale = 'uz', string $ip = '213.230.64.1', array $session = [])
{
    return $test->withSession($session)
        ->withServerVariables(['REMOTE_ADDR' => $ip])
        ->get('/'.$locale.'/pricing')
        ->assertOk();
}

/**
 * O-247: one price per visitor, chosen by the request IP. The amount charged still belongs to
 * the rail the visitor picks at checkout — this is the page only.
 */
it('renders the dollar ladder to a visitor outside Uzbekistan', function (string $locale, string $rail): void {
    countryPricedPage();
    countryPricedWholeLadderInUsd();

    $content = countryPricedPricingPage($this, $locale, '203.0.113.7')->getContent();

    expect($content)->toContain('>4.99</span>')
        ->and($content)->toContain('>11.99</span>')
        ->and($content)->toContain('>39.99</span>')
        ->and($content)->toContain('>USD</span>')
        ->and($content)->not->toContain('>'.countryPricedSoumLabel($locale).'</span>')
        ->and($content)->not->toContain('96 000')
        ->and($content)->not->toContain('18 000')
        ->and($content)->not->toContain('11.99 USD · '.$rail);
})->with([
    'english' => ['en', 'international card'],
    'uzbek' => ['uz', 'xalqaro karta'],
    'russian' => ['ru', 'международная карта'],
    'german' => ['de', 'internationale Karte'],
    'spanish' => ['es', 'tarjeta internacional'],
]);

it('renders the soum ladder to a visitor inside Uzbekistan', function (): void {
    countryPricedPage();
    countryPricedWholeLadderInUsd();

    $content = countryPricedPricingPage($this, 'uz', '213.230.64.1')->getContent();

    expect($content)->toContain('96 000')
        ->and($content)->not->toContain('>11.99</span>');
});

/**
 * An address the resolver cannot name is Uzbekistan, which is the precedence the checkout's
 * rail pre-selection already states.
 */
it('renders a visitor whose country cannot be resolved exactly as one inside Uzbekistan', function (): void {
    countryPricedPage();
    countryPricedWholeLadderInUsd();

    $unresolved = countryPricedPricingPage($this, 'uz', '198.51.100.9')->getContent();
    $uzbek = countryPricedPricingPage($this, 'uz', '213.230.64.1')->getContent();

    expect($unresolved)->toContain('96 000')
        ->and($unresolved)->not->toContain('>11.99</span>')
        ->and(countryPricedStableHtml($unresolved))->toBe(countryPricedStableHtml($uzbek));
});

/**
 * SEC-19: with one paid plan still in soum the card would state two currencies at once, so the
 * whole page stays in soum until every paid plan carries a dollar price.
 */
it('keeps the whole page in soum outside Uzbekistan while one paid plan carries no dollar price', function (): void {
    countryPricedPage();
    LemonSqueezyTestSupport::moveToUsdStore('plus', 499, 'variant-usd-plus');
    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199, 'variant-usd-premium');

    $content = countryPricedPricingPage($this, 'uz', '203.0.113.7')->getContent();

    expect($content)->toContain('96 000')
        ->and($content)->toContain('259 000')
        ->and($content)->not->toContain('>11.99</span>')
        ->and($content)->not->toContain('>4.99</span>');
});

/**
 * SEC-22: the rule has to test agreement, not nullness — two foreign currencies both pass a null
 * check and the card would state both.
 */
it('keeps the whole page in soum while two paid plans disagree about the currency', function (): void {
    countryPricedPage();
    countryPricedWholeLadderInUsd();

    $plan = Plan::query()->where('code', 'vip')->firstOrFail();
    DB::table('plan_provider_prices')
        ->where('plan_id', $plan->getKey())
        ->where('provider_code', LemonSqueezyTestSupport::PROVIDER_CODE)
        ->update(['currency' => 'GBP']);

    $content = countryPricedPricingPage($this, 'uz', '203.0.113.7')->getContent();

    expect($content)->toContain('96 000')
        ->and($content)->not->toContain('>11.99</span>')
        ->and($content)->not->toContain('>GBP</span>');
});

it('keeps the soum ladder outside Uzbekistan while no plan carries a dollar price', function (): void {
    countryPricedPage();

    $content = countryPricedPricingPage($this, 'uz', '203.0.113.7')->getContent();

    expect($content)->toContain('96 000')
        ->and($content)->not->toContain('USD · ');
});

it('keeps the soum ladder outside Uzbekistan while the international rail is unavailable', function (): void {
    countryPricedPage();
    countryPricedWholeLadderInUsd();
    PaymentProvider::query()->where('code', LemonSqueezyTestSupport::PROVIDER_CODE)->update(['is_active' => false]);

    $content = countryPricedPricingPage($this, 'uz', '203.0.113.7')->getContent();

    expect($content)->toContain('96 000')
        ->and($content)->not->toContain('>11.99</span>');
});

/**
 * The switch off is PR-5's card, kept as the rollback proof: both figures, one card, the same
 * HTML for every visitor.
 */
it('shows both figures on one card while the switch is off', function (string $locale, string $rail): void {
    countryPricedPage(false);
    countryPricedWholeLadderInUsd();

    $content = countryPricedPricingPage($this, $locale, '203.0.113.7')->getContent();

    expect($content)->toContain('11.99 USD · '.$rail)
        ->and($content)->toContain('96 000')
        ->and($content)->toContain('48 000');
})->with([
    'english' => ['en', 'international card'],
    'uzbek' => ['uz', 'xalqaro karta'],
    'russian' => ['ru', 'международная карта'],
    'german' => ['de', 'internationale Karte'],
    'spanish' => ['es', 'tarjeta internacional'],
]);

/**
 * SEC-20: the team quote is priced in soum and has no dollar form, and both panels sit in the
 * DOM at once, so a visible team panel keeps the dollar figure out of the headline. UI-19
 * decides what replaces it: the pre-selected rail quotes those dollars, so hiding them
 * entirely would be the page naming a price the checkout does not charge, and the card falls
 * back to the both-figures rendering rather than to a soum-only one.
 */
it('keeps the headline in soum while the team panel states a soum quote', function (): void {
    countryPricedPage();
    config(['organizations.enabled' => true]);
    Plan::query()->where('code', 'team')->update(['is_public' => true]);
    countryPricedWholeLadderInUsd();

    $content = countryPricedPricingPage($this, 'uz', '203.0.113.7')->getContent();

    expect($content)->toContain('pricing-panel-personal')
        ->and($content)->toContain('96 000')
        ->and($content)->not->toContain('>11.99</span>')
        ->and($content)->toContain('11.99 USD · xalqaro karta')
        ->and(countryPricedCheckoutCurrency($this, '203.0.113.7'))->toBe('USD');
});

/**
 * The home page renders the same card from its own controller, and the owner's answer of
 * 2026-11-04 is that one visitor sees one price on both pages.
 */
it('renders the home page card the same way as the pricing page', function (bool $enabled, string $ip, string $expected, string $absent): void {
    countryPricedPage($enabled);
    countryPricedWholeLadderInUsd();

    $content = $this->withServerVariables(['REMOTE_ADDR' => $ip])->get('/uz')->assertOk()->getContent();

    expect($content)->toContain($expected);

    if ($absent !== '') {
        expect($content)->not->toContain($absent);
    }
})->with([
    'switch off keeps both figures' => [false, '203.0.113.7', '11.99 USD · xalqaro karta', ''],
    'outside uzbekistan states dollars' => [true, '203.0.113.7', '>11.99</span>', '96 000'],
    'inside uzbekistan states soum' => [true, '213.230.64.1', '96 000', '>11.99</span>'],
    'unresolved country states soum' => [true, '198.51.100.9', '96 000', '>11.99</span>'],
]);

it('never consults the country resolver while the switch is off', function (): void {
    countryPricedPage(false);
    countryPricedWholeLadderInUsd();
    $lookup = countryPricedCountingLookup();

    countryPricedPricingPage($this, 'uz', '203.0.113.7');

    expect($lookup->calls)->toBe(0);

    countryPricedPage();

    countryPricedPricingPage($this, 'uz', '203.0.113.7');

    expect($lookup->calls)->toBeGreaterThan(0);
});

it('answers the pricing page uncached and private under every rendering', function (bool $enabled, string $ip): void {
    countryPricedPage($enabled);
    countryPricedWholeLadderInUsd();

    $response = countryPricedPricingPage($this, 'uz', $ip);

    expect($response->headers->get('cache-control'))->toContain('no-cache')
        ->and($response->headers->get('cache-control'))->toContain('private');
})->with([
    'switch off' => [false, '203.0.113.7'],
    'inside uzbekistan' => [true, '213.230.64.1'],
    'outside uzbekistan' => [true, '203.0.113.7'],
    'country unresolved' => [true, '198.51.100.9'],
]);

/**
 * SEC-21: the facts hash keys the support knowledge cache, so a country must never reach it.
 */
it('hashes the same facts whatever country the page resolved', function (): void {
    countryPricedPage();
    countryPricedWholeLadderInUsd();

    $builder = app(App\Support\Pricing\PublicPricingFactsBuilder::class);

    $us = $builder->build('uz', false, 'US');
    $uz = $builder->build('uz', false, 'UZ');
    $off = $builder->build('uz', false, null);

    expect($us->priceRendering)->toBe(App\Support\Pricing\PublicPricingFacts::RENDER_INTERNATIONAL)
        ->and($uz->priceRendering)->toBe(App\Support\Pricing\PublicPricingFacts::RENDER_LOCAL)
        ->and($off->priceRendering)->toBe(App\Support\Pricing\PublicPricingFacts::RENDER_BOTH)
        ->and($us->hash())->toBe($uz->hash())
        ->and($us->hash())->toBe($off->hash());
});

/**
 * The dollar sentence is only true once a plan carries a dollar price. Before the price row
 * moves the rail still quotes soum, and claiming dollars would be the page lying.
 */
it('claims dollar billing only once a plan carries a dollar price', function (): void {
    $plain = $this->get('/en/pricing')->assertOk()->getContent();

    expect($plain)->toContain('the final amount and payment terms are shown at checkout')
        ->and($plain)->not->toContain('charged in US dollars');

    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199);

    $priced = $this->get('/en/pricing')->assertOk()->getContent();

    expect($priced)->toContain('charged in US dollars');
});

it('states the dollar amount on the checkout page the buyer sees before leaving it', function (): void {
    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $content = $this->actingAs($user)->get('/uz/checkout/panel')->assertOk()->getContent();

    expect($content)->toContain('rail_prices')
        ->and($content)->toContain('1199')
        ->and($content)->toContain('USD');
});

/**
 * The difference row is the international rail's own, so no other rail inherits its wording.
 */
it('names the checkout difference row after the international rail in every locale', function (string $locale, string $label, string $generic): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $content = $this->actingAs($user)->get('/'.$locale.'/checkout/panel')->assertOk()->getContent();

    expect($content)->toContain(Js::from($label)->toHtml())
        ->and($content)->toContain(Js::from($generic)->toHtml())
        ->and($content)->toContain("selectedProvider === 'lemon_squeezy' ?");
})->with([
    'english' => ['en', 'International card price difference', 'Service price adjustment'],
    'uzbek' => ['uz', 'Xalqaro karta narxi farqi', "Xizmat narxi o'zgarishi"],
    'russian' => ['ru', 'Разница в цене для международной карты', 'Изменение стоимости услуги'],
    'german' => ['de', 'Preisunterschied bei internationaler Karte', 'Anpassung des Servicepreises'],
    'spanish' => ['es', 'Diferencia de precio con tarjeta internacional', 'Ajuste del precio del servicio'],
]);

/**
 * UI-12: a soum price on the international rail is not an "international card" price. Left
 * unguarded it reprinted the headline figure under a second label and flipped the page's
 * note to the dollar claim.
 */
it('treats an absolute soum price on the international rail as no international price', function (): void {
    LemonSqueezyTestSupport::configureUsdStore();

    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    PlanProviderPrice::query()
        ->where('plan_id', $plan->getKey())
        ->where('provider_code', LemonSqueezyTestSupport::PROVIDER_CODE)
        ->firstOrFail()
        ->forceFill(['price_minor' => 7_000_000, 'currency' => 'UZS'])
        ->save();

    $content = $this->get('/en/pricing')->assertOk()->getContent();

    expect($content)->not->toContain('· international card')
        ->and($content)->not->toContain('charged in US dollars')
        ->and($content)->toContain('the final amount and payment terms are shown at checkout');
});

/**
 * UI-19: the page used to read `country_priced_pricing_page_enabled` and the checkout
 * `rail_order_by_country_enabled`, so with the first on and the second off — its
 * default — a visitor abroad read `11.99 USD` as the page's only amount and then reached a
 * checkout quoting 96 000 UZS on Paynet, a figure the page no longer printed.
 */
it('shows the currency the checkout will quote the same visitor', function (bool $railPreference, string $expectedPage, string $absentFromPage, string $expectedCurrency): void {
    config([
        'edugames.payments.defaults.country_priced_pricing_page_enabled' => true,
        'edugames.payments.rail_order_by_country_enabled' => $railPreference,
    ]);
    countryPricedWholeLadderInUsd();

    $content = countryPricedPricingPage($this, 'uz', '203.0.113.7')->getContent();

    expect($content)->toContain($expectedPage)
        ->and($content)->not->toContain($absentFromPage)
        ->and(countryPricedCheckoutCurrency($this, '203.0.113.7'))->toBe($expectedCurrency);
})->with([
    'rail preference off keeps the page on the soum the checkout quotes' => [false, '96 000', '>11.99</span>', 'UZS'],
    'rail preference on moves both to dollars' => [true, '>11.99</span>', '96 000', 'USD'],
]);

/**
 * The same agreement from the other side: whenever the card prints exactly one currency, that
 * currency is the one the pre-selected rail quotes. A card printing both figures constrains
 * nothing, because neither amount is then the page's only answer.
 */
it('never prints a single headline currency the pre-selected rail does not quote', function (bool $railPreference, string $ip, array $session = []): void {
    config([
        'edugames.payments.defaults.country_priced_pricing_page_enabled' => true,
        'edugames.payments.rail_order_by_country_enabled' => $railPreference,
    ]);
    countryPricedWholeLadderInUsd();

    $content = countryPricedPricingPage($this, 'uz', $ip, $session)->getContent();
    $quoted = countryPricedCheckoutCurrency($this, $ip, $session);

    $printsDollars = str_contains($content, '>11.99</span>') || str_contains($content, '11.99 USD');
    $printsSoum = str_contains($content, '96 000');

    expect($printsDollars || $printsSoum)->toBeTrue();

    if ($printsDollars && ! $printsSoum) {
        expect($quoted)->toBe('USD');
    }

    if ($printsSoum && ! $printsDollars) {
        expect($quoted)->toBe('UZS');
    }
})->with([
    'outside uzbekistan, rail preference off' => [false, '203.0.113.7'],
    'outside uzbekistan, rail preference on' => [true, '203.0.113.7'],
    'inside uzbekistan, rail preference on' => [true, '213.230.64.1'],
    'country unresolved, rail preference on' => [true, '198.51.100.9'],
    'outside uzbekistan with a remembered soum rail' => [true, '203.0.113.7', ['billing.selected_provider_code' => 'paynet']],
    'outside uzbekistan with a remembered card rail' => [true, '203.0.113.7', ['billing.selected_provider_code' => 'click_card']],
    'inside uzbekistan with a remembered dollar rail' => [true, '213.230.64.1', ['billing.selected_provider_code' => 'lemon_squeezy']],
]);

/**
 * O-247 names the country, not the rail: a visitor inside Uzbekistan reads soum even when the
 * admin default rail is the international one, which is the only configuration where the
 * pre-selected rail quotes dollars to a domestic visitor. The dollars it will charge still
 * have to appear, so this is the both-figures card and not a soum-only one.
 */
it('keeps a visitor inside Uzbekistan off the dollar headline while the international rail is the admin default', function (): void {
    countryPricedPage();
    config(['edugames.payments.defaults.provider' => LemonSqueezyTestSupport::PROVIDER_CODE]);
    countryPricedWholeLadderInUsd();

    $content = countryPricedPricingPage($this, 'uz', '213.230.64.1')->getContent();

    expect($content)->toContain('96 000')
        ->and($content)->not->toContain('>11.99</span>')
        ->and($content)->toContain('11.99 USD · xalqaro karta')
        ->and(countryPricedCheckoutCurrency($this, '213.230.64.1'))->toBe('USD');
});

/**
 * UI-17: the badge was taken from the soum ladder and printed beside the dollar headline, so
 * the dollar card advertised 43 % on VIP where 39.99 against twelve times 4.99 is 33 %, and
 * 21 % on PREMIUM where 11.99 against three times 4.99 is 20 %. One purchase may never state
 * two different percentages, so each card's badge is computed over the figures it renders.
 */
it('computes the savings badge from the ladder the card renders', function (): void {
    countryPricedPage();
    countryPricedWholeLadderInUsd();

    $dollars = countryPricedPricingPage($this, 'en', '203.0.113.7')->getContent();
    $soum = countryPricedPricingPage($this, 'en', '213.230.64.1')->getContent();
    $badge = fn (int $percent): string => (string) __('pricing.savings_percent', ['percent' => $percent], 'en');

    expect($dollars)->toContain('>11.99</span>')
        ->and($dollars)->toContain('>39.99</span>')
        ->and($dollars)->toContain($badge(20))
        ->and($dollars)->toContain($badge(33))
        ->and($dollars)->not->toContain($badge(55))
        ->and($soum)->toContain('96 000')
        ->and($soum)->toContain($badge(33))
        ->and($soum)->toContain($badge(55))
        ->and($soum)->not->toContain($badge(20));
});

/**
 * And a dollar ladder that gives nothing away prints no badge at all, rather than inheriting
 * the soum ladder's.
 */
it('prints no savings badge on a dollar ladder that gives no discount', function (): void {
    countryPricedPage();
    LemonSqueezyTestSupport::moveToUsdStore('plus', 499, 'variant-usd-plus');
    LemonSqueezyTestSupport::moveToUsdStore('premium', 1497, 'variant-usd-premium');
    LemonSqueezyTestSupport::moveToUsdStore('vip', 5988, 'variant-usd-vip');

    $content = countryPricedPricingPage($this, 'en', '203.0.113.7')->getContent();

    expect($content)->toContain('>14.97</span>')
        ->and($content)->toContain('>59.88</span>')
        ->and($content)->not->toContain('% discount');
});

/**
 * SEC-29: the rail a buyer chose on an earlier attempt outranks the country answer at the
 * checkout, and `CheckoutController::store()` writes it after any ordinary submit. While the
 * page read only the country, that buyer was shown `11.99 USD` as the page's only amount and
 * then quoted 96 000 UZS on the Paynet they had already used. No admin error is needed.
 */
it('keeps the page on the remembered rail currency the checkout will quote', function (string $remembered, string $expectedPage, string $absentFromPage, string $expectedCurrency): void {
    countryPricedPage();
    countryPricedWholeLadderInUsd();

    $session = ['billing.selected_provider_code' => $remembered];
    $content = countryPricedPricingPage($this, 'uz', '203.0.113.7', $session)->getContent();

    expect($content)->toContain($expectedPage)
        ->and($content)->not->toContain($absentFromPage)
        ->and(countryPricedCheckoutCurrency($this, '203.0.113.7', $session))->toBe($expectedCurrency);
})->with([
    'a remembered Paynet keeps the soum card' => ['paynet', '96 000', '>11.99</span>', 'UZS'],
    'a remembered Click keeps the soum card' => ['click', '96 000', '>11.99</span>', 'UZS'],
    'a remembered international rail keeps the dollar card' => ['lemon_squeezy', '>11.99</span>', '96 000', 'USD'],
    'a rail that is no longer open falls back to the first open one, on both surfaces' => ['global_pay', '96 000', '>11.99</span>', 'UZS'],
]);

/**
 * SEC-34: the both-figures card prints a soum headline beside the dollars the pre-selected rail
 * will charge, and the soum ladder's 43 % is not the dollar ladder's 33 %. One card may not
 * state a percentage the buyer's own rail does not give, so the badge is dropped rather than
 * recomputed under a soum headline. The switch-off card is the reviewed O-244 rollback baseline
 * and keeps its badge: that page never resolves a rail, by the case above it.
 */
it('prints no savings percentage on the both-figures card while the pre-selected rail charges dollars', function (): void {
    countryPricedPage();
    countryPricedWholeLadderInUsd();
    $badge = (string) __('pricing.savings_percent', ['percent' => 55], 'en');

    config(['edugames.payments.defaults.provider' => LemonSqueezyTestSupport::PROVIDER_CODE]);
    $foreignRail = countryPricedPricingPage($this, 'en', '213.230.64.1')->getContent();

    config(['edugames.payments.defaults.provider' => 'paynet']);
    $soumRail = countryPricedPricingPage($this, 'en', '213.230.64.1')->getContent();

    countryPricedPage(false);
    $switchOff = countryPricedPricingPage($this, 'en', '203.0.113.7')->getContent();

    expect($foreignRail)->toContain('96 000')
        ->and($foreignRail)->toContain('39.99 USD · international card')
        ->and($foreignRail)->not->toContain('% discount')
        ->and($soumRail)->toContain('96 000')
        ->and($soumRail)->toContain($badge)
        ->and($soumRail)->not->toContain('39.99 USD · international card')
        ->and($switchOff)->toContain('39.99 USD · international card')
        ->and($switchOff)->toContain($badge);
});

/**
 * SEC-30: with the switch off — today's default — the card still prints the international
 * rail's own line, so a rail an operator has closed must contribute no figure to it. The
 * switch-on leg above asserts only the headline, which a closed rail reaches by another route.
 */
it('prints no international line for a closed rail while the switch is off', function (): void {
    countryPricedPage(false);
    countryPricedWholeLadderInUsd();
    PaymentProvider::query()->where('code', LemonSqueezyTestSupport::PROVIDER_CODE)->update(['is_active' => false]);

    $content = countryPricedPricingPage($this, 'uz', '203.0.113.7')->getContent();

    expect($content)->toContain('96 000')
        ->and($content)->not->toContain('USD · ')
        ->and($content)->not->toContain('11.99 USD')
        ->and($content)->not->toContain('>11.99</span>');
});
