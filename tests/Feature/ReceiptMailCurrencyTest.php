<?php

use App\Models\Payment;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\PaymentReceiptService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
});

function receiptMailPayment(string $currency, int $amountMinor, string $providerCode = 'paynet'): Payment
{
    $user = User::factory()->create(['email_verified_at' => now(), 'name' => 'Dilnoza']);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    return Payment::query()->create([
        'public_id' => 'pay-receipt-'.strtolower($currency),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => PaymentProvider::query()->firstOrCreate(
            ['code' => $providerCode],
            ['name' => $providerCode, 'is_active' => true],
        )->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => $currency,
        'status' => 'paid',
        'paid_at' => now(),
    ])->fresh(['user', 'plan', 'provider']);
}

/**
 * The receipt mail used to label a dollar charge in soum while the PDF attached to the same
 * message said USD. `PaymentReceiptMailService` cannot be executed in tests — it returns
 * early in the testing environment — so the service's wiring is pinned statically and the
 * views are rendered directly with the data that service builds.
 */
it('passes the payment currency into the data both receipt views read', function (): void {
    $source = (string) file_get_contents(base_path('app/Services/Billing/PaymentReceiptMailService.php'));

    expect($source)->toContain("'currency' => (string) \$payment->currency")
        ->and($source)->toContain("'currencyLabel' => Money::currencyLabel((string) \$payment->currency");
});

it('prints the unit of the payment in both receipt views', function (string $currency, int $amountMinor, string $expectedLabel, string $expectedLine): void {
    $payment = receiptMailPayment($currency, $amountMinor, $currency === 'USD' ? 'lemon_squeezy' : 'paynet');
    $data = app(PaymentReceiptService::class)->data($payment, 'uz');

    $shared = [
        'locale' => 'uz',
        'payment' => $payment,
        'user' => $payment->user,
        'receipt' => null,
        'appName' => 'EduGames.uz',
        'logoUrl' => 'http://127.0.0.1:8000/logo.png',
        'subject' => __('billing.receipt.email_subject', [], 'uz'),
        'preheader' => __('billing.receipt.email_preheader', ['plan' => $payment->plan?->name], 'uz'),
        'footerText' => __('auth.mail.footer', [], 'uz'),
        'name' => $payment->user?->name,
        'amount' => $data['receipt']['amount'],
        'currency' => $payment->currency,
        'currencyLabel' => $data['currencyLabel'],
        'paymentId' => $payment->displayReference(),
        'planName' => $data['receipt']['plan'],
        'duration' => $data['receipt']['duration'],
        'endDate' => $data['receipt']['end_date'],
        'paymentMethod' => $data['receipt']['payment_method'],
        'paidAt' => $data['receipt']['paid_at'],
        'amountMeta' => $data['receipt']['amount_meta'] ?? '',
        'dashboardUrl' => 'http://127.0.0.1:8000/uz/dashboard',
        'supportUrl' => 'http://127.0.0.1:8000/uz/support',
        'ctaText' => __('billing.receipt.cta_dashboard', [], 'uz'),
        'brandTagline' => __('billing.receipt.brand_tagline', [], 'uz'),
        'headerCaption' => __('billing.receipt.brand_tagline', [], 'uz'),
        'logoWidth' => 196,
        'receiptTitle' => __('billing.receipt.email_subject', [], 'uz'),
        'receiptSubtitle' => $data['receipt']['plan'],
    ];

    $html = (string) view('emails.billing.receipt', $shared)->render();
    $text = (string) view('emails.billing.receipt-text', $shared)->render();

    // The HTML keeps the unit in its own span, so the two halves are asserted separately;
    // the text twin prints them side by side.
    expect($html)->toContain($data['receipt']['amount'])
        ->and($html)->toContain(e($expectedLabel).'</span>')
        ->and($text)->toContain($expectedLine)
        ->and($html)->toContain('Assalomu alaykum, Dilnoza')
        ->and($text)->toContain('Assalomu alaykum, Dilnoza')
        ->and($html)->toContain(e(__('notifications.common.thanks_support', [], 'uz')))
        ->and($text)->toContain(__('notifications.common.thanks_support', [], 'uz'))
        ->and($html)->not->toContain('&#x1F512;')
        ->and($text)->not->toContain('★')
        ->and($data['currencyLabel'])->toBe($expectedLabel);
})->with([
    'a dollar charge' => ['USD', 1199, 'USD', '11.99 USD'],
    'a soum charge' => ['UZS', 6_900_000, "so'm", "69 000 so'm"],
]);
