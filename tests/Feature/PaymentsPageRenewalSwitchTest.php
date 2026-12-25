<?php

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Billing\SubscriptionQueueTestSupport;

uses(RefreshDatabase::class, SubscriptionQueueTestSupport::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->bootQueueScenario();
    LemonSqueezyTestSupport::configure();
    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => Http::response(['data' => ['attributes' => ['status' => 'cancelled']]])]);
    $this->user = User::factory()->create(['email_verified_at' => now()]);
});

function providerRow(User $user, string $providerId, array $attributes = []): Subscription
{
    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'lemon_squeezy',
        'provider_subscription_id' => $providerId,
        'auto_renew' => true,
        'cancel_at_period_end' => false,
        'starts_at' => now(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
        'ends_at' => now()->addMonth(),
        ...$attributes,
    ]);
}

function endingRow(): array
{
    return ['auto_renew' => false, 'cancel_at_period_end' => true];
}

/**
 * @return array{portal: array<int, int>, stop: array<int, int>}
 */
function offeredRenewalActions(User $user): array
{
    $html = test()->actingAs($user)->get('/uz/payments')->assertOk()->getContent();
    preg_match_all('#/uz/payments/subscriptions/(\d+)/(portal|cancel)"#', $html, $links, PREG_SET_ORDER);
    $actions = ['portal' => [], 'stop' => []];

    foreach ($links as [, $id, $action]) {
        $actions[$action === 'cancel' ? 'stop' : 'portal'][] = (int) $id;
    }

    return $actions;
}

it('offers the stop button and the portal for every renewing subscription', function (): void {
    $older = providerRow($this->user, 'sub-older');
    $newer = providerRow($this->user, 'sub-newer');
    $both = [$newer->getKey(), $older->getKey()];

    expect(offeredRenewalActions($this->user))->toBe(['portal' => $both, 'stop' => $both]);

    $html = $this->get('/uz/payments')->getContent();
    preg_match_all('/id="(provider-subscription-cancel-title(?:-\d+)?)"/', $html, $titles);
    expect($titles[1])->toHaveCount(2)->and(array_unique($titles[1]))->toHaveCount(2);

    foreach ($both as $id) {
        $this->post("/uz/payments/subscriptions/{$id}/cancel")->assertSessionHas('success');
    }

    expect($older->fresh()->renewsWithProvider())->toBeFalse()
        ->and($newer->fresh()->renewsWithProvider())->toBeFalse()
        ->and(offeredRenewalActions($this->user))->toBe(['portal' => [$newer->getKey()], 'stop' => []]);
});

it('keeps an older renewing subscription reachable beside a newer one that is ending', function (): void {
    $older = providerRow($this->user, 'sub-older', ['status' => 'past_due']);
    $newer = providerRow($this->user, 'sub-newer', endingRow());

    expect(offeredRenewalActions($this->user))->toBe([
        'portal' => [$newer->getKey(), $older->getKey()],
        'stop' => [$older->getKey()],
    ]);
});

it('shows only the newest row when nothing renews', function (): void {
    providerRow($this->user, 'sub-older', endingRow());
    $newer = providerRow($this->user, 'sub-newer', endingRow());

    expect(offeredRenewalActions($this->user))->toBe(['portal' => [$newer->getKey()], 'stop' => []]);
});

it('leaves out rows without access and rows of other people', function (): void {
    providerRow($this->user, 'sub-expired', ['status' => 'expired']);
    providerRow(User::factory()->create(), 'sub-foreign');

    expect(offeredRenewalActions($this->user))->toBe(['portal' => [], 'stop' => []]);
    $this->get('/uz/payments')->assertSee(__('billing.auto_empty_title', [], 'uz'));
});

it('keeps the dialog heading id of a single subscription', function (): void {
    providerRow($this->user, 'sub-only');

    $this->actingAs($this->user)->get('/uz/payments')->assertOk()->assertSee('id="provider-subscription-cancel-title"', false);
});
