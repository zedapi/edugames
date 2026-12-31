<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\Refunds\RefundGatewayResult;
use Carbon\CarbonImmutable;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Billing\RefundRequestTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    config()->set('broadcasting.default', 'null');
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-10-18 18:56:00', 'Asia/Tashkent'));
    $this->payer = User::factory()->create(['email_verified_at' => now(), 'locale' => 'en']);
});

function historyRow(User $user, string $status, ?array $intent = null, array $overrides = []): Payment
{
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->firstOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => true]);

    $intentRow = $intent === null ? null : PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => (int) $plan->price_minor,
        'currency' => 'UZS',
        'status' => $intent['status'],
        'metadata' => $intent['metadata'] ?? [],
        'expires_at' => $intent['expires_at'] ?? null,
    ]);

    return Payment::query()->create(array_merge([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'payment_intent_id' => $intentRow?->getKey(),
        'amount_minor' => (int) $plan->price_minor,
        'currency' => 'UZS',
        'status' => $status,
        'paid_at' => in_array($status, ['paid', 'refunded'], true) ? now() : null,
    ], $overrides));
}

/**
 * @return list<string>
 */
function historyBadges(string $html): array
{
    preg_match_all('/data-payment-status="[^"]*">\s*<svg.*?<\/svg>\s*([^<\n]+?)\s*<\/p>/s', $html, $matches);

    return $matches[1];
}

dataset('history states', [
    'paid' => ['paid', null, true, 'paid'],
    'refunded' => ['refunded', null, true, 'refunded'],
    'pending with its checkout still open' => ['pending', ['status' => 'pending', 'expires_at' => '+30 minutes'], true, 'pending'],
    'pending with no intent' => ['pending', null, true, 'pending'],
    'pending whose checkout clock ran out before the sweep' => ['pending', ['status' => 'pending', 'expires_at' => '-1 minute'], false, 'expired'],
    'expired checkout' => ['expired', ['status' => 'expired', 'expires_at' => '-4 hours'], false, 'expired'],
    'cancelled' => ['cancelled', ['status' => 'cancelled'], false, 'cancelled'],
    'failed' => ['failed', ['status' => 'failed'], false, 'failed'],
    'card renewal still being checked' => ['pending', ['status' => 'pending', 'metadata' => ['renewal_origin' => true]], true, 'being_checked'],
    'held card renewal past its intent clock' => ['expired', ['status' => 'expired', 'metadata' => ['renewal_origin' => true], 'expires_at' => '-1 hour'], true, 'being_checked'],
    'card renewal Click reported failed' => ['failed', ['status' => 'failed', 'metadata' => ['renewal_origin' => true]], false, 'failed'],
    'paid checkout whose window has since passed' => ['paid', ['status' => 'paid', 'expires_at' => '-2 hours'], true, 'paid'],
    'refunded checkout whose window has since passed' => ['refunded', ['status' => 'paid', 'expires_at' => '-2 hours'], true, 'refunded'],
    'failed charge whose renewal intent is still open' => ['failed', ['status' => 'pending', 'metadata' => ['renewal_origin' => true]], false, 'failed'],
    'expired renewal whose intent Click failed' => ['expired', ['status' => 'failed', 'metadata' => ['renewal_origin' => true]], false, 'expired'],
]);

it('lists a payment in the owner history only when it took money or is still in progress', function (string $status, ?array $intent, bool $visible, string $shownAs): void {
    if (isset($intent['expires_at'])) {
        $intent['expires_at'] = now()->modify($intent['expires_at']);
    }
    $payment = historyRow($this->payer, $status, $intent);

    expect($payment->fresh()->historyStatus())->toBe($shownAs)
        ->and(Payment::query()->visibleToOwner()->whereKey($payment->getKey())->exists())->toBe($visible)
        ->and(in_array($shownAs, [...PaymentStatus::ownerHistoryValues(), 'being_checked'], true))->toBe($visible);

    $response = $this->actingAs($this->payer)->get('/en/payments')->assertOk();

    if ($visible) {
        $response->assertSee($payment->displayReference())
            ->assertDontSee(e(__('billing.history_empty_title', [], 'en')), false);

        expect(historyBadges($response->getContent()))->toBe([e(__('billing.statuses.'.$shownAs, [], 'en'))]);
    } else {
        $response->assertDontSee($payment->displayReference())
            ->assertSee(e(__('billing.history_empty_title', [], 'en')), false);
    }

    expect($response->viewData('payments')->total())->toBe($visible ? 1 : 0);
})->with('history states');

it('reads a hand-entered note the same way for the history and the documents', function (string $note, bool $byHand): void {
    $payment = historyRow($this->payer, 'paid', null, ['note' => $note]);

    expect($payment->fresh()->isEnteredByHand())->toBe($byHand)
        ->and(Payment::query()->visibleToOwner()->whereKey($payment->getKey())->exists())->toBe(! $byHand);
})->with([
    'entry marker in another case' => ['Organization-Licence-Entry:7', true],
    'grant marker in another case' => ['ORGANIZATION-GRANT:LICENCE:7', true],
    'entry marker later in the text' => ['refund of organization-licence-entry:7', false],
    'grant marker later in the text' => ['see Organization-Grant:Licence:7', false],
]);

