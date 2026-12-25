<?php

use App\Models\PaymentTransaction;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => Http::response(['data' => ['attributes' => ['status' => 'cancelled']]])]);
});

it('records a refund of a taxed order in proportion to the price charged', function (bool $inclusive, array $refundedShares, array $recorded, string $status): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $price = (int) $intent->amount_minor;
    expect($price % 100)->toBe(0);
    $tax = ['tax' => intdiv($price * 12, 100), 'tax_inclusive' => $inclusive];
    $total = $inclusive ? $price : $price + $tax['tax'];
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, ['total' => $total, ...$tax], [], '7001'))
        ->assertJsonPath('result', 'activated');

    foreach ($refundedShares as $percent) {
        LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent('order_refunded', '7001', intdiv($total * $percent, 100), $total, $tax))
            ->assertJsonPath('result', 'refund_recorded');
    }

    expect(PaymentTransaction::query()->where('type', 'refund')->orderBy('id')->pluck('amount_minor')->map(fn (mixed $minor): int => (int) $minor)->all())
        ->toBe(array_map(fn (int $percent): int => intdiv($price * $percent, 100), $recorded))
        ->and(Subscription::query()->where('user_id', $user->getKey())->sole()->statusValue())->toBe($status);
})->with([
    'tax on top, most of it back' => [false, [95], [95], 'active'],
    'tax on top, half back' => [false, [50], [50], 'active'],
    'tax on top, half and then the rest' => [false, [50, 100], [50, 50], 'refunded'],
    'tax included, most of it back' => [true, [95], [95], 'active'],
    'tax included, half and then the rest' => [true, [50, 100], [50, 50], 'refunded'],
]);

it('records the smallest refund of a taxed order as money back', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $price = (int) $intent->amount_minor;
    $tax = ['tax' => intdiv($price * 12, 100), 'tax_inclusive' => false];
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, ['total' => $price + $tax['tax'], ...$tax], [], '7001'))->assertJsonPath('result', 'activated');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent('order_refunded', '7001', 1, $price + $tax['tax'], $tax))
        ->assertJsonPath('result', 'refund_recorded');

    expect((int) PaymentTransaction::query()->where('type', 'refund')->sole()->amount_minor)->toBe(1);
});

it('records the reported minor units of a partial refund unless tax was added on top', function (array $tax): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $price = (int) $intent->amount_minor;
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], '7001'))->assertJsonPath('result', 'activated');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent('order_refunded', '7001', 6_000_001, $price + 1321, $tax))
        ->assertJsonPath('result', 'refund_recorded');

    expect((int) PaymentTransaction::query()->where('type', 'refund')->sole()->amount_minor)->toBe(6_000_001);
})->with([
    'tax included' => [['tax' => 1_300_000, 'tax_inclusive' => true]],
    'no tax' => [['tax' => 0, 'tax_inclusive' => false]],
    'no statement about tax' => [['tax' => 1_300_000]],
]);
