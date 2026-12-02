<?php

use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    activeLocalPaymentProviders();

    $this->recorded = [];
    $recorded = &$this->recorded;
    $this->partialMock(DailyAnalyticsService::class, function ($mock) use (&$recorded): void {
        $mock->shouldReceive('recordUserEvent')->andReturnUsing(
            function (string $event, $user = null, ?string $context = null) use (&$recorded): void {
                $recorded[] = [$event, $user?->getKey(), $context];
            },
        );
    });
});

function recordedEvents(array $recorded, string $event): array
{
    return array_values(array_filter($recorded, fn (array $row): bool => $row[0] === $event));
}

it('records a pricing view for a guest and for a signed-in user but not for a crawler', function (): void {
    $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/140')->get('/uz/pricing')->assertOk();

    $user = User::factory()->create();
    $this->actingAs($user)->withHeader('User-Agent', 'Mozilla/5.0 Chrome/140')->get('/uz/pricing')->assertOk();

    auth()->logout();
    $this->withHeader('User-Agent', 'Googlebot/2.1')->get('/uz/pricing')->assertOk();

    expect(recordedEvents($this->recorded, DailyAnalyticsService::EVENT_PRICING_VIEWED))->toBe([
        [DailyAnalyticsService::EVENT_PRICING_VIEWED, null, null],
        [DailyAnalyticsService::EVENT_PRICING_VIEWED, $user->getKey(), null],
    ]);
});

it('records the refused field of a checkout form submission', function (array $payload, string $context): void {
    LemonSqueezyTestSupport::fakeCheckoutApi();
    $user = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($user)->postJson('/uz/checkout', $payload)->assertStatus(422);

    expect(recordedEvents($this->recorded, DailyAnalyticsService::EVENT_CHECKOUT_REJECTED))->toBe([
        [DailyAnalyticsService::EVENT_CHECKOUT_REJECTED, $user->getKey(), $context],
    ]);
})->with([
    'renewal terms not ticked' => [['plan_code' => 'premium', 'payment_method' => 'lemon_squeezy'], 'submit:accept_renewal_terms'],
    'unknown rail' => [['plan_code' => 'premium', 'payment_method' => 'not-a-rail'], 'submit:payment_method'],
]);

it('records the refused field on both card steps', function (string $uri, array $payload, string $context): void {
    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_id' => 'm-1',
        'edugames.payments.click.merchant_user_id' => 'muid',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
    ]);
    $user = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($user)->postJson($uri, $payload)->assertStatus(422);

    expect(recordedEvents($this->recorded, DailyAnalyticsService::EVENT_CHECKOUT_REJECTED))->toBe([
        [DailyAnalyticsService::EVENT_CHECKOUT_REJECTED, $user->getKey(), $context],
    ]);
})->with([
    'card number' => ['/uz/checkout/card/request', ['card_number' => 'abc', 'expire_date' => '1230'], 'card_request:card_number'],
    'sms code' => ['/uz/checkout/card/verify', ['method_id' => 1, 'sms_code' => 'x', 'plan_code' => 'plus'], 'card_verify:sms_code'],
]);

it('folds a refused field outside the closed set into other', function (): void {
    $user = User::factory()->create();

    app(DailyAnalyticsService::class)->recordCheckoutRejection(
        $user,
        DailyAnalyticsService::CHECKOUT_STAGE_SUBMIT,
        ValidationException::withMessages(['link' => 'refused']),
    );

    expect($this->recorded)->toBe([
        [DailyAnalyticsService::EVENT_CHECKOUT_REJECTED, $user->getKey(), 'submit:other'],
    ]);
});