it('keeps a partly refunded payment in the history with the refunded amount', function (): void {
    $payment = historyRow($this->payer, 'paid');
    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $payment->provider_id,
        'external_id' => 'partial-refund-1',
        'type' => 'refund',
        'status' => RefundGatewayResult::REFUNDED,
        'amount_minor' => 1_000_00,
        'payload' => ['seeded' => true],
    ]);

    $this->actingAs($this->payer)->get('/en/payments')->assertOk()
        ->assertSee($payment->displayReference())
        ->assertSee(e(__('billing.partial_refund_note', ['amount' => App\Support\Money::nonBreaking(App\Support\Money::formatLocalized(1_000_00, 'UZS', 'en'))], 'en')), false);
});

it('shows only the paid order and offers its refund once an earlier checkout for the same plan expired unpaid', function (): void {
    $expired = historyRow($this->payer, 'expired', ['status' => 'expired', 'expires_at' => now()->setTime(15, 29)], [
        'created_at' => now()->setTime(14, 29),
    ]);
    ['payment' => $paid] = RefundRequestTestSupport::scenario(user: $this->payer);

    $response = $this->actingAs($this->payer)->get('/en/payments')->assertOk()
        ->assertSee($paid->displayReference())
        ->assertDontSee($expired->displayReference())
        ->assertSee("openRefund('".$paid->public_id."'", false)
        ->assertDontSee($expired->public_id);

    expect(historyBadges($response->getContent()))->toBe([e(__('billing.statuses.paid', [], 'en'))])
        ->and(substr_count($response->getContent(), 'x-on:click="openRefund('))->toBe(1)
        ->and($response->viewData('payments')->total())->toBe(1)
        ->and(array_keys($response->viewData('refundEligibility')))->toBe([(int) $paid->getKey()]);
});

it('offers no refund action on a payment that is still in progress', function (): void {
    $pending = historyRow($this->payer, 'pending', ['status' => 'pending', 'expires_at' => now()->addMinutes(30)]);

    $this->actingAs($this->payer)->get('/en/payments')->assertOk()
        ->assertSee($pending->displayReference())
        ->assertDontSee('x-on:click="openRefund(', false);
});

it('pages the history over visible payments only', function (int $visibleCount, int $lastPage): void {
    for ($i = 0; $i < $visibleCount; $i++) {
        historyRow($this->payer, 'paid', null, ['created_at' => now()->subMinutes(2 * $i)]);
        historyRow($this->payer, $i % 2 === 0 ? 'expired' : 'cancelled', ['status' => 'expired'], ['created_at' => now()->subMinutes(2 * $i + 1)]);
    }
    $stranger = User::factory()->create();
    $strangerRows = [
        historyRow($stranger, 'paid'),
        historyRow($stranger, 'pending', ['status' => 'pending', 'expires_at' => now()->addMinutes(30)]),
        historyRow($stranger, 'pending', ['status' => 'pending', 'metadata' => ['renewal_origin' => true]]),
        historyRow($stranger, 'expired', ['status' => 'expired', 'metadata' => ['renewal_origin' => true], 'expires_at' => now()->subHour()]),
    ];

    $first = $this->actingAs($this->payer)->get('/en/payments')->assertOk();
    $payments = $first->viewData('payments');

    foreach ($strangerRows as $strangerRow) {
        $first->assertDontSee($strangerRow->displayReference());
    }

    expect($payments->total())->toBe($visibleCount)
        ->and($payments->getCollection()->every(fn (Payment $payment): bool => (int) $payment->user_id === (int) $this->payer->getKey()))->toBeTrue()
        ->and($payments->lastPage())->toBe($lastPage)
        ->and($payments->getCollection()->every(fn (Payment $payment): bool => $payment->status === PaymentStatus::Paid))->toBeTrue()
        ->and($payments->count())->toBe(min(12, $visibleCount));

    if ($lastPage === 1) {
        $first->assertDontSee('page=2', false);

        return;
    }

    $first->assertSee('page=2', false);
    $second = $this->get('/en/payments?page=2')->assertOk();

    expect($second->viewData('payments')->count())->toBe($visibleCount - 12)
        ->and($second->viewData('payments')->getCollection()->every(fn (Payment $payment): bool => $payment->status === PaymentStatus::Paid))->toBeTrue();
})->with([
    'twelve visible beside twelve hidden fit one page' => [12, 1],
    'thirteen visible beside thirteen hidden take two pages' => [13, 2],
]);

it('shows the empty state when the payer has only payments that never took money', function (): void {
    historyRow($this->payer, 'expired', ['status' => 'expired', 'expires_at' => now()->subHour()]);
    historyRow($this->payer, 'cancelled', ['status' => 'cancelled']);
    historyRow($this->payer, 'failed', ['status' => 'failed']);

    $response = $this->actingAs($this->payer)->get('/en/payments')->assertOk()
        ->assertSee(e(__('billing.history_empty_title', [], 'en')), false)
        ->assertSee(e(__('billing.history_empty_text', [], 'en')), false)
        ->assertDontSee('page=2', false);

    expect($response->viewData('payments')->total())->toBe(0);
});
