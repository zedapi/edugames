<?php

use App\Models\WebhookEvent;
use App\Services\Billing\WebhookAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('keeps webhook audit evidence encrypted at rest while exposing only the model value', function (): void {
    app(WebhookAuditService::class)->record('click', 'encrypted-audit-1', [
        'action' => 1,
        'sign_string' => 'provider-signature-must-not-be-stored-plaintext',
        'merchant_trans_id' => 'traceable-reference',
    ], WebhookEvent::STATUS_RECEIVED);

    $raw = (string) DB::table('webhook_events')->where('external_event_id', 'encrypted-audit-1')->value('payload');
    $event = WebhookEvent::query()->where('external_event_id', 'encrypted-audit-1')->sole();

    expect($raw)
        ->not->toContain('provider-signature-must-not-be-stored-plaintext')
        ->not->toContain('[redacted]')
        ->and($event->payload)->toMatchArray([
            'action' => 1,
            'sign_string' => '[redacted]',
        ])
        ->and($event->payload['merchant_trans_id'])->toStartWith('[trace:');
});
