<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PlanPriceCampaign;
use App\Models\PlanPriceCampaignHold;
use App\Models\PromoCode;
use App\Models\User;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    publishLegalArchive();
    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.recurring_user_ids' => '',
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_id' => 'merchant',
        'edugames.payments.click.merchant_user_id' => 'merchant-user',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.allowed_ips' => [],
        'edugames.payments.click.checkout_url' => 'https://my.click.uz/services/pay',
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
    ]);
    activeLocalPaymentProviders();
    Queue::fake();
    Http::preventStrayRequests();
    Http::fake([
        '*card_token/request' => fn () => Http::response(['error_code' => 0, 'card_token' => (string) Str::uuid(), 'phone_number' => '+9989******12']),
        '*card_token/payment' => fn () => Http::response(['error_code' => 0, 'payment_id' => random_int(1000, 99999), 'payment_status' => 2]),
        '*' => Http::response(['error_code' => 0]),
    ]);
    $this->travelTo(now()->startOfDay()->addHours(14)->addMinutes(57));
    $this->buyer = User::factory()->create(['email_verified_at' => now(), 'username' => 'phone_buyer']);
});

function phonePendingCard(User $user): PaymentMethod
{
    return PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'PHONE-TOKEN',
        'card_number_masked' => '860000******0000',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_PENDING,
    ]);
}

function phoneConfirm(PaymentMethod $card, int $amountMinor, string $promo = ''): TestResponse
{
    return test()->postJson('/uz/checkout/card/verify', [
        'method_id' => $card->getKey(),
        'sms_code' => '12345',
        'plan_code' => 'vip',
        'promo_code' => $promo,
        'expected_amount_minor' => $amountMinor,
    ]);
}

function phonePrice(string $promo = ''): array
{
    return test()->postJson($promo === '' ? '/uz/checkout/hold' : '/uz/checkout/promo', array_filter([
        'plan_code' => 'vip',
        'payment_method' => 'click_card',
        'promo_code' => $promo,
    ]))->assertOk()->json();
}

function phoneClick(PaymentIntent $order, int $action, array $extra = []): TestResponse
{
    $payload = [
        'click_trans_id' => 7001,
        'service_id' => '12345',
        'click_paydoc_id' => 7002,
        'merchant_trans_id' => 'phone_buyer',
        'amount' => Money::major((int) $order->amount_minor),
        'action' => $action,
        'error' => 0,
        'sign_time' => (string) now()->timestamp,
        ...$extra,
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'secret-key', $action === 1);

    return test()->postJson('/payments/click/webhook', $payload);
}

function phoneClickOrder(string $plan): PaymentIntent
{
    $response = test()->postJson('/uz/checkout', ['plan_code' => $plan, 'payment_method' => 'click'])->assertOk();

    return PaymentIntent::query()->where('public_id', $response->json('intent.id'))->sole();
}

function phonePaidOrder(): Payment
{
    $order = phoneClickOrder('premium');
    $prepared = phoneClick($order, 0)->assertJsonPath('error', 0);
    phoneClick($order, 1, ['merchant_prepare_id' => $prepared->json('merchant_prepare_id')])->assertJsonPath('error', 0);

    return $order->payment()->sole();
}

function phonePremiumOwner(): void
{
    phonePaidOrder();
    test()->travel(5)->days();
}

function phonePromo(): void
{
    PromoCode::query()->create([
        'code' => 'PHONE30',
        'type' => 'percent',
        'value_minor' => 3000,
        'currency' => 'UZS',
        'is_active' => true,
        'per_user_limit' => 1,
    ]);
}

function phoneCampaign(): void
{
    PlanPriceCampaign::query()->create([
        'plan_id' => Plan::query()->where('code', 'vip')->value('id'),
        'name' => 'Phone',
        'amount_minor' => 7_000_000,
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addDay(),
        'hold_minutes' => 10,
        'is_active' => true,
    ]);
}

function phoneCharges(): array
{
    return Http::recorded(fn ($request): bool => str_contains($request->url(), 'card_token/payment'))
        ->map(fn (array $pair): int => Money::toMinor($pair[0]['amount']))
        ->values()
        ->all();
}

