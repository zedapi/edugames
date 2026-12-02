<?php

use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Services\Billing\PaymentReceiptService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Billing\RefundRequestTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

/**
 * The document is rendered rather than merely requested: a receipt that overflows onto a second
 * page, drops a party block, or prints a raw translation key fails here, while the HTTP-level
 * assertions this suite already had stay green on all three.
 */
function renderedReceipt(object $payment, string $locale): string
{
    return view('pdf.payment-receipt', app(PaymentReceiptService::class)->data($payment, $locale))->render();
}

/**
 * Blade escapes the apostrophes the Uzbek copy is full of, so every expectation is compared
 * against the escaped form: a raw needle passes a negative assertion for the wrong reason.
 */
function receiptText(string $key, string $locale, array $replace = []): string
{
    return e(__($key, $replace, $locale));
}

function partyTitle(string $key, string $locale): string
{
    return '<div class="party-title">'.receiptText($key, $locale).'</div>';
}

function receiptPageCount(object $payment, string $locale): int
{
    $pdf = Pdf::loadView('pdf.payment-receipt', app(PaymentReceiptService::class)->data($payment, $locale))
        ->setPaper('a4')
        ->setOption('isRemoteEnabled', false)
        ->setOption('defaultFont', 'DejaVu Sans');

    $pdf->output();

    return (int) $pdf->getDomPDF()->getCanvas()->get_page_count();
}

