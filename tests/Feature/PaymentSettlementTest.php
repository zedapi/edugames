<?php

use App\Enums\PaymentStatus;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Services\Billing\AdminPaymentAnalyticsService;
use App\Services\Billing\PaymentSettlementCalculator;
use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Services\Billing\WithdrawalManagementService;
use App\Support\DateLocale;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();
});

function settlementPayment(string $providerCode, int $amountMinor, string $status = 'paid'): Payment
{
    $provider = PaymentProvider::query()->firstOrCreate(
        ['code' => $providerCode],
        ['name' => $providerCode, 'is_active' => false],
    );

    return Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => User::factory()->create()->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => 'UZS',
        'status' => $status,
        'is_synthetic' => false,
    ]);
}

function lemonPolishOrderAttributes(): array
{
    return [
        'currency' => 'UZS',
        'currency_rate' => '0.00008403',
        'tax_name' => 'VAT',
        'tax_rate' => 23,
        'tax_inclusive' => true,
        'subtotal' => 4795906,
        'tax' => 892538,
        'total' => 4795906,
        'subtotal_usd' => 403,
        'tax_usd' => 75,
        'total_usd' => 403,
    ];
}

it('splits the live tax-inclusive Lemon Squeezy order into VAT, fees and net', function (): void {
    $settled = app(PaymentSettlementCalculator::class)->settle('lemon_squeezy', 4800000, [
        'data' => ['attributes' => lemonPolishOrderAttributes()],
    ]);

    expect($settled['gross_minor'])->toBe(4795906)
        ->and($settled['tax_minor'])->toBe(892538)
        ->and($settled['settlement']['platform_fee_usd_cents'])->toBe(78)
        ->and($settled['settlement']['payout_fee_usd_cents'])->toBe(3)
        ->and($settled['fee_minor'])->toBe(928240 + 35702)
        ->and($settled['net_minor'])->toBe(4795906 - 892538 - 928240 - 35702)
        ->and($settled['settlement']['source'])->toBe(PaymentSettlementCalculator::SOURCE_PROVIDER_FIGURES);
});

it('applies the owner contract rate per provider', function (string $code, int $amountMinor, int $feeMinor): void {
    $settled = app(PaymentSettlementCalculator::class)->settle($code, $amountMinor);

    expect($settled['gross_minor'])->toBe($amountMinor)
        ->and($settled['tax_minor'])->toBe(0)
        ->and($settled['fee_minor'])->toBe($feeMinor)
        ->and($settled['net_minor'])->toBe($amountMinor - $feeMinor)
        ->and($settled['settlement']['source'])->toBe(PaymentSettlementCalculator::SOURCE_CONTRACT_RATE);
})->with([
    'click 2.5%' => ['click', 2900000, 72500],
    'click card 2.5%' => ['click_card', 6900000, 172500],
    'paynet 1%' => ['paynet', 2900000, 29000],
    'global pay 7.5%' => ['global_pay', 8900000, 667500],
    'admin grant 1%' => ['admin_grant', 2900000, 29000],
]);

it('records a provider without a known rate at no fee and says so', function (): void {
    $settled = app(PaymentSettlementCalculator::class)->settle('import_card', 2900000);

    expect($settled['fee_minor'])->toBe(0)
        ->and($settled['net_minor'])->toBe(2900000)
        ->and($settled['settlement']['source'])->toBe(PaymentSettlementCalculator::SOURCE_RATE_UNKNOWN);
});

it('leaves a Lemon Squeezy charge without provider figures out of the net', function (): void {
    $payment = settlementPayment('lemon_squeezy', 4800000);

    expect($payment->fresh()->net_minor)->toBeNull()
        ->and($payment->fresh()->settlement['source'])->toBe(PaymentSettlementCalculator::SOURCE_MISSING_PROVIDER_FIGURES)
        ->and(app(WithdrawalManagementService::class)->availableBalance())->toBe(0);
});

it('settles a payment written straight to paid at its provider rate', function (): void {
    $payment = settlementPayment('click', 2900000);

    expect($payment->fresh()->fee_minor)->toBe(72500)
        ->and($payment->fresh()->net_minor)->toBe(2827500)
        ->and(app(WithdrawalManagementService::class)->availableBalance())->toBe(2827500);
});

it('stores the Lemon Squeezy settlement from the paid order webhook', function (): void {
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $total = (int) $intent->amount_minor;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'currency_rate' => '0.00008403',
        'tax_inclusive' => true,
        'tax' => 0,
        'total' => $total,
        'total_usd' => 403,
        'tax_usd' => 0,
    ]))->assertOk()->assertJsonPath('result', 'activated');

    $payment = $intent->fresh()->payment;
    $expected = app(PaymentSettlementCalculator::class)->settle('lemon_squeezy', $total, [
        'data' => ['attributes' => ['currency_rate' => '0.00008403', 'tax' => 0, 'total' => $total, 'total_usd' => 403, 'tax_usd' => 0]],
    ]);

    expect($payment->settlement['source'])->toBe(PaymentSettlementCalculator::SOURCE_PROVIDER_FIGURES)
        ->and($payment->fee_minor)->toBe($expected['fee_minor'])
        ->and($payment->net_minor)->toBe($expected['net_minor'])
        ->and($payment->net_minor)->toBeLessThan($total);
});

