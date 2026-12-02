<?php

use App\Models\PaymentReceipt;
use App\Models\User;
use App\Services\Billing\PaymentReceiptService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Billing\RefundRequestTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

/**
 * ARCH-04: the row was written after the file, and the download resolved strictly by row,
 * so a payment whose receipt row never landed served a permanent 404 over a PDF on disk.
 */
it('serves the receipt of a paid payment that has no receipt row', function (): void {
    ['payment' => $payment, 'user' => $user] = RefundRequestTestSupport::scenario();

    app(PaymentReceiptService::class)->generate($payment, 'uz');
    PaymentReceipt::query()->where('payment_id', $payment->getKey())->delete();

    $response = $this->actingAs($user)->get(route('payments.receipts.download', [
        'locale' => 'uz',
        'payment' => $payment->public_id,
    ]));

    $response->assertOk()->assertHeader('content-type', 'application/pdf');
});

it('serves the receipt of a paid payment that was never rendered', function (): void {
    ['payment' => $payment, 'user' => $user] = RefundRequestTestSupport::scenario();

    expect(PaymentReceipt::query()->where('payment_id', $payment->getKey())->exists())->toBeFalse();

    $this->actingAs($user)->get(route('payments.receipts.download', [
        'locale' => 'uz',
        'payment' => $payment->public_id,
    ]))->assertOk();

    expect(PaymentReceipt::query()->where('payment_id', $payment->getKey())->exists())->toBeTrue();
});

it('offers the receipt on a paid history row that carries no receipt', function (): void {
    ['payment' => $payment, 'user' => $user] = RefundRequestTestSupport::scenario();

    $url = route('payments.receipts.download', ['locale' => 'uz', 'payment' => $payment->public_id]);

    $this->actingAs($user)
        ->get(route('payments.index', ['locale' => 'uz']))
        ->assertOk()
        ->assertSee($url, escape: false);
});

it('refuses another signed-in user the receipt', function (): void {
    ['payment' => $payment] = RefundRequestTestSupport::scenario();
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->get(route('payments.receipts.download', [
        'locale' => 'uz',
        'payment' => $payment->public_id,
    ]))->assertNotFound();
});

/**
 * ARCH-05: every confirmed payment dispatches the receipt job and QUEUE_CONNECTION is sync,
 * so without a faked local disk the suite writes buyer-bearing PDFs into storage/app/private.
 */
it('writes no receipt into the real local disk', function (): void {
    $directory = storage_path('app/private/payment-receipts');
    $before = is_dir($directory) ? count((array) glob($directory.'/*.pdf')) : 0;

    ['payment' => $payment] = RefundRequestTestSupport::scenario();
    app(PaymentReceiptService::class)->generate($payment, 'uz');

    $after = is_dir($directory) ? count((array) glob($directory.'/*.pdf')) : 0;

    expect($after)->toBe($before);
});
