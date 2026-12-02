<?php

use App\Models\PaymentEvent;
use App\Models\WebhookEvent;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
        'edugames.payments.click.sign_window_seconds' => 300,
    ]);

    Log::spy();
});

// Owner row O-65, taken 2026-09-11: observe first, do not refuse. A signed body older or
// newer than `sign_window_seconds` is answered exactly as a fresh one and records nothing
// new — the only difference an operator can see is this one warning. Both directions of the
// drift and the fresh delivery are driven, so a guard that only watches one is not enough.
it('observes a click sign_time outside the window without changing what the delivery does', function (int $offsetSeconds, bool $drifted): void {
    [, $plan] = idempotencyBoundIntent('click', [
        'merchant_trans_id' => 'CLICK-SIGN-TIME',
        'transaction_param' => 'CLICK-SIGN-TIME',
        'order_id' => 'CLICK-SIGN-TIME',
    ], 'CLICK-SIGN-TIME');

    $payload = [
        'click_trans_id' => 40041,
        'service_id' => 'service-1',
        'click_paydoc_id' => 30041,
        'merchant_trans_id' => 'CLICK-SIGN-TIME',
        'merchant_prepare_id' => 0,
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 0,
        'error' => 0,
        'sign_time' => now()->subSeconds($offsetSeconds)->format('Y-m-d H:i:s'),
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'click-secret');

    postJson('/payments/click/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error', 0);

    $event = WebhookEvent::query()->latest('id')->firstOrFail();

    expect($event->status)->toBe(WebhookEvent::STATUS_PROCESSED)
        ->and(PaymentEvent::query()->count())->toBe(0);

    if (! $drifted) {
        Log::shouldNotHaveReceived('warning', fn (mixed $message): bool => $message === 'click.webhook_sign_time_drift');

        return;
    }

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'click.webhook_sign_time_drift'
            && ($context['action'] ?? null) === 0
            && ($context['window_seconds'] ?? null) === 300
            && abs((int) ($context['drift_seconds'] ?? 0)) > 300
            && (((int) ($context['drift_seconds'] ?? 0)) > 0) === ($offsetSeconds > 0))
        ->once();
})->with([
    'signed long before it arrived' => [900, true],
    'signed ahead of this host' => [-900, true],
    'signed inside the window' => [60, false],
]);