it('takes the refunded share of the charge net of VAT out of the balance', function (): void {
    $full = settlementPayment('paynet', 1000000);
    $full->forceFill(['status' => PaymentStatus::Refunded])->save();

    $partial = settlementPayment('paynet', 2000000);
    PaymentTransaction::query()->create([
        'payment_id' => $partial->getKey(),
        'provider_id' => $partial->provider_id,
        'type' => 'refund',
        'idempotency_key' => 'settlement-partial-1',
        'status' => RefundGatewayResult::REFUNDED,
        'amount_minor' => 500000,
    ]);

    expect(app(WithdrawalManagementService::class)->availableBalance())
        ->toBe((990000 - 1000000) + (1980000 - 500000));
});

it('backfills only when asked and reads the Lemon Squeezy figures the intent kept', function (): void {
    $click = settlementPayment('click', 2900000);
    $lemon = settlementPayment('lemon_squeezy', 4800000);
    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $lemon->user_id,
        'plan_id' => $lemon->plan_id,
        'provider_id' => $lemon->provider_id,
        'amount_minor' => 4800000,
        'currency' => 'UZS',
        'status' => 'paid',
        'metadata' => ['provider_payload' => ['data' => ['attributes' => lemonPolishOrderAttributes()]]],
    ]);
    $lemon->forceFill(['payment_intent_id' => $intent->getKey()])->saveQuietly();
    Payment::query()->whereKey([$click->getKey(), $lemon->getKey()])->update([
        'gross_minor' => null, 'tax_minor' => null, 'fee_minor' => null, 'net_minor' => null, 'settlement' => null,
    ]);

    $this->artisan('billing:backfill-settlement')->assertSuccessful();

    expect($click->fresh()->settlement)->toBeNull();

    $this->artisan('billing:backfill-settlement', ['--apply' => true])->assertSuccessful();

    expect($click->fresh()->net_minor)->toBe(2827500)
        ->and($lemon->fresh()->tax_minor)->toBe(892538)
        ->and($lemon->fresh()->net_minor)->toBe(4795906 - 892538 - 928240 - 35702);
});

it('charges a refunded VAT-inclusive Lemon Squeezy order its fee, not its VAT', function (): void {
    settlementPayment('click', 10000000);
    $lemon = settlementPayment('lemon_squeezy', 4800000);
    $settled = app(PaymentSettlementCalculator::class)->settle('lemon_squeezy', 4800000, [
        'data' => ['attributes' => lemonPolishOrderAttributes()],
    ]);
    $lemon->forceFill($settled + ['status' => PaymentStatus::Refunded])->save();

    expect(app(WithdrawalManagementService::class)->availableBalance())
        ->toBe(9750000 + $settled['net_minor'] - (4795906 - 892538));
});

it('leaves a rail without a configured rate out of the net', function (string $code, ?int $netMinor, string $source): void {
    $payment = settlementPayment($code, 2900000);

    expect($payment->fresh()->net_minor)->toBe($netMinor)
        ->and($payment->fresh()->settlement['source'])->toBe($source);
})->with([
    'legacy cash' => ['import_cash', 2900000, PaymentSettlementCalculator::SOURCE_RATE_UNKNOWN],
    'legacy payme' => ['import_payme', null, PaymentSettlementCalculator::SOURCE_NO_RATE],
    'a new rail' => ['stripe', null, PaymentSettlementCalculator::SOURCE_NO_RATE],
]);

it('settles a Lemon Squeezy row saved without a payload from the figures its intent kept', function (): void {
    $provider = PaymentProvider::query()->firstOrCreate(['code' => 'lemon_squeezy'], ['name' => 'Lemon Squeezy', 'is_active' => false]);
    $user = User::factory()->create();
    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 4800000,
        'currency' => 'UZS',
        'status' => 'paid',
        'metadata' => ['provider_payload' => ['data' => ['attributes' => lemonPolishOrderAttributes()]]],
    ]);

    $payment = Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $intent->plan_id,
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 4800000,
        'currency' => 'UZS',
        'status' => 'paid',
        'is_synthetic' => false,
    ]);

    expect($payment->fresh()->tax_minor)->toBe(892538)
        ->and($payment->fresh()->net_minor)->toBe(4795906 - 892538 - 928240 - 35702);
});

