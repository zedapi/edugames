<?php

use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

/**
 * O-111: a purchase made before 018972ff re-planned the grant row in place, so the free
 * grant and the Lemon Squeezy subscription share one row. Every terminal status the
 * provider can write there ends the paid period, not the grant: the row comes back on the
 * free plan with its provider key cleared, so a later provider event cannot reach it and a
 * new checkout is not refused as a second live provider subscription.
 */
it('resumes a coupled grant row after every terminal status the provider can write', function (string $status): void {
    $user = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($user);

    $grant = Subscription::query()
        ->where('user_id', $user->getKey())
        ->where('source', FreeSubscriptionService::SOURCE)
        ->sole();

    $grant->forceFill([
        'plan_id' => Plan::query()->where('code', 'vip')->firstOrFail()->getKey(),
        'status' => $status,
        'provider_subscription_id' => 'ls-sub-'.$status,
        'renews_at' => now()->subDay(),
        'current_period_ends_at' => now()->subDay(),
        'ends_at' => now()->subDay(),
        'cancel_at_period_end' => true,
        'cancelled_at' => now()->subDay(),
    ])->save();

    $user = $user->fresh();
    $resumed = app(FreeSubscriptionService::class)->ensure($user);

    expect($resumed?->getKey())->toBe($grant->getKey())
        ->and($resumed->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and((int) $resumed->plan_id)->toBe((int) Plan::query()->where('code', 'free')->value('id'))
        ->and($resumed->provider_subscription_id)->toBeNull()
        ->and($resumed->renews_at)->toBeNull()
        ->and($resumed->isProviderManaged())->toBeFalse()
        ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and($user->fresh()->activeSubscription()->exists())->toBeTrue();
})->with([
    'expired' => SubscriptionStatus::Expired->value,
    'cancelled' => SubscriptionStatus::Cancelled->value,
]);

/**
 * The provider never writes `refunded`, and a local row with no provider key is one only
 * a local decision can end: both stay terminal, so the fix above is not a general reopen.
 */
it('keeps a refunded coupled row and a locally ended grant terminal', function (string $status, ?string $providerKey): void {
    $user = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($user);

    $grant = Subscription::query()
        ->where('user_id', $user->getKey())
        ->where('source', FreeSubscriptionService::SOURCE)
        ->sole();

    $grant->forceFill([
        'plan_id' => Plan::query()->where('code', 'vip')->firstOrFail()->getKey(),
        'status' => $status,
        'provider_subscription_id' => $providerKey,
        'current_period_ends_at' => now()->subDay(),
        'ends_at' => now()->subDay(),
    ])->save();

    $user = $user->fresh();
    app(FreeSubscriptionService::class)->ensure($user);

    expect($grant->refresh()->statusValue())->toBe($status)
        ->and($grant->provider_subscription_id)->toBe($providerKey)
        ->and($user->fresh()->activeSubscription()->exists())->toBeFalse();
})->with([
    'refunded with a provider key' => [SubscriptionStatus::Refunded->value, 'ls-sub-refunded'],
    'expired without a provider key' => [SubscriptionStatus::Expired->value, null],
    'cancelled without a provider key' => [SubscriptionStatus::Cancelled->value, null],
]);

/**
 * REG-01 of `reports/full-audit/2026-09-25-regression.md`: once a coupled row is back on the
 * free plan, nothing the provider sends about the old subscription may end the grant again.
 * A resent `subscription_created` is keyed per resource and answers `replayed` without
 * relinking, and a later state event names a key no row holds any more, so it writes nothing.
 */
it('lets no provider event about the old subscription reach a coupled row returned to the free plan', function (): void {
    Tests\Feature\Billing\LemonSqueezyTestSupport::configure();
    Tests\Feature\Billing\LemonSqueezyTestSupport::fakeCheckoutApi();

    $user = User::factory()->create(['email_verified_at' => now()]);
    app(FreeSubscriptionService::class)->ensure($user);

    $intent = Tests\Feature\Billing\LemonSqueezyTestSupport::startCheckout($user, 'premium');
    Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $paid = $intent->fresh()->subscription;
    Subscription::query()->where('user_id', $user->getKey())->whereKeyNot($paid->getKey())->delete();
    $paid->forceFill(['source' => FreeSubscriptionService::SOURCE])->save();

    Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-coupled-1'))
        ->assertOk()
        ->assertJsonPath('result', 'subscription_linked');
    $paid->refresh()->forceFill([
        'status' => SubscriptionStatus::Expired->value,
        'current_period_ends_at' => now()->subDay(),
        'ends_at' => now()->subDay(),
    ])->save();

    $resumed = app(FreeSubscriptionService::class)->ensure($user->fresh());
    expect($resumed?->getKey())->toBe($paid->getKey())
        ->and($resumed->provider_subscription_id)->toBeNull();

    Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-coupled-1', [
        'status' => 'expired',
        'ends_at' => now()->subDay()->toIso8601ZuluString(),
    ]))->assertOk()->assertJsonPath('result', 'replayed');

    Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_expired',
        'sub-coupled-1',
        ['status' => 'expired', 'ends_at' => now()->subMinute()->toIso8601ZuluString()],
    ))->assertOk();

    $after = $paid->fresh();

    expect($after->provider_subscription_id)->toBeNull()
        ->and($after->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and((int) $after->plan_id)->toBe((int) Plan::query()->where('code', 'free')->value('id'))
        ->and($user->fresh()->activeSubscription()->exists())->toBeTrue();
});

