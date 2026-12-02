<?php

use App\Enums\PaymentStatus;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Services\Billing\RefundService;
use App\Services\Billing\SupportRefundRequestService;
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
    // The page generates a receipt for every paid payment it renders, after the response.
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-08-20 09:00:00', 'Asia/Tashkent'));
});

function refundEntryRows(string $html): array
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $text = static fn (?DOMNode $node): ?string => $node ? trim((string) preg_replace('/\s+/u', ' ', $node->textContent)) : null;
    $rows = [];

    foreach ($xpath->query('//ul[@data-payment-list]/li') as $row) {
        $toggle = $xpath->query('.//button[@aria-controls]', $row)->item(0);
        $detailsId = $toggle?->getAttribute('aria-controls');
        $details = $detailsId ? $xpath->query('.//*[@id="'.$detailsId.'"]', $row)->item(0) : null;
        $copy = $details ? $xpath->query('.//button[@data-payment-copy]', $details)->item(0) : null;
        $refundAction = $details ? $xpath->query('.//button[@data-refund-deadline]', $details)->item(0) : null;

        $rows[] = [
            'text' => $text($row),
            'x_data' => $row->getAttribute('x-data'),
            'meta' => $text($xpath->query('.//*[@data-payment-meta]', $row)->item(0)),
            'status' => $text($xpath->query('.//*[@data-payment-status]', $row)->item(0)),
            'refund_line' => $text($xpath->query('.//*[@data-refund-status]', $row)->item(0)),
            'toggle' => $text($toggle),
            'toggle_expanded' => $toggle?->getAttribute('aria-expanded'),
            'details_x_show' => $details?->getAttribute('x-show'),
            'details_cloaked' => $details?->hasAttribute('x-cloak'),
            'copy_label' => $text($copy),
            'copy_value' => $copy?->getAttribute('data-copy-value'),
            'refund_action' => $text($refundAction),
            'refund_action_click' => $refundAction?->getAttribute('x-on:click'),
            'refund_deadline' => $refundAction?->getAttribute('data-refund-deadline'),
            'support_links' => $xpath->query('.//a[contains(@href, "/support/")]', $row)->length,
        ];
    }

    return $rows;
}

function refundEntryRequestIn(string $status): array
{
    ['user' => $user, 'payment' => $payment] = RefundRequestTestSupport::scenario();
    $request = app(SupportRefundRequestService::class)->submit($user, $payment->public_id, 'Kurs ochilmadi, pulni qaytaring.');

    expect($request->support_ticket_id)->not->toBeNull();

    if ($status !== RefundRequest::STATUS_PENDING) {
        $request->forceFill([
            'status' => $status,
            'review_reason' => $status === RefundRequest::STATUS_REJECTED ? 'Xizmat toliq korsatilgan, mablag qaytarilmaydi.' : null,
            'reviewed_at' => now(),
        ])->save();
    }

    return ['user' => $user, 'payment' => $payment->fresh(['plan']), 'request' => $request->fresh(['supportTicket'])];
}

function refundEntryExpectedRowText(Payment $payment, string $locale, array $between): string
{
    return implode(' ', [
        __('billing.history_item.plan', ['plan' => $payment->plan->name], $locale),
        ...$between,
        __('billing.history_item.id_label', [], $locale).':',
        $payment->displayReference(),
        __('billing.history_item.details', [], $locale),
        __('billing.history_item.copy_id', [], $locale),
        __('billing.receipt.download', [], $locale),
    ]);
}

it('keeps the payment details collapsed behind a labelled toggle with a labelled copy button', function (): void {
    ['user' => $user, 'payment' => $payment] = RefundRequestTestSupport::scenario(
        paidAt: CarbonImmutable::parse('2026-08-01 09:00:00', 'Asia/Tashkent'),
    );

    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        $rows = refundEntryRows($this->actingAs($user)->get('/'.$locale.'/payments')->assertOk()->getContent());

        expect($rows)->toHaveCount(1)
            ->and($rows[0]['x_data'])->toBe('{ detailsOpen: false }')
            ->and($rows[0]['toggle'])->toBe(__('billing.history_item.details', [], $locale))
            ->and($rows[0]['toggle_expanded'])->toBe('false')
            ->and($rows[0]['details_x_show'])->toBe('detailsOpen')
            ->and($rows[0]['details_cloaked'])->toBeTrue()
            ->and($rows[0]['copy_label'])->toBe(__('billing.history_item.copy_id', [], $locale))
            ->and($rows[0]['copy_value'])->toBe($payment->displayReference());
    }

    expect(__('billing.history_item.copy_id', [], 'uz'))->toBe("To'lov ID nusxalash")
        ->and(__('billing.history_item.details', [], 'uz'))->toBe('Batafsil');
});

