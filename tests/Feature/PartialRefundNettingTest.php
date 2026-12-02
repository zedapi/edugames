<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Services\Billing\AdminPaymentAnalyticsService;
use App\Services\Billing\AdminWithdrawalAnalyticsService;
use App\Services\Billing\SupportRefundRequestService;
use App\Services\Billing\WithdrawalManagementService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Billing\RefundRequestTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    config()->set('broadcasting.default', 'null');
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-08-20 09:00:00', 'Asia/Tashkent'));
});

/**
 * ARCH-09 (`2026-09-25-security-02.md` SEC-03): a part-refunded charge stays `paid` at its full
 * amount. Every reader of the money the platform kept nets the settled part out: the withdrawal
 * balance, the admin revenue figure, the payer's history, and a support refund of the rest.
 */
function partiallyRefunded(array $scenario, int $refundedMinor): PaymentTransaction
{
    return PaymentTransaction::query()->create([
        'payment_id' => $scenario['payment']->getKey(),
        'provider_id' => $scenario['provider']->getKey(),
        'external_id' => 'partial-'.$scenario['payment']->getKey(),
        'type' => 'refund',
        'status' => 'refunded',
        'amount_minor' => $refundedMinor,
        'idempotency_key' => 'partial-refund-'.$scenario['payment']->getKey(),
    ]);
}

/**
 * A refund row that has not settled returns nothing yet, so every netting reader must skip it.
 */
function unsettledRefund(array $scenario, int $amountMinor): PaymentTransaction
{
    return PaymentTransaction::query()->create([
        'payment_id' => $scenario['payment']->getKey(),
        'provider_id' => $scenario['provider']->getKey(),
        'external_id' => 'unsettled-'.$scenario['payment']->getKey(),
        'type' => 'refund',
        'status' => 'pending_manual_review',
        'amount_minor' => $amountMinor,
        'idempotency_key' => 'unsettled-refund-'.$scenario['payment']->getKey(),
    ]);
}

/**
 * A fully refunded charge already leaves the balance through its `refunded` status, so its
 * settled refund row must not be subtracted a second time as a partial one.
 */
function fullyRefundedCharge(): void
{
    $scenario = RefundRequestTestSupport::scenario(status: PaymentStatus::Refunded->value);

    PaymentTransaction::query()->create([
        'payment_id' => $scenario['payment']->getKey(),
        'provider_id' => $scenario['provider']->getKey(),
        'external_id' => 'full-'.$scenario['payment']->getKey(),
        'type' => 'refund',
        'status' => 'refunded',
        'amount_minor' => (int) $scenario['payment']->amount_minor,
        'idempotency_key' => 'full-refund-'.$scenario['payment']->getKey(),
    ]);
}

