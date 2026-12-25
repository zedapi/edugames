<?php

use App\Models\PaymentReceipt;
use App\Models\User;
use App\Services\Billing\PaymentReceiptService;
use Database\Seeders\PlansSeeder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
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

it('renders one file when two first downloads overlap', function (): void {
    Storage::fake('local');
    ['payment' => $payment] = RefundRequestTestSupport::scenario();
    $service = app(PaymentReceiptService::class);
    $parallel = null;
    $renders = 0;
    View::composer('pdf.payment-receipt', function () use (&$renders): void {
        $renders++;
    });
    DB::listen(function ($query) use (&$parallel, $service, $payment): void {
        if ($parallel === null && str_starts_with($query->sql, 'select * from "payment_receipts"')) {
            $parallel = false;
            $parallel = $service->generate($payment->fresh(), 'uz');
        }
    });

    $receipt = $service->generate($payment, 'uz');

    expect($parallel)->toBeInstanceOf(PaymentReceipt::class)
        ->and($receipt->getKey())->toBe($parallel->getKey())
        ->and($receipt->path)->toBe($parallel->path)
        ->and(PaymentReceipt::query()->where('payment_id', $payment->getKey())->sole()->path)->toBe($parallel->path)
        ->and(Storage::disk('local')->files('payment-receipts'))->toBe([$parallel->path])
        ->and($renders)->toBe(1);
});

it('finishes a receipt whose first render failed under the same row', function (): void {
    Storage::fake('local');
    ['payment' => $payment, 'user' => $user] = RefundRequestTestSupport::scenario();
    $broken = true;
    View::composer('pdf.payment-receipt', function () use (&$broken): void {
        if ($broken) {
            throw new RuntimeException('render failed');
        }
    });

    expect(fn () => app(PaymentReceiptService::class)->generate($payment, 'uz'))->toThrow(RuntimeException::class, 'render failed');

    $claimed = PaymentReceipt::query()->where('payment_id', $payment->getKey())->sole();
    expect(Storage::disk('local')->files('payment-receipts'))->toBe([]);
    $broken = false;

    $this->actingAs($user)->get(route('payments.receipts.download', [
        'locale' => 'uz',
        'payment' => $payment->public_id,
    ]))->assertOk()->assertHeader('content-type', 'application/pdf');

    $finished = PaymentReceipt::query()->where('payment_id', $payment->getKey())->sole();
    expect($finished->getKey())->toBe($claimed->getKey())
        ->and($finished->path)->toBe($claimed->path)
        ->and(Storage::disk('local')->files('payment-receipts'))->toBe([$claimed->path]);
});

it('reports a receipt that could not be written and keeps no partial file', function (): void {
    $disk = Storage::fake('local');
    ['payment' => $payment] = RefundRequestTestSupport::scenario();
    $refusing = Mockery::mock(Filesystem::class);
    $refusing->shouldReceive('put')->once()->andReturnUsing(function (string $path) use ($disk): bool {
        $disk->put($path, '%PDF-partial');

        return false;
    });
    $refusing->shouldReceive('exists')->andReturnUsing(fn (string $path): bool => $disk->exists($path));
    $refusing->shouldReceive('delete')->andReturnUsing(fn (string $path): bool => $disk->delete($path));
    Storage::set('local', $refusing);

    expect(fn () => app(PaymentReceiptService::class)->generate($payment, 'uz'))
        ->toThrow(RuntimeException::class, 'payment_receipt_write_failed');

    Storage::set('local', $disk);
    $row = PaymentReceipt::query()->where('payment_id', $payment->getKey())->sole();
    expect($disk->files('payment-receipts'))->toBe([]);

    app(PaymentReceiptService::class)->generate($payment, 'uz');

    expect($disk->files('payment-receipts'))->toBe([$row->path])
        ->and($disk->get($row->path))->not->toBe('%PDF-partial');
});
