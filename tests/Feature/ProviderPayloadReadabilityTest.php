<?php

use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\WebhookEvent;
use App\Support\ImportedDataNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

function providerPayloadProvider(): PaymentProvider
{
    return PaymentProvider::query()->firstOrCreate(
        ['code' => 'lemon_squeezy'],
        ['name' => 'Lemon Squeezy', 'is_active' => true],
    );
}

function insertWebhookRow(string $reference, string $payload): void
{
    DB::table('webhook_events')->insert([
        'provider_id' => providerPayloadProvider()->getKey(),
        'external_event_id' => $reference,
        'status' => WebhookEvent::STATUS_RECEIVED,
        'payload' => $payload,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('reads a payload written before the encrypted release', function (): void {
    insertWebhookRow('plain-1', (string) json_encode(['meta' => ['event_name' => 'order_created']]));

    $event = WebhookEvent::query()->where('external_event_id', 'plain-1')->sole();

    expect($event->payload)->toBe(['meta' => ['event_name' => 'order_created']])
        ->and($event->eventName())->toBe('order_created');
});

it('reads a payload written by the encrypted release', function (): void {
    insertWebhookRow('cipher-1', Crypt::encryptString((string) json_encode(['meta' => ['event_name' => 'order_refunded']])));

    $event = WebhookEvent::query()->where('external_event_id', 'cipher-1')->sole();

    expect($event->payload)->toBe(['meta' => ['event_name' => 'order_refunded']])
        ->and($event->eventName())->toBe('order_refunded');
});

it('answers null and logs instead of throwing on a payload it cannot read', function (): void {
    Log::spy();
    insertWebhookRow('unreadable-1', 'eyJpdiI6IlRSVU5DQVRFRCJ9');

    $event = WebhookEvent::query()->where('external_event_id', 'unreadable-1')->sole();

    expect($event->payload)->toBeNull()
        ->and($event->eventName())->toBe('unknown');

    Log::shouldHaveReceived('warning')->with('billing.provider_payload.unreadable', Mockery::type('array'))->atLeast()->once();
});

it('normalizes a legacy transaction without destroying its encrypted payload', function (): void {
    $transaction = PaymentTransaction::query()->create([
        'provider_id' => providerPayloadProvider()->getKey(),
        'external_id' => 'legacy-1',
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => 1000,
        'idempotency_key' => 'legacy-1',
        'payload' => ['legacy_id' => 41, 'data' => ['type' => 'orders']],
    ]);

    app(ImportedDataNormalizer::class)->apply();

    $fresh = $transaction->fresh();

    expect($fresh->idempotency_key)->toBe('import-1');
    expect($fresh->payload)->toBe(['source_id' => 41, 'data' => ['type' => 'orders']]);
});

it('leaves a payload it cannot read untouched while still renaming the key', function (): void {
    DB::table('payment_transactions')->insert([
        'provider_id' => providerPayloadProvider()->getKey(),
        'external_id' => 'legacy-unreadable-1',
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => 1000,
        'idempotency_key' => 'legacy-unreadable-1',
        'payload' => 'eyJpdiI6IlRSVU5DQVRFRCJ9',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app(ImportedDataNormalizer::class)->apply();

    $row = DB::table('payment_transactions')->where('external_id', 'legacy-unreadable-1')->sole();

    expect($row->idempotency_key)->toBe('import-unreadable-1');
    expect($row->payload)->toBe('eyJpdiI6IlRSVU5DQVRFRCJ9');
});

it('rewrites only a key the legacy prefix opens', function (): void {
    DB::table('payment_transactions')->insert([
        'provider_id' => providerPayloadProvider()->getKey(),
        'external_id' => 'embedded-legacy-1',
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => 1000,
        'idempotency_key' => 'x-legacy-1',
        'payload' => (string) json_encode(['data' => ['type' => 'orders']]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app(ImportedDataNormalizer::class)->apply();

    expect(DB::table('payment_transactions')->where('external_id', 'embedded-legacy-1')->value('idempotency_key'))->toBe('x-legacy-1');
});
