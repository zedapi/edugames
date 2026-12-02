<?php

use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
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
    ]);
});

function paynetPrivacyIntent(?string $username = null): PaymentIntent
{
    $user = User::factory()->create([
        'email_verified_at' => now(),
        'username' => $username,
        'name' => 'Dilnoza Karimova',
        'email' => 'payer.private@example.test',
    ]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->firstOrCreate(
        ['code' => 'paynet'],
        ['name' => 'PAYNET', 'is_active' => true],
    );
    $publicId = (string) Str::ulid();

    $intent = PaymentIntent::query()->create([
        'public_id' => $publicId,
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => [
            'merchant_reference' => $publicId,
            'provider_binding' => ['account' => $publicId, 'order_id' => $publicId],
        ],
        'expires_at' => now()->addHour(),
    ]);

    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
    ]);

    return $intent->fresh(['payment', 'provider', 'user']);
}

function paynetPrivacyPost(array $rpc): TestResponse
{
    return postJson('/payments/paynet/webhook', $rpc, [
        'Authorization' => 'Basic '.base64_encode('paynet-user:paynet-pass'),
    ]);
}

// A terminal may type any reference, so the answer names the account by a masked display
// name and never by e-mail: the lookup must not tell a stranger who holds it.
it('answers GetInformation with a masked name and no e-mail for an account without a username', function (): void {
    $intent = paynetPrivacyIntent();

    $response = paynetPrivacyPost([
        'jsonrpc' => '2.0',
        'id' => 61,
        'method' => 'GetInformation',
        'params' => ['serviceId' => 'paynet-service', 'fields' => ['account' => $intent->public_id]],
    ])->assertOk()
        ->assertJsonPath('result.fields.name', 'Dilnoza K.')
        ->assertJsonPath('result.fields.username', '');

    expect(json_encode($response->json('result.fields')))->not->toContain('@');
});

// The masking above is defeated if the login sits beside it: a caller holding only a
// payment-intent public id must not learn which account it belongs to. The login is
// echoed only back to a caller that supplied it.
it('withholds the username when the account was resolved from an intent public id', function (): void {
    $intent = paynetPrivacyIntent('dilnoza_k');

    $response = paynetPrivacyPost([
        'jsonrpc' => '2.0',
        'id' => 64,
        'method' => 'GetInformation',
        'params' => ['serviceId' => 'paynet-service', 'fields' => ['account' => $intent->public_id]],
    ])->assertOk()
        ->assertJsonPath('result.fields.name', 'Dilnoza K.')
        ->assertJsonPath('result.fields.username', '');

    expect(json_encode($response->json('result.fields')))->not->toContain('dilnoza_k');
});

it('echoes the username back to a caller that supplied it', function (): void {
    paynetPrivacyIntent('dilnoza_k');

    paynetPrivacyPost([
        'jsonrpc' => '2.0',
        'id' => 65,
        'method' => 'GetInformation',
        'params' => ['serviceId' => 'paynet-service', 'fields' => ['username' => 'dilnoza_k']],
    ])->assertOk()
        ->assertJsonPath('result.fields.username', 'dilnoza_k');
});

it('echoes no e-mail from PerformTransaction for an account without a username', function (): void {
    $intent = paynetPrivacyIntent();

    $response = paynetPrivacyPost([
        'jsonrpc' => '2.0',
        'id' => 62,
        'method' => 'PerformTransaction',
        'params' => [
            'serviceId' => 'paynet-service',
            'transactionId' => '7300001',
            'amount' => (int) $intent->amount_minor,
            'fields' => ['account' => $intent->public_id, 'order_id' => $intent->public_id, 'username' => ''],
        ],
    ])->assertOk()
        ->assertJsonPath('result.providerTrnId', $intent->payment->getKey())
        ->assertJsonPath('result.fields.username', '');

    expect(json_encode($response->json('result.fields')))->not->toContain('@');
});