it('charges the amount of the fresh quote once after the shown amount was refused', function (string $case): void {
    $this->actingAs($this->buyer);
    $promo = '';

    if (str_starts_with($case, 'hour')) {
        phonePremiumOwner();
    }

    if ($case === 'hour passes with an applied promo') {
        phonePromo();
        $promo = 'PHONE30';
    }

    if ($case === 'discount ends') {
        phoneCampaign();
    }

    $card = phonePendingCard($this->buyer);
    $shown = phonePrice($promo)['amount_after_minor'];

    if ($case === 'promo typed but not checked') {
        phonePromo();
        $promo = 'PHONE30';
    } else {
        $this->travel($case === 'discount ends' ? 11 : 4)->minutes();
    }

    phoneConfirm($card, $shown, $promo)->assertStatus(422)->assertJsonStructure(['errors' => ['amount']]);
    expect(phoneCharges())->toBe([]);

    $fresh = phonePrice($promo)['amount_after_minor'];
    expect($fresh)->not->toBe($shown);

    phoneConfirm($card, $fresh, $promo)->assertOk()->assertJsonPath('status', 'paid');

    expect(phoneCharges())->toBe([$fresh])
        ->and((int) Payment::query()->where('user_id', $this->buyer->getKey())->latest('id')->value('amount_minor'))->toBe($fresh)
        ->and(Http::recorded(fn ($request): bool => str_contains($request->url(), 'card_token/verify')))->toHaveCount(1);
})->with([
    'hour passes for an upgrade buyer',
    'hour passes with an applied promo',
    'promo typed but not checked',
    'discount ends',
]);

it('names an order the provider is charging and still takes a new one', function (): void {
    $this->actingAs($this->buyer);
    $order = phoneClickOrder('premium');
    $link = '/uz/payments/return/click?intent='.$order->public_id;

    $this->get('/uz/checkout/panel')->assertOk()->assertDontSee($link, false)->assertDontSee('Holatini ko', false);

    phoneClick($order, 0)->assertJsonPath('error', 0);

    $panel = $this->get('/uz/checkout/panel')->assertOk()
        ->assertSee($link, false)
        ->assertSee('pending: null', false)
        ->assertSee('To\'lov tekshirilmoqda')
        ->assertSee('qayta to\'lamang');
    expect($panel->viewData('openCharge')['summary'])->toContain('Click')->toContain("so'm");
    $this->get('/ru/checkout/panel')->assertOk()->assertSee('не платите снова', false);
    $this->get($link)->assertOk()->assertViewHas('state', 'pending');

    $next = phoneClickOrder('premium');
    expect($next->public_id)->not->toBe($order->public_id)->and($next->status)->toBe('pending');
});

it('names a saved-card charge without an answer', function (): void {
    $card = phonePendingCard($this->buyer);
    $provider = PaymentProvider::query()->where('code', 'click_card')->sole();
    $order = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $this->buyer->getKey(),
        'plan_id' => Plan::query()->where('code', 'vip')->value('id'),
        'provider_id' => $provider->getKey(),
        'payment_method_id' => $card->getKey(),
        'amount_minor' => 25_900_000,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => ['charge_attempted_at' => now()->toIso8601String()],
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs($this->buyer)->get('/uz/checkout/panel')->assertOk()
        ->assertSee('/uz/payments/return/click_card?intent='.$order->public_id, false);
});

it('stays silent about a charge that is not an open one of this buyer', function (string $case): void {
    $this->actingAs($this->buyer);
    $order = phoneClickOrder('premium');
    $prepared = phoneClick($order, 0)->assertJsonPath('error', 0);
    $payment = $order->payment()->sole();
    $charge = $payment->transactions()->where('type', 'charge')->sole();
    expect($this->get('/uz/checkout/panel')->viewData('openCharge'))->not->toBeNull();

    if ($case === 'old') {
        $this->travel(25)->hours();
    }

    if ($case === 'paid') {
        phoneClick($order, 1, ['merchant_prepare_id' => $prepared->json('merchant_prepare_id')])->assertJsonPath('error', 0);
        expect($payment->fresh()->status)->toBe(PaymentStatus::Paid);
    }

    if ($case === 'refunded') {
        $payment->forceFill(['status' => 'refunded'])->save();
    }

    if ($case === 'of an organization') {
        $order->forceFill(['organization_subscription_id' => 1])->save();
    }

    if ($case === 'of another account') {
        $this->actingAs(User::factory()->create(['email_verified_at' => now()]));
    }

    if ($case !== 'old') {
        $charge->fresh()->forceFill(['status' => 'prepared'])->save();
    }

    expect($charge->fresh()->status)->toBe('prepared')
        ->and($this->get('/uz/checkout/panel')->assertOk()->viewData('openCharge'))->toBeNull();
})->with(['old', 'paid', 'refunded', 'of an organization', 'of another account']);

