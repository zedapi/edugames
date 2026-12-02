<?php

use App\Models\PaymentIntent;
use App\Models\Plan;
use App\Models\PlanPriceCampaign;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);

    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
        'edugames.payments.paynet.tariffs' => [
            'plus' => 2_900_000,
            'premium' => 6_900_000,
            'vip' => 19_900_000,
        ],
    ]);

    // The 2026-11-21 raise, which is what put the list price above every tariff button.
    Plan::query()->where('code', 'plus')->update(['price_minor' => 4_800_000]);
});

function tariffPost(array $rpc): TestResponse
{
    return postJson('/payments/paynet/webhook', $rpc, [
        'Authorization' => 'Basic '.base64_encode('paynet-user:paynet-pass'),
    ]);
}

function tariffBuyer(string $username): User
{
    return User::factory()->create([
        'email_verified_at' => now(),
        'username' => $username,
        'name' => 'Sardor Tolipov',
    ]);
}

it('answers the terminal lookup with the tariff button, not the raised list price', function (): void {
    tariffBuyer('sardor_t');

    tariffPost([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'GetInformation',
        'params' => [
            'serviceId' => 'paynet-service',
            'fields' => ['username' => 'sardor_t', 'tariff' => 'plus'],
        ],
    ])->assertOk()
        // 29 000 soum: the button the terminal actually offers. Answering 48 000 would name a
        // figure the buyer can neither press nor be charged.
        ->assertJsonPath('result.fields.amount', 29000);
});

it('refuses the terminal lookup for a plan Paynet has no button for', function (): void {
    tariffBuyer('sardor_t');
    config(['edugames.payments.paynet.tariffs' => ['premium' => 6_900_000]]);

    tariffPost([
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'GetInformation',
        'params' => [
            'serviceId' => 'paynet-service',
            'fields' => ['username' => 'sardor_t', 'tariff' => 'plus'],
        ],
    ])->assertOk()
        ->assertJsonPath('error.code', -32602)
        ->assertJsonPath('error.data', 'tariff');
});

it('pays a pressed tariff button for a buyer who never opened a campaign window', function (): void {
    $buyer = tariffBuyer('sardor_t');

    expect(PlanPriceCampaign::query()->count())->toBe(0)
        ->and($buyer->subscriptions()->count())->toBe(0);

    tariffPost([
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'PerformTransaction',
        'params' => [
            'serviceId' => 'paynet-service',
            'transactionId' => '7300101',
            'amount' => 2_900_000,
            'fields' => ['username' => 'sardor_t'],
        ],
    ])->assertOk()
        ->assertJsonPath('result.fields.username', 'sardor_t')
        ->assertJsonStructure(['result' => ['providerTrnId']]);

    $intent = PaymentIntent::query()->where('user_id', $buyer->getKey())->latest('id')->first();

    expect($intent)->not->toBeNull()
        ->and((int) $intent->amount_minor)->toBe(2_900_000)
        ->and($intent->plan->code)->toBe('plus')
        ->and($buyer->fresh()->subscriptions()->whereRelation('plan', 'code', 'plus')->count())->toBe(1);
});

it('still pays a tariff button while a campaign runs and the buyer holds its window', function (): void {
    $buyer = tariffBuyer('sardor_t');
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    PlanPriceCampaign::query()->create([
        'plan_id' => $plan->getKey(),
        'name' => 'Launch',
        'amount_minor' => 1_900_000,
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addDay(),
        'hold_minutes' => 10,
        'is_active' => true,
    ]);

    tariffPost([
        'jsonrpc' => '2.0',
        'id' => 4,
        'method' => 'PerformTransaction',
        'params' => [
            'serviceId' => 'paynet-service',
            'transactionId' => '7300102',
            'amount' => 2_900_000,
            'fields' => ['username' => 'sardor_t'],
        ],
    ])->assertOk()
        ->assertJsonStructure(['result' => ['providerTrnId']]);

    expect($buyer->fresh()->subscriptions()->whereRelation('plan', 'code', 'plus')->count())->toBe(1);
});

it('refuses a pressed amount that is no tariff button and no list price', function (): void {
    tariffBuyer('sardor_t');

    tariffPost([
        'jsonrpc' => '2.0',
        'id' => 5,
        'method' => 'PerformTransaction',
        'params' => [
            'serviceId' => 'paynet-service',
            'transactionId' => '7300103',
            'amount' => 3_100_000,
            'fields' => ['username' => 'sardor_t'],
        ],
    ])->assertOk()
        ->assertJsonPath('error.code', 302);
});
