<?php

use App\Models\PaymentIntent;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Billing\WebhookAuditService;
use App\Support\AuditTrace;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;

use function Pest\Laravel\post;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
        'edugames.payments.click.sign_window_seconds' => 0,
    ]);

    Log::spy();
});

/**
 * A provider body is bytes, not text. Click's operator-facing `error_note` reaches this
 * platform cp1251-encoded, and an `array` cast cannot write those bytes: on 2026-11-06 ten
 * live callbacks died inside the audit write, before the handler they carried ever ran.
 */
$cp1251Note = "\xCE\xF8\xE8\xE1\xEA\xE0";

$audited = fn (): ?array => WebhookEvent::query()->first()?->payload;

it('answers a click callback whose body is not valid UTF-8', function () use ($cp1251Note, $audited): void {
    [, $plan] = idempotencyBoundIntent('click', [
        'merchant_trans_id' => 'CLICK-UTF8',
        'transaction_param' => 'CLICK-UTF8',
        'order_id' => 'CLICK-UTF8',
    ], 'CLICK-UTF8');

    $payload = [
        'click_trans_id' => 40091,
        'service_id' => 'service-1',
        'click_paydoc_id' => 30091,
        'merchant_trans_id' => 'CLICK-UTF8',
        'merchant_prepare_id' => 0,
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'error' => 0,
        'error_note' => $cp1251Note,
        'sign_time' => now()->format('Y-m-d H:i:s'),
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'click-secret');

    post('/payments/click/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error', 0);

    expect(WebhookEvent::query()->first()?->status)->toBe(WebhookEvent::STATUS_PROCESSED)
        ->and($audited()['error_note'] ?? null)->toBe('??????')
        ->and($audited()['_payload_encoding'] ?? null)->toBe('invalid-utf8-sanitized')
        ->and(mb_check_encoding((string) json_encode($audited()), 'UTF-8'))->toBeTrue()
        ->and(PaymentTransaction::query()->first()?->payload['error_note'] ?? null)->toBe('??????');
});

// The crash is in the seam all three rails write through, not in the Click branch above it.
it('records a delivery whose payload is not valid UTF-8 for every rail', function (string $providerCode) use ($cp1251Note, $audited): void {
    app(WebhookAuditService::class)
        ->record($providerCode, $providerCode.':note:1', ['error_note' => $cp1251Note], WebhookEvent::STATUS_RECEIVED);

    expect($audited())->toBe(['error_note' => '??????', '_payload_encoding' => 'invalid-utf8-sanitized']);
})->with(['click', 'paynet', 'lemon_squeezy']);

// A provider names its own fields, so the bytes can arrive in a key as well as a value.
it('records a delivery whose payload key is not valid UTF-8', function () use ($cp1251Note, $audited): void {
    app(WebhookAuditService::class)
        ->record('click', 'click:note:key', [$cp1251Note => 'ok'], WebhookEvent::STATUS_RECEIVED);

    expect($audited())->toBe(['??????' => 'ok', '_payload_encoding' => 'invalid-utf8-sanitized']);
});

// Click posts a flat form; the other two rails post nested JSON objects.
it('records a delivery whose payload is not valid UTF-8 below the top level', function () use ($cp1251Note, $audited): void {
    app(WebhookAuditService::class)
        ->record('lemon_squeezy', 'lemon:note:nested', ['meta' => ['custom' => ['note' => $cp1251Note]]], WebhookEvent::STATUS_RECEIVED);

    expect($audited())->toBe([
        'meta' => ['custom' => ['note' => '??????']],
        '_payload_encoding' => 'invalid-utf8-sanitized',
    ]);
});

// The flag is the operator's only sign that what the row shows is not what arrived, so a
// row that was never rewritten may not carry it.
it('leaves a payload that is valid UTF-8 unflagged', function () use ($audited): void {
    app(WebhookAuditService::class)
        ->record('click', 'click:note:clean', ['error_note' => 'Muvaffaqiyatli'], WebhookEvent::STATUS_RECEIVED);

    expect($audited())->toBe(['error_note' => 'Muvaffaqiyatli']);
});

