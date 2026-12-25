<?php

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Billing\RefundRules;
use App\Services\Billing\Webhooks\LemonSqueezyWebhookService;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->travelTo('2026-05-01 10:00:00');
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
});

function renewalAwaitingItsPeriod(Closure $providerAnswer): Subscription
{
    $answers = [fn () => Http::response([], 503), $providerAnswer];
    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => function (Request $request) use (&$answers) {
        return $request->method() === 'GET' ? array_shift($answers)() : Http::response(['data' => ['attributes' => ['status' => 'cancelled']]]);
    }]);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post(test(), LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    $row = LemonSqueezyTestSupport::linkProviderSubscription(Subscription::query()->where('user_id', $user->getKey())->sole());

    LemonSqueezyTestSupport::post(test(), LemonSqueezyTestSupport::invoiceEvent('subscription_payment_success', 'sub-2001', [
        'total' => (int) $intent->amount_minor,
        'identifier' => 'INV-period',
    ]))->assertStatus(503);

    return $row->fresh();
}

function renewalDateStoredAheadOfPeriod(Subscription $row): void
{
    LemonSqueezyTestSupport::advanceRenewalAtProvider(test(), $row, now()->addMonths(2))
        ->forceFill(['ends_at' => '2026-06-01 10:00:00', 'current_period_ends_at' => '2026-06-01 10:00:00'])
        ->save();
}

function settleAwaitedRenewal(): void
{
    test()->travel(6)->minutes();
    app(LemonSqueezyWebhookService::class)->settleDeferredEvents();
    expect(WebhookEvent::query()->where('external_event_id', 'like', 'lemon_squeezy:subscription_payment_success:%')->sole()->status)->toBe('processed');
}

function refundRow(Subscription $row): void
{
    RefundRules::returnSubscriptionToFree($row->fresh(), Plan::query()->where('code', 'free')->firstOrFail(), 'Refunded by support.');
}

function whileOwnerIsBeingLocked(Closure $change): void
{
    DB::listen(function (QueryExecuted $query) use (&$change): void {
        if ($change instanceof Closure && DB::transactionLevel() > 1 && str_contains($query->sql, 'from "users"')) {
            [$run, $change] = [$change, null];
            $run();
        }
    });
}

function periodDates(Subscription $row): array
{
    $fresh = $row->fresh();

    return [$fresh->statusValue(), $fresh->ends_at?->toDateTimeString(), $fresh->current_period_ends_at?->toDateTimeString(), $fresh->renews_at?->toDateTimeString()];
}

it('writes no period onto a subscription refunded while the provider was answering', function (): void {
    $refunded = [];
    $row = renewalAwaitingItsPeriod(function () use (&$row, &$refunded) {
        refundRow($row);
        $refunded = periodDates($row);

        return Http::response(['data' => ['attributes' => ['status' => 'active', 'renews_at' => '2026-09-01T10:00:00Z']]]);
    });

    settleAwaitedRenewal();

    expect($refunded[0])->toBe('refunded')
        ->and(periodDates($row))->toBe($refunded);
});

it('writes no stored period onto a subscription refunded before its row was locked', function (): void {
    $row = renewalAwaitingItsPeriod(fn () => throw new RuntimeException('no provider read expected'));
    renewalDateStoredAheadOfPeriod($row);
    $refunded = [];
    whileOwnerIsBeingLocked(function () use ($row, &$refunded): void {
        refundRow($row);
        $refunded = periodDates($row);
    });

    settleAwaitedRenewal();

    expect($refunded[0])->toBe('refunded')
        ->and(periodDates($row))->toBe($refunded);
});

it('settles the renewed period from the date the locked row holds', function (): void {
    $row = renewalAwaitingItsPeriod(fn () => throw new RuntimeException('no provider read expected'));
    renewalDateStoredAheadOfPeriod($row);
    whileOwnerIsBeingLocked(fn () => Subscription::query()->whereKey($row->getKey())->update(['renews_at' => '2026-08-01 10:00:00']));

    settleAwaitedRenewal();

    expect(periodDates($row))->toBe(['active', '2026-08-01 10:00:00', '2026-08-01 10:00:00', '2026-08-01 10:00:00']);
});

it('settles the renewed period of a subscription nothing else changed', function (): void {
    $row = renewalAwaitingItsPeriod(fn () => Http::response(['data' => ['attributes' => ['status' => 'active', 'renews_at' => '2026-09-01T05:00:00Z']]]));

    settleAwaitedRenewal();

    expect(periodDates($row))->toBe(['active', '2026-09-01 10:00:00', '2026-09-01 10:00:00', '2026-09-01 10:00:00']);
});