it('repairs a row the backfill finds without provider figures once the intent has them', function (): void {
    $lemon = settlementPayment('lemon_squeezy', 4800000);

    expect($lemon->fresh()->settlement['source'])->toBe(PaymentSettlementCalculator::SOURCE_MISSING_PROVIDER_FIGURES);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $lemon->user_id,
        'plan_id' => $lemon->plan_id,
        'provider_id' => $lemon->provider_id,
        'amount_minor' => 4800000,
        'currency' => 'UZS',
        'status' => 'paid',
        'metadata' => ['provider_payload' => ['data' => ['attributes' => lemonPolishOrderAttributes()]]],
    ]);
    $lemon->forceFill(['payment_intent_id' => $intent->getKey()])->saveQuietly();

    $this->artisan('billing:backfill-settlement', ['--apply' => true])->assertSuccessful();

    expect($lemon->fresh()->net_minor)->toBe(4795906 - 892538 - 928240 - 35702);
});

it('takes nothing out of the balance for a refunded row that never had a net', function (): void {
    settlementPayment('click', 10000000);
    settlementPayment('lemon_squeezy', 4800000, 'refunded');

    expect(app(WithdrawalManagementService::class)->availableBalance())->toBe(9750000);
});

it('adds up the payments overview: paid by customers less fees, VAT and the uncalculated part is net', function (): void {
    $click = settlementPayment('click', 2900000);
    PaymentTransaction::query()->create([
        'payment_id' => $click->getKey(),
        'provider_id' => $click->provider_id,
        'type' => 'refund',
        'idempotency_key' => 'settlement-overview-partial',
        'status' => RefundGatewayResult::REFUNDED,
        'amount_minor' => 1000000,
    ]);
    settlementPayment('import_payme', 594000);
    $lemon = settlementPayment('lemon_squeezy', 4800000);
    $lemon->forceFill(app(PaymentSettlementCalculator::class)->settle('lemon_squeezy', 4800000, [
        'data' => ['attributes' => lemonPolishOrderAttributes()],
    ]))->save();

    $analytics = app(AdminPaymentAnalyticsService::class);
    $overview = $analytics->overview(Payment::query(), 'UZS');
    $minor = fn (int|float $major): int => (int) round($major * 100);

    expect($minor($overview['paid_amount']))->toBe(1900000 + 594000 + 4795906)
        ->and($minor($overview['net_amount']))->toBe(2827500 - 1000000 + 25000 + 4795906 - 892538 - 928240 - 35702)
        ->and($minor($overview['unsettled_amount']))->toBe(594000)
        ->and($minor($overview['paid_amount']) - $minor($overview['fee_amount']) - $minor($overview['tax_amount']) - $minor($overview['unsettled_amount']))
        ->toBe($minor($overview['net_amount']));

    $payme = $analytics->providers(Payment::query(), 'UZS')->firstWhere('code', 'import_payme');

    expect($minor($payme['net_amount']))->toBe(0)
        ->and($minor($payme['unsettled_amount']))->toBe(594000);
});

it('writes why a payment has no net in the payments table cell itself', function (): void {
    $admin = User::factory()->admin()->create();
    settlementPayment('import_payme', 594000);

    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListPayments::class)
        ->assertSee(__('admin.payments.settlement_short'));
});

it('shows the net a refund left in the payments table', function (): void {
    $click = settlementPayment('click', 2900000);
    PaymentTransaction::query()->create([
        'payment_id' => $click->getKey(),
        'provider_id' => $click->provider_id,
        'type' => 'refund',
        'idempotency_key' => 'settlement-table-partial',
        'status' => RefundGatewayResult::REFUNDED,
        'amount_minor' => 2000000,
    ]);
    $refunded = settlementPayment('click', 2900000);
    $refunded->forceFill(['status' => PaymentStatus::Refunded])->save();

    expect($click->fresh()->netRetainedMinor())->toBe(827500 + 50000)
        ->and($refunded->fresh()->netRetainedMinor())->toBe(-72500)
        ->and(settlementPayment('import_payme', 594000)->fresh()->netRetainedMinor())->toBeNull();
});

function clickRefund(Payment $payment, int $amountMinor, string $key): PaymentTransaction
{
    return PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $payment->provider_id,
        'type' => 'refund',
        'idempotency_key' => $key,
        'status' => RefundGatewayResult::REFUNDED,
        'amount_minor' => $amountMinor,
    ]);
}