// Sanitisation is not the only way the audit write can fail, and no failure of it may
// reach the rail: the callback is answered from the state it could prove, never by a 500.
it('answers a click callback when the audit write itself fails', function (): void {
    [, $plan] = idempotencyBoundIntent('click', [
        'merchant_trans_id' => 'CLICK-AUDIT-DOWN',
        'transaction_param' => 'CLICK-AUDIT-DOWN',
        'order_id' => 'CLICK-AUDIT-DOWN',
    ], 'CLICK-AUDIT-DOWN');

    $payload = [
        'click_trans_id' => 40092,
        'service_id' => 'service-1',
        'click_paydoc_id' => 30092,
        'merchant_trans_id' => 'CLICK-AUDIT-DOWN',
        'merchant_prepare_id' => 0,
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'error' => 0,
        'sign_time' => now()->format('Y-m-d H:i:s'),
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'click-secret');

    Exceptions::fake();

    WebhookEvent::saving(function (): void {
        throw new RuntimeException('webhook_events is unavailable');
    });

    $response = post('/payments/click/webhook', $payload);

    WebhookEvent::flushEventListeners();

    $response->assertOk()->assertJsonPath('error', -7);

    expect(WebhookEvent::query()->count())->toBe(0)
        ->and(PaymentTransaction::query()->count())->toBe(0);

    // The contained failure is the operator's only sign that a delivery went unrecorded.
    Exceptions::assertReported(
        fn (RuntimeException $exception): bool => $exception->getMessage() === 'webhook_events is unavailable',
    );
});

/**
 * The reply is the second half of the same seam. `merchant_trans_id` is the one provider
 * string a Click answer carries back, and `JsonResponse::setData()` throws on the same
 * bytes the audit write used to throw on — on every path, including the two that never
 * reach the audit layer, so an unsigned POST from anywhere could take the rail down.
 */
$malformedReference = "CLICK-\xCE\xF8";

$scrubbedReference = 'CLICK-??';

it('answers a signed click prepare whose merchant reference is not valid UTF-8', function () use ($malformedReference, $scrubbedReference): void {
    $payload = [
        'click_trans_id' => 40093,
        'service_id' => 'service-1',
        'click_paydoc_id' => 30093,
        'merchant_trans_id' => $malformedReference,
        'merchant_prepare_id' => 0,
        'amount' => '1000.00',
        'action' => 0,
        'error' => 0,
        'sign_time' => now()->format('Y-m-d H:i:s'),
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'click-secret');

    post('/payments/click/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error', -5)
        ->assertJsonPath('merchant_trans_id', $scrubbedReference);

    // One delivery, one reference: the key segment and the payload field are traced from
    // the same bytes, so the row an operator reconciles does not hold two tokens for it.
    $event = WebhookEvent::query()->first();

    expect($event?->external_event_id)->toBe('click:0:40093:'.AuditTrace::of($scrubbedReference))
        ->and($event?->payload['merchant_trans_id'] ?? null)->toBe(AuditTrace::of($scrubbedReference));
});

// Prepare answers an existing transaction before it looks any account up, so this body
// echoes the reference without the resolver ever having seen it.
it('answers a click prepare retry whose merchant reference is not valid UTF-8', function () use ($malformedReference, $scrubbedReference): void {
    [, $plan, $provider, , $payment] = idempotencyBoundIntent('click', [
        'merchant_trans_id' => 'CLICK-RETRY',
        'transaction_param' => 'CLICK-RETRY',
        'order_id' => 'CLICK-RETRY',
    ], 'CLICK-RETRY');

    $transaction = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => '40097',
        'type' => 'charge',
        'status' => 'prepared',
        'amount_minor' => $plan->price_minor,
        'payload' => ['merchant_trans_id' => 'CLICK-RETRY'],
    ]);

    $payload = [
        'click_trans_id' => 40097,
        'service_id' => 'service-1',
        'click_paydoc_id' => 30097,
        'merchant_trans_id' => $malformedReference,
        'merchant_prepare_id' => 0,
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'error' => 0,
        'sign_time' => now()->format('Y-m-d H:i:s'),
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'click-secret');

    post('/payments/click/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error', 0)
        ->assertJsonPath('merchant_trans_id', $scrubbedReference)
        ->assertJsonPath('merchant_prepare_id', (int) $transaction->getKey());
});

// The scrub is lossy, so it may never be what an account is looked up by: two references
// it collapses into one would otherwise charge the account that one of them spells.
it('does not resolve a click account from a reference the byte scrub rewrote', function () use ($malformedReference, $scrubbedReference): void {
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    User::factory()->create([
        'username' => $scrubbedReference,
        'email_verified_at' => now(),
    ]);

    $payload = [
        'click_trans_id' => 40098,
        'service_id' => 'service-1',
        'click_paydoc_id' => 30098,
        'merchant_trans_id' => $malformedReference,
        'merchant_prepare_id' => 0,
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'error' => 0,
        'sign_time' => now()->format('Y-m-d H:i:s'),
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'click-secret');

    post('/payments/click/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error', -5)
        ->assertJsonPath('merchant_trans_id', $scrubbedReference);

    expect(PaymentIntent::query()->count())->toBe(0)
        ->and(PaymentTransaction::query()->count())->toBe(0);
});