function phoneSecuredWrites(): array
{
    return [
        'orders' => PaymentIntent::query()->count(),
        'payments' => Payment::query()->count(),
        'cards' => PaymentMethod::query()->orderBy('id')->pluck('status', 'id')->all(),
        'holds' => PlanPriceCampaignHold::query()->count(),
        'consents' => DB::table('user_consents')->count(),
        'audits' => DB::table('user_audit_logs')->count(),
        'provider' => Http::recorded()->count(),
    ];
}

function phoneMarker(string $locale = 'uz'): string
{
    preg_match("/accountMarker: '([^']+)'/", test()->get("/{$locale}/checkout/panel?plan=vip")->assertOk()->getContent(), $found);

    return $found[1] ?? '';
}

dataset('paid steps', [
    'price' => ['checkout/hold', fn (): array => ['plan_code' => 'vip', 'payment_method' => 'click_card']],
    'price again' => ['checkout/hold/restart', fn (): array => ['plan_code' => 'vip', 'payment_method' => 'click_card']],
    'promo' => ['checkout/promo', fn (): array => ['plan_code' => 'vip', 'payment_method' => 'click_card']],
    'order' => ['checkout', fn (): array => ['plan_code' => 'vip', 'payment_method' => 'click']],
    'card' => ['checkout/card/request', fn (): array => ['card_number' => '8600 0000 0000 0000', 'expire_date' => '12/30']],
    'confirmation' => ['checkout/card/verify', fn (User $user): array => ['method_id' => phonePendingCard($user)->getKey(), 'sms_code' => '12345', 'plan_code' => 'vip']],
    'continue' => ['checkout/resume', fn (): array => ['intent' => phoneClickOrder('vip')->public_id]],
]);

it('refuses a payment step of a window that belongs to another account and writes nothing', function (string $path, Closure $body): void {
    phoneCampaign();
    $this->actingAs($this->buyer);
    $marker = phoneMarker();
    $next = User::factory()->create(['email_verified_at' => now(), 'username' => 'next_buyer']);
    $this->actingAs($next);
    $payload = $body($next);
    $before = phoneSecuredWrites();

    foreach ([$marker, 'forged', ['x'], 0] as $wrong) {
        $this->postJson("/ru/{$path}", [...$payload, 'account_marker' => $wrong])
            ->assertStatus(409)
            ->assertJsonPath('code', 'checkout_account_changed')
            ->assertJsonPath('message', 'Вы вошли в другой аккаунт. Обновите окно.');
    }

    expect(phoneSecuredWrites())->toBe($before);

    $this->postJson("/ru/{$path}", [...$payload, 'account_marker' => phoneMarker('ru')])->assertOk();
})->with('paid steps');

it('takes a payment step of a window opened before the marker existed', function (string $path, Closure $body): void {
    $this->actingAs($this->buyer);

    $this->postJson("/uz/{$path}", $body($this->buyer))->assertOk();
})->with('paid steps');

it('gives each account a marker that says nothing about it', function (): void {
    $this->actingAs($this->buyer);
    $marker = phoneMarker();
    $id = (string) $this->buyer->getKey();

    expect($marker)->toMatch('/^[0-9a-f]{64}$/')
        ->and(phoneMarker('de'))->toBe($marker)
        ->and([hash('sha256', $id), hash('sha256', 'checkout-account|'.$id)])->not->toContain($marker);

    $this->actingAs(User::factory()->create(['email_verified_at' => now()]));
    expect(phoneMarker())->toMatch('/^[0-9a-f]{64}$/')->not->toBe($marker);
});

it('hands the panel the time of the server', function (): void {
    $this->travelTo(now()->addDays(3));

    $this->actingAs($this->buyer)->get('/uz/checkout/panel?plan=vip')->assertOk()
        ->assertSee('serverTime: '.now()->getTimestampMs().',', false);
});

it('hands the panel a sign-in address and words in the language of the page', function (string $locale, string $sentence): void {
    $html = $this->actingAs($this->buyer)->get("/{$locale}/checkout/panel?plan=vip")->assertOk()->getContent();

    expect($html)->toContain("signInUrl: '".str_replace('/', '\\/', route('checkout.index', ['locale' => $locale]))."'")
        ->and($html)->toContain($sentence);

    auth()->logout();
    $this->postJson("/{$locale}/checkout/card/verify", [])->assertStatus(401);
    $this->get("/{$locale}/checkout/panel", ['Accept' => '*/*', 'X-Requested-With' => 'XMLHttpRequest'])->assertStatus(401);
})->with([
    ['uz', 'Hisobingizdan chiqib qolgansiz.'],
    ['ru', 'Вы вышли из аккаунта.'],
    ['de', 'Sie wurden abgemeldet.'],
]);