it('keeps the receipt on one page in every locale', function (string $locale): void {
    ['payment' => $payment] = RefundRequestTestSupport::scenario();

    expect(receiptPageCount($payment->fresh(), $locale))->toBe(1);
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('names both parties of the payment in every locale', function (string $locale): void {
    ['payment' => $payment, 'user' => $user] = RefundRequestTestSupport::scenario();

    $html = renderedReceipt($payment->fresh(), $locale);

    expect($html)->toContain(partyTitle('billing.receipt.billed_to', $locale))
        ->and($html)->toContain(e($user->email))
        ->and($html)->toContain(partyTitle('billing.receipt.seller', $locale));
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('leaks no untranslated receipt key into the rendered document', function (string $locale): void {
    ['payment' => $payment] = RefundRequestTestSupport::scenario();

    expect(renderedReceipt($payment->fresh(), $locale))->not->toContain('billing.receipt.');
})->with(['en', 'uz', 'ru', 'de', 'es']);

/**
 * The offer states that on the international rail the provider is the seller of record and issues
 * its own invoice, so a receipt claiming the platform sold that payment contradicts the published
 * clause it is issued under.
 */
it('names the provider as the seller of record on the rail it sells through', function (): void {
    PaymentProvider::query()->updateOrCreate(['code' => 'lemon_squeezy'], ['name' => 'Lemon Squeezy', 'is_active' => true]);
    ['payment' => $payment] = RefundRequestTestSupport::scenario(providerCode: 'lemon_squeezy');

    $html = renderedReceipt($payment->fresh(), 'uz');

    expect($html)->toContain(partyTitle('billing.receipt.seller_of_record', 'uz'))
        ->and($html)->not->toContain(partyTitle('billing.receipt.seller', 'uz'))
        ->and($html)->toContain(receiptText('billing.receipt.document_role_title', 'uz'))
        ->and($html)->toContain(receiptText('billing.receipt.document_role_provider', 'uz', ['provider' => 'Lemon Squeezy']));
});

it('claims no seller of record on a local rail and prints no provider document note', function (): void {
    ['payment' => $payment] = RefundRequestTestSupport::scenario(providerCode: 'click');

    $html = renderedReceipt($payment->fresh(), 'uz');

    expect($html)->toContain(partyTitle('billing.receipt.seller', 'uz'))
        ->and($html)->not->toContain(partyTitle('billing.receipt.seller_of_record', 'uz'))
        ->and($html)->not->toContain(receiptText('billing.receipt.document_role_title', 'uz'));
});

/**
 * retro-06: the rail nobody enumerated resolves to the branch that asserts nothing, not to the one
 * that claims the platform sold the payment.
 */
it('makes no seller claim for a rail the offer does not name', function (): void {
    ['payment' => $payment] = RefundRequestTestSupport::scenario(providerCode: 'some_future_rail');

    $html = renderedReceipt($payment->fresh(), 'uz');

    expect($html)->toContain(partyTitle('billing.receipt.issued_by', 'uz'))
        ->and($html)->not->toContain(partyTitle('billing.receipt.seller', 'uz'))
        ->and($html)->not->toContain(partyTitle('billing.receipt.seller_of_record', 'uz'));
});

it('prints the provider reference the buyer needs to match a statement line', function (): void {
    ['payment' => $payment] = RefundRequestTestSupport::scenario();

    $html = renderedReceipt($payment->fresh(), 'uz');

    expect($html)->toContain(receiptText('billing.receipt.provider_reference', 'uz'))
        ->and($html)->toContain((string) $payment->external_transaction_id);
});

it('omits the provider reference row when the payment carries none', function (): void {
    ['payment' => $payment] = RefundRequestTestSupport::scenario(paymentOverrides: ['external_transaction_id' => null]);

    expect(renderedReceipt($payment->fresh(), 'uz'))
        ->not->toContain(receiptText('billing.receipt.provider_reference', 'uz'));
});

/**
 * The amount is stated in the unit the payment row carries: a label chosen by locale would print a
 * foreign amount under the local currency.
 */
it('states the currency the payment was taken in rather than the one the locale prefers', function (): void {
    ['payment' => $payment] = RefundRequestTestSupport::scenario(paymentOverrides: ['currency' => 'USD']);

    $html = renderedReceipt($payment->fresh(), 'uz');

    expect($html)->toContain('USD')
        ->and($html)->not->toContain(e(__('pricing.currency_label', [], 'uz')));
});

/**
 * Nothing was sold for nothing, so a zero total is an activation: calling it a payment receipt
 * put "To'lov cheki", "To'lov summasi 0" and an English "Admin grant" on a document about a gift.
 */
it('issues an activation confirmation when no money moved', function (): void {
    ['payment' => $payment] = RefundRequestTestSupport::scenario(
        providerCode: 'admin_grant',
        paymentOverrides: ['amount_minor' => 0],
    );

    $html = renderedReceipt($payment->fresh(), 'uz');

    expect($html)->toContain(receiptText('billing.receipt.activation_label', 'uz'))
        ->and($html)->toContain(receiptText('billing.receipt.activation_status', 'uz'))
        ->and($html)->toContain(receiptText('billing.receipt.activation_method', 'uz'))
        ->and($html)->toContain(receiptText('billing.receipt.document_id', 'uz'))
        ->and($html)->toContain(partyTitle('billing.receipt.account_holder', 'uz'))
        ->and($html)->toContain(receiptText('billing.providers.admin_grant.title', 'uz'))
        // No payment wording, and no hero figure for a zero.
        ->and($html)->not->toContain(receiptText('billing.receipt.document_label', 'uz'))
        ->and($html)->not->toContain(receiptText('billing.receipt.amount', 'uz'))
        ->and($html)->not->toContain(partyTitle('billing.receipt.billed_to', 'uz'));
});

it('still issues a payment receipt when money moved', function (): void {
    ['payment' => $payment] = RefundRequestTestSupport::scenario();

    $html = renderedReceipt($payment->fresh(), 'uz');

    expect($html)->toContain(receiptText('billing.receipt.document_label', 'uz'))
        ->and($html)->toContain(receiptText('billing.receipt.amount', 'uz'))
        ->and($html)->toContain(partyTitle('billing.receipt.billed_to', 'uz'))
        ->and($html)->not->toContain(receiptText('billing.receipt.activation_label', 'uz'));
});

/**
 * `plans.duration_months` is 0 on the plans an administrator grants in days, and flooring it to
 * one month printed a term of the document's own invention beside two dates that contradict it:
 * the owner read 19.09 -> 18.11 as two months for a plan the receipt called one.
 */
it('states the term the period runs and never invents a month', function (): void {
    ['payment' => $payment, 'subscription' => $subscription] = RefundRequestTestSupport::scenario(
        paidAt: CarbonImmutable::parse('2026-09-19 10:02:00'),
        paymentOverrides: ['amount_minor' => 0],
    );
    $granted = Plan::query()->where('code', 'gift')->firstOrFail();

    $subscription->forceFill([
        'current_period_starts_at' => CarbonImmutable::parse('2026-10-19 08:15:00'),
        'current_period_ends_at' => CarbonImmutable::parse('2026-11-18 08:15:00'),
    ])->save();
    $payment->forceFill(['plan_id' => $granted->getKey()])->save();

    $data = app(PaymentReceiptService::class)->data($payment->fresh(), 'uz');
    $html = renderedReceipt($payment->fresh(), 'uz');

    // The fixture only proves anything while the plan carries no month of its own.
    expect((int) $granted->duration_months)->toBe(0)
        ->and($data['receipt']['duration'])->toBe(trans_choice('billing.receipt.days', 30, ['count' => 30], 'uz'))
        ->and($data['receipt']['duration'])->not->toBe(trans_choice('billing.receipt.months', 1, ['count' => 1], 'uz'))
        // And both ends of that period are on the document, so 30 days cannot read as two months.
        ->and($html)->toContain(receiptText('billing.receipt.access_starts', 'uz'))
        ->and($html)->toContain('19.10.2026')
        ->and($html)->toContain('18.11.2026');
});

it('omits the access start when access opened on the document date', function (): void {
    $openedAt = CarbonImmutable::parse('2026-09-19 10:02:00');
    ['payment' => $payment, 'subscription' => $subscription] = RefundRequestTestSupport::scenario(paidAt: $openedAt);

    $subscription->forceFill(['current_period_starts_at' => $openedAt])->save();

    expect(renderedReceipt($payment->fresh(), 'uz'))
        ->not->toContain(receiptText('billing.receipt.access_starts', 'uz'));
});

/**
 * A wallet, a bank transfer and an administrator's grant have no card, no CVV and no SMS code, so
 * warning about them there teaches the reader to expect a message this platform never sends.
 */
it('warns about card details only on a rail that takes a card', function (): void {
    ['payment' => $card] = RefundRequestTestSupport::scenario(providerCode: 'click_card');
    ['payment' => $wallet] = RefundRequestTestSupport::scenario(providerCode: 'paynet');

    expect(renderedReceipt($card->fresh(), 'uz'))->toContain(receiptText('billing.receipt.security_warning', 'uz'))
        ->and(renderedReceipt($wallet->fresh(), 'uz'))->not->toContain(receiptText('billing.receipt.security_warning', 'uz'));
});

it('names the provider in the reader locale rather than the administrative column', function (): void {
    ['payment' => $payment] = RefundRequestTestSupport::scenario(providerCode: 'click_card');

    expect(renderedReceipt($payment->fresh(), 'ru'))
        ->toContain(receiptText('billing.providers.click_card.title', 'ru'))
        // `payment_providers.name` is the English administrative label the fixture writes.
        ->not->toContain('CLICK_CARD');
});