it('writes the payment date out in the reader language beside a friendly method name', function (string $locale, string $providerCode, string $meta): void {
    ['user' => $user] = RefundRequestTestSupport::scenario(providerCode: $providerCode);

    $rows = refundEntryRows($this->actingAs($user)->get('/'.$locale.'/payments')->assertOk()->getContent());

    expect($rows[0]['meta'])->toBe($meta);
})->with([
    'uz paynet' => ['uz', 'paynet', '20-avgust 2026, 09:00 · Paynet'],
    'uz click card' => ['uz', 'click_card', '20-avgust 2026, 09:00 · Click karta'],
    'en' => ['en', 'paynet', '20 August 2026, 09:00 · Paynet'],
    'ru' => ['ru', 'paynet', '20 августа 2026, 09:00 · Paynet'],
    'de' => ['de', 'paynet', '20. August 2026, 09:00 · Paynet'],
    'es' => ['es', 'paynet', '20 de agosto de 2026, 09:00 · Paynet'],
]);

it('keeps the request refund entry point inside the payment details with the deadline carried into the dialog', function (): void {
    ['user' => $user, 'payment' => $payment] = RefundRequestTestSupport::scenario();
    $deadline = __('billing.refund_request.available_until', ['date' => '27.08.2026']);

    $html = $this->actingAs($user)
        ->get('/uz/payments')
        ->assertOk()
        ->assertSee('x-text="refundDeadline"', false)
        ->getContent();
    $rows = refundEntryRows($html);

    expect(substr_count($html, 'x-on:click="openRefund('))->toBe(1)
        ->and($rows[0]['refund_action'])->toBe(__('billing.refund_request.action'))
        ->and($rows[0]['refund_action_click'])->toStartWith("openRefund('".$payment->public_id."'")
        ->and($rows[0]['refund_deadline'])->toBe($deadline)
        ->and($rows[0]['refund_line'])->toBeNull()
        ->and($rows[0]['text'])->not->toContain($deadline);
});