it('refuses a dead token before a card is charged and takes the fresh one once', function (): void {
    $this->actingAs($this->buyer);
    $card = phonePendingCard($this->buyer);
    $price = phonePrice()['amount_after_minor'];
    $body = [
        'method_id' => $card->getKey(),
        'sms_code' => '12345',
        'plan_code' => 'vip',
        'promo_code' => '',
        'expected_amount_minor' => $price,
    ];
    $this->app['env'] = 'local';

    $this->withHeader('X-CSRF-TOKEN', 'dead')->postJson('/uz/checkout/card/verify', $body)->assertStatus(419);
    expect(phoneCharges())->toBe([])->and($card->fresh()->status)->toBe(PaymentMethod::STATUS_PENDING);

    $token = $this->getJson('/session-token')->assertOk()->json('token');
    $this->withHeader('X-CSRF-TOKEN', $token)->postJson('/uz/checkout/card/verify', $body)->assertOk();
    expect(phoneCharges())->toBe([$price]);
});

it('opens the retry of a refused order on the plan of that order', function (string $status): void {
    $this->actingAs($this->buyer);
    $order = phoneClickOrder('plus');
    $order->forceFill(['status' => $status])->save();
    $order->payment->forceFill(['status' => $status])->save();
    session()->flush();
    $this->actingAs($this->buyer);

    $html = $this->get('/uz/payments/return/click?intent='.$order->public_id)->assertOk()->getContent();
    preg_match('/x-on:click="(\$dispatch\(\'checkout:open\'[^"]*)"/', $html, $matches);

    expect(json_decode(json_decode('"'.preg_replace("/^.*JSON\.parse\('(.*)'\).*$/", '$1', html_entity_decode($matches[1] ?? '', ENT_QUOTES)).'"') ?? '', true))
        ->toBe(['plan' => 'plus']);
})->with(['failed', 'cancelled']);

it('tells an expired card apart from a date that cannot be read', function (string $locale, string $date, string $sentence): void {
    $this->actingAs($this->buyer)
        ->postJson("/{$locale}/checkout/card/request", ['card_number' => '8600 0000 0000 0000', 'expire_date' => $date])
        ->assertStatus(422)
        ->assertJsonPath('errors.expire_date.0.message', $sentence);

    Http::assertNothingSent();
})->with([
    ['uz', '01/20', 'Kartaning muddati tugagan. Sanani tekshiring yoki boshqa karta kiriting.'],
    ['ru', '01/20', 'Срок действия карты истёк. Проверьте дату или введите другую карту.'],
    ['uz', '13/30', "Amal qilish muddatini MM/YY ko'rinishida kiriting."],
]);

it('names a payment made an hour ago and still takes a new order', function (string $locale, string $title, string $line, string $next): void {
    $this->travelTo('2026-12-25 14:05:00');
    $this->actingAs($this->buyer);
    phonePaidOrder();
    $this->travel(1)->hours();

    DB::enableQueryLog();
    $panel = $this->get("/{$locale}/checkout/panel?plan=vip")->assertOk();
    $reads = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'plan_name'));
    DB::disableQueryLog();

    $text = preg_replace('/[ \\n]+/', ' ', html_entity_decode(strip_tags($panel->getContent()), ENT_QUOTES));
    expect($text)->toContain($title.' '.$line.' '.$next)
        ->and($panel->getContent())->toContain('href="/'.$locale.'/payments" class="checkout-ghost-button"')
        ->and($reads)->toHaveCount(1);

    $this->postJson("/{$locale}/checkout", ['plan_code' => 'vip', 'payment_method' => 'click'])->assertOk();
    expect(PaymentIntent::query()->where('status', 'pending')->count())->toBe(1);
})->with([
    ['uz', "Oxirgi to'lovingiz qabul qilindi", "PREMIUM · 96\u{A0}000\u{A0}so'm · 25-dekabr 2026, 14:05", "Bu oynada yangi to'lov qilasiz."],
    ['ru', 'Ваш последний платёж принят', "PREMIUM · 96\u{A0}000\u{A0}сум · 25 декабря 2026, 14:05", 'В этом окне вы делаете новый платёж.'],
    ['de', 'Ihre letzte Zahlung ist eingegangen', "PREMIUM · 96\u{A0}000\u{A0}UZS · 25. Dezember 2026, 14:05", 'In diesem Fenster zahlen Sie erneut.'],
]);