it('keeps a settled partial refund out of the withdrawal balance and the revenue figure', function (): void {
    $scenario = RefundRequestTestSupport::scenario();
    $amount = (int) $scenario['payment']->amount_minor;
    $refunded = intdiv($amount, 4);

    partiallyRefunded($scenario, $refunded);
    unsettledRefund($scenario, $amount - $refunded);
    fullyRefundedCharge();

    $fee = (int) $scenario['payment']->fresh()->fee_minor;
    $kept = ($amount - $fee - $refunded) - $fee;

    expect($fee)->toBeGreaterThan(0)
        ->and($scenario['payment']->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(app(WithdrawalManagementService::class)->availableBalance())->toBe($kept)
        ->and(app(AdminWithdrawalAnalyticsService::class)->overview()['revenue_amount'])->toBe(Money::major($kept))
        ->and(Payment::settledPartialRefundMinor())->toBe($refunded);
});

it('tells the payer how much of a charge was already refunded', function (): void {
    $scenario = RefundRequestTestSupport::scenario();
    $refunded = intdiv((int) $scenario['payment']->amount_minor, 4);

    partiallyRefunded($scenario, $refunded);
    unsettledRefund($scenario, (int) $scenario['payment']->amount_minor - $refunded);

    $html = $this->actingAs($scenario['user'])->get('/uz/payments')->assertOk()->getContent();

    expect($html)->toContain(e(__('billing.partial_refund_note', [
        'amount' => Money::fromMinor($refunded).' '.__('pricing.currency_label'),
    ])));
});

it('refunds the remainder of a part-refunded charge on an approved support request', function (): void {
    $scenario = RefundRequestTestSupport::pendingRequest();
    $amount = (int) $scenario['payment']->amount_minor;
    $refunded = intdiv($amount, 4);

    partiallyRefunded($scenario, $refunded);

    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();
    $this->actingAs($reviewer);

    $approved = app(SupportRefundRequestService::class)->approve($reviewer, $scenario['request'], 'Sabab asosli, tasdiqlandi.');

    expect((int) $approved->refundTransaction?->amount_minor)->toBe($amount - $refunded);
});

it('retries the remainder refund of a part-refunded charge instead of refusing it as partial', function (): void {
    $scenario = RefundRequestTestSupport::pendingRequest();
    $amount = (int) $scenario['payment']->amount_minor;
    $refunded = intdiv($amount, 4);

    partiallyRefunded($scenario, $refunded);

    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();
    $this->actingAs($reviewer);

    $approved = app(SupportRefundRequestService::class)->approve($reviewer, $scenario['request'], 'Sabab asosli, tasdiqlandi.');
    $pending = $approved->refundTransaction;

    expect($pending)->not->toBeNull()
        ->and((int) $pending->amount_minor)->toBe($amount - $refunded);

    $retried = app(SupportRefundRequestService::class)->processApproved($reviewer, $approved->fresh());

    expect((int) $retried->refundTransaction?->amount_minor)->toBe($amount - $refunded);
});

it('nets a settled partial refund out of the payments analytics and the dashboard sales figures', function (): void {
    $scenario = RefundRequestTestSupport::scenario();
    $amount = (int) $scenario['payment']->amount_minor;
    $refunded = intdiv($amount, 4);
    $retained = $amount - $refunded;

    partiallyRefunded($scenario, $refunded);
    unsettledRefund($scenario, $retained);

    $analytics = app(AdminPaymentAnalyticsService::class);
    $overview = $analytics->overview(Payment::query(), 'UZS');
    $dashboard = app(AdminDashboardAnalyticsService::class);
    $admin = User::factory()->admin()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    expect($overview['paid_amount'])->toEqual(Money::major($retained))
        ->and($overview['average_paid_amount'])->toEqual(Money::major($retained))
        ->and($overview['month_paid_amount'])->toEqual(Money::major($retained))
        ->and($analytics->providers(Payment::query(), 'UZS')->firstWhere('code', 'paynet')['paid_amount'])->toEqual(Money::major($retained))
        ->and($analytics->timeline(Payment::query(), '7d', 'UZS')['total_amount'])->toEqual(Money::major($retained))
        ->and((int) $dashboard->topPayersQuery('UZS')->first()?->total_minor)->toBe($retained)
        ->and($dashboard->sales($admin, 'UZS')['total_amount_minor'])->toBe($retained);
});

it('nets every settled refund of a charge once without counting the charge twice', function (): void {
    $scenario = RefundRequestTestSupport::scenario();
    $amount = (int) $scenario['payment']->amount_minor;
    $first = intdiv($amount, 4);
    $second = intdiv($amount, 5);
    $retained = $amount - $first - $second;

    partiallyRefunded($scenario, $first);
    PaymentTransaction::query()->create([
        'payment_id' => $scenario['payment']->getKey(),
        'provider_id' => $scenario['provider']->getKey(),
        'external_id' => 'partial-second-'.$scenario['payment']->getKey(),
        'type' => 'refund',
        'status' => 'refunded',
        'amount_minor' => $second,
        'idempotency_key' => 'partial-refund-second-'.$scenario['payment']->getKey(),
    ]);

    $analytics = app(AdminPaymentAnalyticsService::class);
    $overview = $analytics->overview(Payment::query(), 'UZS');
    $provider = $analytics->providers(Payment::query(), 'UZS')->firstWhere('code', 'paynet');
    $top = app(AdminDashboardAnalyticsService::class)->topPayersQuery('UZS')->first();

    expect($overview['paid_count'])->toBe(1)
        ->and($overview['paid_amount'])->toEqual(Money::major($retained))
        ->and($provider['paid_count'])->toBe(1)
        ->and($provider['paid_amount'])->toEqual(Money::major($retained))
        ->and($analytics->timeline(Payment::query(), '7d', 'UZS')['total_amount'])->toEqual(Money::major($retained))
        ->and((int) $top?->payments_count)->toBe(1)
        ->and((int) $top?->total_minor)->toBe($retained)
        ->and($analytics->currencies(Payment::query()))->toBe(['UZS']);
});

it('shows the paid total net of a settled partial refund on the admin user page', function (): void {
    $scenario = RefundRequestTestSupport::scenario();
    $amount = (int) $scenario['payment']->amount_minor;
    $refunded = intdiv($amount, 4);

    partiallyRefunded($scenario, $refunded);

    $admin = User::factory()->admin()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($admin, 'admin')
        ->get('/admin/users/'.$scenario['user']->getKey())
        ->assertOk()
        ->assertSee(number_format(Money::major($amount - $refunded), 0, '.', ' ').' UZS');
});