it('says nothing about the closed seven day window and offers no refund action', function (string $locale): void {
    ['user' => $user, 'payment' => $payment] = RefundRequestTestSupport::scenario(
        paidAt: CarbonImmutable::parse('2026-08-01 09:00:00', 'Asia/Tashkent'),
    );

    $html = $this->actingAs($user)
        ->get('/'.$locale.'/payments')
        ->assertOk()
        ->assertDontSee(__('billing.refund_request.errors.window_expired', [], $locale))
        ->assertDontSee('x-on:click="openRefund(', false)
        ->getContent();
    $rows = refundEntryRows($html);

    expect($rows[0]['text'])->toBe(refundEntryExpectedRowText($payment->fresh(['plan']), $locale, [
        $rows[0]['meta'],
        App\Support\Money::fromMinor((int) $payment->amount_minor).' '.__('pricing.currency_label', [], $locale),
        __('billing.statuses.paid', [], $locale),
    ]));
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('shows a request as one refund status line with no helper sentence or ticket link when it is', function (string $status, string $uzWording): void {
    ['user' => $user, 'payment' => $payment, 'request' => $request] = refundEntryRequestIn($status);
    $ticketPath = '/support/'.$request->supportTicket->public_id;
    $paymentStatus = $payment->fresh()->historyStatus();

    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        $line = __('billing.refund_request.status.'.$status, [], $locale);
        $html = $this->actingAs($user)
            ->get('/'.$locale.'/payments')
            ->assertOk()
            ->assertDontSee('x-on:click="openRefund(', false)
            ->getContent();
        $rows = refundEntryRows($html);

        expect($rows)->toHaveCount(1)
            ->and($rows[0]['refund_line'])->toBe($line)
            ->and($rows[0]['status'])->toBe(__('billing.statuses.'.$paymentStatus, [], $locale))
            ->and($rows[0]['support_links'])->toBe(0)
            ->and(str_contains($html, $ticketPath))->toBeFalse()
            ->and($rows[0]['text'])->toBe(refundEntryExpectedRowText($payment, $locale, [
                $rows[0]['meta'],
                App\Support\Money::fromMinor((int) $payment->amount_minor).' '.__('pricing.currency_label', [], $locale),
                __('billing.statuses.'.$paymentStatus, [], $locale),
                $line,
            ]));
    }

    expect(__('billing.refund_request.status.'.$status, [], 'uz'))->toBe($uzWording);
})->with([
    'under review' => [RefundRequest::STATUS_PENDING, "Qaytarish so'rovi ko'rib chiqilmoqda"],
    'approved' => [RefundRequest::STATUS_APPROVED, "Qaytarish so'rovi tasdiqlangan"],
    'rejected' => [RefundRequest::STATUS_REJECTED, "Qaytarish so'rovi rad etilgan"],
    'refunded' => [RefundRequest::STATUS_REFUNDED, 'Pul qaytarildi'],
]);

it('keeps the rejection reason out of the list while the payer notification still carries it', function (): void {
    ['user' => $user, 'request' => $request] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();
    $reason = 'Xizmat toliq korsatilgan, mablag qaytarilmaydi.';

    $this->actingAs($reviewer);
    app(SupportRefundRequestService::class)->reject($reviewer, $request, $reason);

    $rows = refundEntryRows($this->actingAs($user)->get('/uz/payments')->assertOk()->getContent());

    expect($rows[0]['refund_line'])->toBe(__('billing.refund_request.status.'.RefundRequest::STATUS_REJECTED))
        ->and($rows[0]['text'])->not->toContain($reason)
        ->and(Notification::query()
            ->whereHas('recipients', fn ($query) => $query->where('user_id', $user->getKey()))
            ->where('message', 'like', '%'.$reason.'%')
            ->exists())->toBeTrue();
});

it('never tells the payer the money is back while an approved refund still awaits the hand transfer', function (): void {
    ['user' => $user, 'request' => $request, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $this->actingAs($reviewer);
    app(SupportRefundRequestService::class)->approve($reviewer, $request, 'Sabab asosli, tasdiqlandi.');

    expect($payment->fresh()->status)->toBe(PaymentStatus::Paid);

    $rows = refundEntryRows($this->actingAs($user)->get('/uz/payments')->assertOk()->getContent());

    expect($rows[0]['status'])->toBe(__('billing.statuses.paid'))
        ->and($rows[0]['refund_line'])->toBe(__('billing.refund_request.status.'.RefundRequest::STATUS_APPROVED))
        ->and($rows[0]['refund_action'])->toBeNull();

    // The same page does say it once the hand transfer is recorded, so the refusal above is
    // a real distinction rather than a string this view never renders.
    $this->actingAs($reviewer);
    app(RefundService::class)->settleManually($request->fresh()->refundTransaction, 'PAYNET-9025555442031056');

    $rows = refundEntryRows($this->actingAs($user)->get('/uz/payments')->assertOk()->getContent());

    expect($rows[0]['status'])->toBe(__('billing.statuses.refunded'))
        ->and($rows[0]['refund_line'])->toBe(__('billing.refund_request.status.'.RefundRequest::STATUS_REFUNDED));
});

it('keeps the partial refund note on its own line ending under the amount at every width', function (string $locale, string $noteText): void {
    ['user' => $user, 'payment' => $payment] = RefundRequestTestSupport::scenario(
        paidAt: CarbonImmutable::parse('2026-08-01 09:00:00', 'Asia/Tashkent'),
    );
    App\Models\PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $payment->provider_id,
        'external_id' => 'partial-refund-note',
        'type' => 'refund',
        'status' => App\Services\Billing\Refunds\RefundGatewayResult::REFUNDED,
        'amount_minor' => 12_500_00,
        'payload' => ['seeded' => true],
    ]);

    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$this->actingAs($user)->get('/'.$locale.'/payments')->assertOk()->getContent());
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $classes = static fn (?DOMElement $element): array => $element ? preg_split('/\s+/', trim($element->getAttribute('class'))) : [];

    $grid = $xpath->query('//ul[@data-payment-list]/li[@data-payment-row]/div[1]')->item(0);
    $notes = $xpath->query('./p[@data-partial-refund-note]', $grid);
    $note = $notes->item(0);
    $children = array_values(array_filter(iterator_to_array($grid->childNodes), static fn (DOMNode $node): bool => $node instanceof DOMElement));
    $amount = $xpath->query('./div[.//*[@data-payment-status]]', $grid)->item(0);
    $toggle = $xpath->query('./button[@aria-controls]', $grid)->item(0);

    expect($notes->length)->toBe(1)
        ->and($xpath->query('//*[@data-partial-refund-note]')->length)->toBe(1)
        ->and(trim((string) preg_replace('/\s+/u', ' ', $note->textContent)))->toBe($noteText)
        ->and($classes($grid))->toContain('grid', 'grid-cols-[minmax(0,1fr)_auto]', 'md:grid-cols-[minmax(0,1fr)_minmax(0,13rem)_auto_auto]')
        ->and($classes($amount))->toContain('md:order-3')
        ->and($classes($toggle))->toContain('md:order-4')
        ->and($classes($note))->toContain('col-span-2', 'md:col-span-3', 'md:order-5', 'text-right')
        ->and($classes($note))->not->toContain('md:col-span-4')
        ->and(array_search($note, $children, true))->toBe(array_search($amount, $children, true) + 1);
})->with([
    'uz' => ['uz', "12 500 so'm qaytarilgan"],
    'ru' => ['ru', 'Возвращено: 12 500 сум'],
]);
