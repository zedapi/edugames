<?php

use App\Models\PaymentProvider;
use App\Models\WebhookEvent;
use App\Services\Billing\WebhookAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

// Two deliveries of one key race on the (provider_id, external_event_id) unique; the loser
// answers from the winner's row instead of failing the webhook before its handler runs.
it('answers from the row a concurrent delivery of the same key inserted first', function (): void {
    $provider = PaymentProvider::query()->create(['code' => 'click', 'name' => 'CLICK', 'is_active' => true]);
    $audit = app(WebhookAuditService::class);
    $raced = false;

    // Both deliveries collide only if the winner stored the same key the loser builds, so the
    // first insert goes through the one normaliser rather than a literal beside it.
    WebhookEvent::saving(function (WebhookEvent $event) use (&$raced, $provider, $audit): void {
        if ($raced || $event->exists) {
            return;
        }

        $raced = true;
        DB::table('webhook_events')->insert([
            'provider_id' => $provider->getKey(),
            'external_event_id' => $audit->eventKey('click', 'click:0:90001:raced'),
            'status' => WebhookEvent::STATUS_RECEIVED,
            'payload' => Crypt::encryptString(json_encode(['delivery' => 'first'], JSON_THROW_ON_ERROR)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    $event = $audit->record('click', 'click:0:90001:raced', ['delivery' => 'second'], WebhookEvent::STATUS_RECEIVED);

    expect($raced)->toBeTrue()
        ->and(WebhookEvent::query()->count())->toBe(1)
        ->and($event->getKey())->toBe(WebhookEvent::query()->sole()->getKey())
        ->and($event->payload)->toBe(['delivery' => 'second']);
});
