<?php

use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\WebhookEvent;
use App\Services\Billing\WebhookAuditService;
use App\Support\ImportedDataNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\StoredProviderPayloads;

uses(RefreshDatabase::class);

function encryptionMigration(): object
{
    return require base_path('database/migrations/2026_12_09_140000_encrypt_provider_payloads.php');
}

function atRestProvider(string $code = 'click'): PaymentProvider
{
    return PaymentProvider::query()->firstOrCreate(
        ['code' => $code],
        ['name' => ucfirst($code), 'is_active' => true],
    );
}

it('keeps webhook audit evidence encrypted at rest while exposing only the model value', function (): void {
    app(WebhookAuditService::class)->record('click', 'encrypted-audit-1', [
        'action' => 1,
        'sign_string' => 'provider-signature-must-not-be-stored-plaintext',
        'merchant_trans_id' => 'traceable-reference',
    ], WebhookEvent::STATUS_RECEIVED);

    $raw = (string) DB::table('webhook_events')->where('external_event_id', 'encrypted-audit-1')->value('payload');
    $event = WebhookEvent::query()->where('external_event_id', 'encrypted-audit-1')->sole();

    expect($raw)->not->toContain('provider-signature-must-not-be-stored-plaintext');
    expect($raw)->not->toContain('[redacted]');
    expect($event->payload)->toMatchArray(['action' => 1, 'sign_string' => '[redacted]']);
    expect($event->payload['merchant_trans_id'])->toStartWith('[trace:');
});

it('keeps the transaction payload encrypted at rest and still resolvable by its provider resource', function (): void {
    $charge = PaymentTransaction::query()->create([
        'provider_id' => atRestProvider('lemon_squeezy')->getKey(),
        'external_id' => 'at-rest-charge',
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => 1000,
        'payload' => ['data' => ['type' => 'orders'], 'urls' => ['receipt' => 'https://example.test/SIGNED-AT-REST']],
    ]);

    $raw = (string) DB::table('payment_transactions')->where('id', $charge->getKey())->value('payload');

    expect($raw)->not->toContain('SIGNED-AT-REST');
    expect($charge->refresh()->payload['urls']['receipt'])->toBe('https://example.test/SIGNED-AT-REST');
    expect(data_get($charge->payload, 'data.type'))->toBe('orders');
});

it('lets a leak guard read through the encryption', function (): void {
    WebhookEvent::query()->create([
        'provider_id' => atRestProvider('lemon_squeezy')->getKey(),
        'external_event_id' => 'needle-1',
        'status' => WebhookEvent::STATUS_RECEIVED,
        'payload' => ['invoice_url' => 'https://app.lemonsqueezy.com/invoices/SIGNED-9f3a2b'],
    ]);

    expect(StoredProviderPayloads::column('webhook_events'))->toContain('SIGNED-9f3a2b');
    expect(StoredProviderPayloads::haystack(StoredProviderPayloads::sqliteTables()))->toContain('SIGNED-9f3a2b');
});

it('encrypts rows written before it, leaves an unreadable row untouched and reverses itself', function (): void {
    $provider = atRestProvider();

    DB::table('webhook_events')->insert([
        ['provider_id' => $provider->getKey(), 'external_event_id' => 'plain', 'status' => 'received', 'payload' => (string) json_encode(['a' => 1]), 'created_at' => now(), 'updated_at' => now()],
        ['provider_id' => $provider->getKey(), 'external_event_id' => 'broken', 'status' => 'received', 'payload' => 'not json at all', 'created_at' => now(), 'updated_at' => now()],
    ]);

    encryptionMigration()->up();
    encryptionMigration()->up();

    $encrypted = (string) DB::table('webhook_events')->where('external_event_id', 'plain')->value('payload');

    expect($encrypted)->not->toContain('{"a":1}');
    expect(Crypt::decryptString($encrypted))->toBe('{"a":1}');
    expect(DB::table('webhook_events')->where('external_event_id', 'broken')->value('payload'))->toBe('not json at all');
    expect(WebhookEvent::query()->where('external_event_id', 'plain')->sole()->payload)->toBe(['a' => 1]);

    encryptionMigration()->down();

    expect(DB::table('webhook_events')->where('external_event_id', 'plain')->value('payload'))->toBe('{"a":1}');
});

it('encrypts a deeply nested payload without losing a level', function (): void {
    $deep = ['level' => null];
    $cursor = &$deep['level'];

    for ($i = 0; $i < 25; $i++) {
        $cursor = ['level' => null];
        $cursor = &$cursor['level'];
    }

    unset($cursor);

    DB::table('webhook_events')->insert([
        'provider_id' => atRestProvider()->getKey(),
        'external_event_id' => 'deep',
        'status' => 'received',
        'payload' => (string) json_encode($deep),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    encryptionMigration()->up();
    encryptionMigration()->up();

    expect(WebhookEvent::query()->where('external_event_id', 'deep')->sole()->payload)->toBe($deep);
});

it('keeps a normalized legacy payload encrypted at rest', function (): void {
    $transaction = PaymentTransaction::query()->create([
        'provider_id' => atRestProvider('lemon_squeezy')->getKey(),
        'external_id' => 'at-rest-legacy',
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => 1000,
        'idempotency_key' => 'legacy-at-rest',
        'payload' => ['legacy_id' => 41, 'data' => ['type' => 'orders']],
    ]);

    app(ImportedDataNormalizer::class)->apply();

    $raw = (string) DB::table('payment_transactions')->where('id', $transaction->getKey())->value('payload');

    expect($raw)->not->toContain('source_id');
    expect($raw)->not->toContain('legacy_id');
    expect($transaction->refresh()->payload)->toBe(['source_id' => 41, 'data' => ['type' => 'orders']]);
    expect($transaction->idempotency_key)->toBe('import-at-rest');
});