it('gives back the Click fee on a refund within 72 hours and keeps it spent after', function (): void {
    settlementPayment('paynet', 10000000);

    $early = settlementPayment('click', 2900000);
    $early->forceFill(['status' => PaymentStatus::Refunded])->save();
    $earlyRefund = clickRefund($early, 2900000, 'click-early');

    $this->travel(73)->hours();
    $late = settlementPayment('click', 2900000);
    $this->travel(73)->hours();
    $late->forceFill(['status' => PaymentStatus::Refunded])->save();
    $lateRefund = clickRefund($late, 2900000, 'click-late');

    expect($earlyRefund->fresh()->fee_returned)->toBeTrue()
        ->and($lateRefund->fresh()->fee_returned)->toBeFalse()
        ->and($early->fresh()->netRetainedMinor())->toBe(0)
        ->and($late->fresh()->netRetainedMinor())->toBe(-72500)
        ->and(app(WithdrawalManagementService::class)->availableBalance())->toBe(9900000 + 0 - 72500);
});

it('gives back the matching share of the Click fee on an early partial refund', function (): void {
    $click = settlementPayment('click', 2900000);
    clickRefund($click, 1450000, 'click-early-half');

    $overview = app(AdminPaymentAnalyticsService::class)->overview(Payment::query(), 'UZS');

    expect($click->fresh()->netRetainedMinor())->toBe(2827500 - 1450000 + 36250)
        ->and((int) round($overview['net_amount'] * 100))->toBe(2827500 - 1450000 + 36250)
        ->and((int) round($overview['fee_amount'] * 100))->toBe(72500 - 36250)
        ->and(app(WithdrawalManagementService::class)->availableBalance())->toBe(2827500 - 1450000 + 36250);
});

it('never gives back a fee the provider rule does not return', function (): void {
    $paynet = settlementPayment('paynet', 2900000);
    $refund = clickRefund($paynet, 2900000, 'paynet-early');

    expect($refund->fresh()->fee_returned)->toBeFalse();
});

it('says the fee is unknown for a rail without a rate instead of showing zero', function (): void {
    settlementPayment('import_card', 2900000);
    $admin = User::factory()->admin()->create();

    $provider = app(AdminPaymentAnalyticsService::class)->providers(Payment::query(), 'UZS')->firstWhere('code', 'import_card');

    expect($provider['fee_unknown'])->toBeTrue();

    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListPayments::class)->assertSee(__('admin.payments.settlement_rate_unknown_short'));
});

it('labels the uz payment chart in Latin script', function (): void {
    app()->setLocale('uz');
    settlementPayment('click', 2900000);

    $labels = implode(' ', app(AdminPaymentAnalyticsService::class)->timeline(Payment::query(), '365d', 'UZS')['labels']);

    expect($labels)->not->toMatch('/\p{Cyrillic}/u')
        ->and(DateLocale::carbon('uz'))->toBe('uz_Latn');
});

it('keeps admin money on one line', function (): void {
    expect(app(AdminPaymentAnalyticsService::class)->formatMoney(18283008, 'UZS'))->toBe("18\u{00A0}283\u{00A0}008\u{00A0}UZS");
});

it('reads one paid-by-customers figure on the dashboard and the payments page', function (): void {
    $lemon = settlementPayment('lemon_squeezy', 4800000);
    $lemon->forceFill(app(PaymentSettlementCalculator::class)->settle('lemon_squeezy', 4800000, [
        'data' => ['attributes' => lemonPolishOrderAttributes()],
    ]))->save();
    $admin = User::factory()->admin()->create();

    $sales = app(AdminDashboardAnalyticsService::class)->sales($admin, 'UZS');
    $overview = app(AdminPaymentAnalyticsService::class)->overview(Payment::query(), 'UZS');

    expect($sales['total_amount_minor'])->toBe(4795906)
        ->and((int) round($overview['paid_amount'] * 100))->toBe(4795906);
});

it('measures the Click 72 hours to the moment the refund settles', function (): void {
    $click = settlementPayment('click', 2900000);

    $this->travel(60)->hours();
    $refund = PaymentTransaction::query()->create([
        'payment_id' => $click->getKey(),
        'provider_id' => $click->provider_id,
        'type' => 'refund',
        'idempotency_key' => 'click-held',
        'status' => RefundGatewayResult::PENDING_MANUAL_REVIEW,
        'amount_minor' => 2900000,
    ]);

    $this->travel(40)->hours();
    $refund->forceFill(['status' => RefundGatewayResult::REFUNDED])->save();

    $boundary = settlementPayment('click', 2900000);
    $this->travel(72)->hours();
    $onTime = clickRefund($boundary, 2900000, 'click-boundary');

    expect($refund->fresh()->fee_returned)->toBeFalse()
        ->and($onTime->fresh()->fee_returned)->toBeTrue();
});

it('shows the fee left after an early Click refund in the fee cell', function (): void {
    $click = settlementPayment('click', 2900000);
    clickRefund($click, 1450000, 'click-fee-cell');

    expect($click->fresh()->feeRetainedMinor())->toBe(72500 - 36250)
        ->and(settlementPayment('import_payme', 594000)->fresh()->feeRetainedMinor())->toBeNull();
});