it('does not name a payment that is no fresh payment of this person', function (string $case): void {
    $this->actingAs($this->buyer);
    $payment = phonePaidOrder();
    expect($this->get('/uz/checkout/panel')->viewData('lastPayment'))->not->toBeNull();

    match ($case) {
        'day old' => $this->travel(25)->hours(),
        'refunded' => $payment->forceFill(['status' => 'refunded', 'refunded_at' => now()])->save(),
        'given for free' => $payment->forceFill(['is_synthetic' => true])->save(),
        'of an organization' => $payment->forceFill([
            'organization_subscription_id' => OrganizationTestSupport::licence(OrganizationTestSupport::organization($this->buyer))->getKey(),
        ])->save(),
        'of another person' => $this->actingAs(User::factory()->create(['email_verified_at' => now()])),
    };

    expect($this->get('/uz/checkout/panel')->assertOk()->viewData('lastPayment'))->toBeNull();
})->with(['day old', 'refunded', 'given for free', 'of an organization', 'of another person']);

it('leaves the place to an unfinished order and to a charge in progress', function (): void {
    $this->actingAs($this->buyer);
    phonePaidOrder();
    $this->travel(5)->minutes();
    $order = phoneClickOrder('vip');

    $unfinished = $this->get('/uz/checkout/panel')->assertOk()->assertDontSee('Oxirgi to', false);
    expect($unfinished->viewData('pendingPayment'))->not->toBeNull()->and($unfinished->viewData('lastPayment'))->toBeNull();

    phoneClick($order, 0, ['click_trans_id' => 7003])->assertJsonPath('error', 0);

    $charging = $this->get('/uz/checkout/panel')->assertOk()->assertDontSee('Oxirgi to', false);
    expect($charging->viewData('openCharge'))->not->toBeNull()->and($charging->viewData('lastPayment'))->toBeNull();
});

it('names the new amount of a refused order in the words of the screen', function (string $locale, string $amount): void {
    $this->actingAs($this->buyer)
        ->postJson("/{$locale}/checkout", ['plan_code' => 'vip', 'payment_method' => 'click', 'expected_amount_minor' => 100])
        ->assertStatus(422)
        ->assertJsonPath('errors.amount.0.message', __('billing.errors.amount_changed', ['amount' => $amount], $locale));
})->with([
    ['uz', "259\u{A0}000\u{A0}so'm"],
    ['ru', "259\u{A0}000\u{A0}сум"],
    ['de', "259\u{A0}000\u{A0}UZS"],
]);

it('refuses the window itself to an account other than the one its page was made for', function (): void {
    $this->actingAs($this->buyer);
    $marker = phoneMarker();
    $this->get('/uz/checkout/panel?'.http_build_query(['plan' => 'vip', 'account_marker' => $marker]))->assertOk();

    $next = User::factory()->create(['email_verified_at' => now(), 'username' => 'next_buyer']);
    $this->actingAs($next);
    session()->forget('billing.selected_plan_code');

    foreach ([$marker, 'forged', ['x']] as $wrong) {
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->get('/uz/checkout/panel?'.http_build_query(['plan' => 'vip', 'account_marker' => $wrong]))
            ->assertStatus(409)
            ->assertJsonPath('code', 'checkout_account_changed')
            ->assertSessionMissing('billing.selected_plan_code');
    }

    $this->get('/uz/checkout/panel?plan=vip')->assertOk();
});

it('names the account of the page in every window and keeps that page out of shared caches', function (string $page): void {
    $this->actingAs($this->buyer);
    $order = phoneClickOrder('vip');
    if ($page === 'dashboard') {
        $prepared = phoneClick($order, 0)->assertJsonPath('error', 0);
        phoneClick($order, 1, ['merchant_prepare_id' => $prepared->json('merchant_prepare_id')])->assertJsonPath('error', 0);
    }
    if ($page === 'result') {
        $order->forceFill(['status' => 'failed'])->save();
        $order->payment->forceFill(['status' => 'failed'])->save();
    }
    $url = $page === 'result' ? '/uz/payments/return/click?intent='.$order->public_id : '/uz/'.$page;
    $marker = phoneMarker();
    $answer = $this->get($url)->assertOk();
    $cache = (string) $answer->headers->get('Cache-Control');

    expect($marker)->not->toBe('')
        ->and($answer->getContent())->toContain("accountMarker: '{$marker}'")
        ->and($cache)->toContain('private')
        ->and($cache)->not->toContain('public')
        ->and($cache)->not->toContain('s-maxage')
        ->and($cache)->toMatch('/no-store|no-cache/');
})->with(['pricing', 'payments', 'dashboard', 'result']);

it('gives a visitor without an account no marker and no window', function (): void {
    $this->get('/uz/pricing')->assertOk()->assertDontSee('accountMarker', false)->assertDontSee('checkout-dialog-body', false);
});