/**
 * O-111, narrowed 2026-09-25: `unpaid` and a void pause end access locally but the provider can
 * still recover the subscription and charge the card. Only a final end gives the coupled grant
 * back; a recoverable one keeps the row and its provider key, so the recovery event still finds it.
 */
it('keeps a coupled row and its key when the provider only suspends it', function (array $attributes, bool $resumes): void {
    Tests\Feature\Billing\LemonSqueezyTestSupport::configure();
    Tests\Feature\Billing\LemonSqueezyTestSupport::fakeCheckoutApi();

    $user = User::factory()->create(['email_verified_at' => now()]);
    app(FreeSubscriptionService::class)->ensure($user);

    $intent = Tests\Feature\Billing\LemonSqueezyTestSupport::startCheckout($user, 'premium');
    Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $paid = $intent->fresh()->subscription;
    Subscription::query()->where('user_id', $user->getKey())->whereKeyNot($paid->getKey())->delete();
    $paid->forceFill(['source' => FreeSubscriptionService::SOURCE])->save();

    Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-suspended-1'))
        ->assertOk();

    Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        'sub-suspended-1',
        $attributes + ['updated_at' => now()->addMinute()->toIso8601ZuluString(), 'ends_at' => now()->subMinute()->toIso8601ZuluString()],
    ))->assertOk();

    app(FreeSubscriptionService::class)->ensure($user->fresh());
    $row = $paid->fresh();

    expect($row->provider_subscription_id === null)->toBe($resumes)
        ->and($row->statusValue() === SubscriptionStatus::Active->value)->toBe($resumes);
})->with([
    'unpaid' => [['status' => 'unpaid'], false],
    'void pause' => [['status' => 'paused', 'pause' => ['mode' => 'void']], false],
    'expired' => [['status' => 'expired'], true],
]);

/**
 * A suspension that the provider recovers is forgotten with it: the mark is cleared by the
 * recovering state, so the row's later final end gives the grant back like any other.
 */
it('forgets a recovered suspension so a later final end still returns the grant', function (): void {
    Tests\Feature\Billing\LemonSqueezyTestSupport::configure();
    Tests\Feature\Billing\LemonSqueezyTestSupport::fakeCheckoutApi();

    $user = User::factory()->create(['email_verified_at' => now()]);
    app(FreeSubscriptionService::class)->ensure($user);

    $intent = Tests\Feature\Billing\LemonSqueezyTestSupport::startCheckout($user, 'premium');
    Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $paid = $intent->fresh()->subscription;
    Subscription::query()->where('user_id', $user->getKey())->whereKeyNot($paid->getKey())->delete();
    $paid->forceFill(['source' => FreeSubscriptionService::SOURCE])->save();

    Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-recovered-1'))->assertOk();

    $event = fn (array $attributes, int $minutes) => Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        'sub-recovered-1',
        $attributes + ['updated_at' => now()->addMinutes($minutes)->toIso8601ZuluString()],
    ))->assertOk();

    $event(['status' => 'unpaid', 'ends_at' => now()->subMinute()->toIso8601ZuluString()], 1);
    $event(['status' => 'active', 'renews_at' => now()->addMonth()->toIso8601ZuluString()], 2);
    $event(['status' => 'expired', 'ends_at' => now()->subMinute()->toIso8601ZuluString()], 3);

    app(FreeSubscriptionService::class)->ensure($user->fresh());

    expect($paid->fresh()->provider_subscription_id)->toBeNull()
        ->and($paid->fresh()->statusValue())->toBe(SubscriptionStatus::Active->value);
});