it('answers an unsigned click callback whose merchant reference is not valid UTF-8', function () use ($malformedReference, $scrubbedReference): void {
    post('/payments/click/webhook', [
        'click_trans_id' => 40095,
        'service_id' => 'service-1',
        'click_paydoc_id' => 30095,
        'merchant_trans_id' => $malformedReference,
        'amount' => '1000.00',
        'action' => 0,
        'sign_time' => now()->format('Y-m-d H:i:s'),
    ])
        ->assertOk()
        ->assertJsonPath('error', -8)
        ->assertJsonPath('merchant_trans_id', $scrubbedReference);
});

it('answers a source-refused click callback whose merchant reference is not valid UTF-8', function () use ($malformedReference, $scrubbedReference): void {
    config(['edugames.payments.click.allowed_ips' => ['203.0.113.0/24']]);

    post('/payments/click/webhook', [
        'click_trans_id' => 40096,
        'service_id' => 'service-1',
        'click_paydoc_id' => 30096,
        'merchant_trans_id' => $malformedReference,
        'amount' => '1000.00',
        'action' => 0,
        'sign_time' => now()->format('Y-m-d H:i:s'),
    ])
        ->assertOk()
        ->assertJsonPath('error', -8)
        ->assertJsonPath('merchant_trans_id', $scrubbedReference);

    expect(WebhookEvent::query()->count())->toBe(0);
});

// Prepare stores what the scrub wrote, so Complete has to compare against those bytes:
// reading the raw ones back refuses a completion this platform itself prepared.
it('completes a click transaction whose stored merchant reference was byte scrubbed', function () use ($malformedReference, $scrubbedReference): void {
    [, $plan, $provider, , $payment] = idempotencyBoundIntent('click', [
        'merchant_trans_id' => $scrubbedReference,
        'transaction_param' => $scrubbedReference,
        'order_id' => $scrubbedReference,
    ], $scrubbedReference);

    $transaction = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => '40094',
        'type' => 'charge',
        'status' => 'prepared',
        'amount_minor' => $plan->price_minor,
        'payload' => ['merchant_trans_id' => $scrubbedReference],
    ]);

    $payload = [
        'click_trans_id' => 40094,
        'service_id' => 'service-1',
        'click_paydoc_id' => 30094,
        'merchant_trans_id' => $malformedReference,
        'merchant_prepare_id' => (int) $transaction->getKey(),
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 1,
        'error' => 0,
        'sign_time' => now()->format('Y-m-d H:i:s'),
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'click-secret', complete: true);

    post('/payments/click/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error', 0)
        ->assertJsonPath('merchant_trans_id', $scrubbedReference);

    expect($transaction->fresh()?->status)->toBe('paid');
});

// The flag is a platform statement about the row, so a delivery may neither set it nor
// have its own value for that key dropped to make room for it.
it('keeps the payload encoding flag out of the provider key namespace', function () use ($cp1251Note, $audited): void {
    app(WebhookAuditService::class)->record(
        'click',
        'click:flag:forged',
        ['_payload_encoding' => 'invalid-utf8-sanitized', 'error_note' => 'ok'],
        WebhookEvent::STATUS_RECEIVED,
    );

    expect($audited())->toBe(['error_note' => 'ok', '_payload_encoding#2' => 'invalid-utf8-sanitized']);

    WebhookEvent::query()->delete();

    app(WebhookAuditService::class)->record(
        'click',
        'click:flag:collided',
        ['_payload_encoding' => 'provider-value', 'error_note' => $cp1251Note],
        WebhookEvent::STATUS_RECEIVED,
    );

    expect($audited())->toBe([
        'error_note' => '??????',
        '_payload_encoding#2' => 'provider-value',
        '_payload_encoding' => 'invalid-utf8-sanitized',
    ]);
});

// Two keys that are not valid UTF-8 scrub to the same string, and the row the audit trail
// presents as the delivery may not be one field short of it.
it('keeps every field of a delivery whose keys collide under the byte scrub', function () use ($audited): void {
    app(WebhookAuditService::class)->record(
        'click',
        'click:note:collided',
        ["\xCE" => 'first', "\xF8" => 'second'],
        WebhookEvent::STATUS_RECEIVED,
    );

    expect($audited())->toBe(['?' => 'first', '?#2' => 'second', '_payload_encoding' => 'invalid-utf8-sanitized']);
});