/**
 * ARCH-13 (`2026-09-25-security-02.md` SEC-04): the old charge still resolves to the resumed
 * row through `payments.subscription_id`. A full refund of that charge returns money for a paid
 * period that has already ended, so it must not end the free grant the row now carries.
 */
it('leaves a resumed coupled grant alone when the old charge is refunded', function (): void {
    Tests\Feature\Billing\LemonSqueezyTestSupport::configure();
    Tests\Feature\Billing\LemonSqueezyTestSupport::fakeCheckoutApi();
    Illuminate\Support\Facades\Http::fake(['*' => Illuminate\Support\Facades\Http::response([], 200)]);

    $user = User::factory()->create(['email_verified_at' => now()]);
    app(FreeSubscriptionService::class)->ensure($user);

    $intent = Tests\Feature\Billing\LemonSqueezyTestSupport::startCheckout($user, 'premium');
    Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-coupled-1'))->assertOk();

    $paid = $intent->fresh()->subscription;
    Subscription::query()->where('user_id', $user->getKey())->whereKeyNot($paid->getKey())->delete();
    $paid->forceFill([
        'source' => FreeSubscriptionService::SOURCE,
        'provider_subscription_id' => 'sub-coupled-refund-1',
        'status' => SubscriptionStatus::Expired->value,
        'current_period_ends_at' => now()->subDay(),
        'ends_at' => now()->subDay(),
    ])->save();

    $resumed = app(FreeSubscriptionService::class)->ensure($user->fresh());
    expect($resumed?->getKey())->toBe($paid->getKey());

    Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::refundEvent(
        'order_refunded',
        'order-coupled-1',
        (int) $intent->amount_minor,
        (int) $intent->amount_minor,
    ))->assertOk();

    $after = $paid->fresh();

    expect($intent->fresh()->payment->status)->toBe(App\Enums\PaymentStatus::Refunded)
        ->and($after->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and((int) $after->plan_id)->toBe((int) Plan::query()->where('code', 'free')->value('id'))
        ->and($user->fresh()->activeSubscription()->exists())->toBeTrue();
});

/**
 * ARCH-13 (`2026-09-25-qa.md` QA-08): a first `subscription_created` refused as `status_unmapped`
 * has already linked the key but is not `processed`, so its resend runs again. Once the row is
 * back on the free plan with its key cleared, the resend must not relink it.
 */
it('refuses to relink a coupled row already returned to the free plan', function (): void {
    Tests\Feature\Billing\LemonSqueezyTestSupport::configure();
    Tests\Feature\Billing\LemonSqueezyTestSupport::fakeCheckoutApi();

    $user = User::factory()->create(['email_verified_at' => now()]);
    app(FreeSubscriptionService::class)->ensure($user);

    $intent = Tests\Feature\Billing\LemonSqueezyTestSupport::startCheckout($user, 'premium');
    Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $paid = $intent->fresh()->subscription;
    Subscription::query()->where('user_id', $user->getKey())->whereKeyNot($paid->getKey())->delete();
    $paid->forceFill(['source' => FreeSubscriptionService::SOURCE])->save();

    Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-unmapped-1', [
        'status' => 'not_a_status',
    ]))->assertOk();

    $paid->refresh()->forceFill([
        'status' => SubscriptionStatus::Expired->value,
        'current_period_ends_at' => now()->subDay(),
        'ends_at' => now()->subDay(),
    ])->save();

    app(FreeSubscriptionService::class)->ensure($user->fresh());
    expect($paid->fresh()->provider_subscription_id)->toBeNull();

    Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-unmapped-1', [
        'status' => 'expired',
        'ends_at' => now()->subDay()->toIso8601ZuluString(),
    ]))->assertOk()->assertJsonPath('result', 'subscription_returned_to_free');

    $after = $paid->fresh();

    expect($after->provider_subscription_id)->toBeNull()
        ->and($after->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($user->fresh()->activeSubscription()->exists())->toBeTrue();
});
