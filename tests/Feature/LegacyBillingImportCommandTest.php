<?php

use App\Models\User;
use App\Support\LegacyBillingSqlImporter;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);

    User::factory()->create([
        'id' => 1,
        'name' => 'Legacy One',
        'username' => 'legacy-one',
        'email' => 'legacy-one@example.com',
        'locale' => 'uz',
        'is_verified' => true,
    ]);

    User::factory()->create([
        'id' => 2,
        'name' => 'Legacy Two',
        'username' => 'legacy-two',
        'email' => 'legacy-two@example.com',
        'locale' => 'ru',
        'is_verified' => true,
    ]);

    $this->legacyBillingSqlPath = storage_path('framework/testing/legacy-billing-'.Str::uuid().'.sql');

    File::ensureDirectoryExists(dirname($this->legacyBillingSqlPath));
    File::copy(base_path('tests/Fixtures/legacy-billing/edugames.sql'), $this->legacyBillingSqlPath);
});

afterEach(function (): void {
    File::delete($this->legacyBillingSqlPath);
});

it('previews legacy billing rows without writing data', function (): void {
    $importer = LegacyBillingSqlImporter::make($this->legacyBillingSqlPath);

    $report = $importer->preview();

    expect($report['payments']['total'])->toBe(5)
        ->and($report['payments']['synthetic_paid'])->toBe(1)
        ->and($report['payment_intents']['total'])->toBe(3)
        ->and($report['payment_intents']['importable'])->toBe(2)
        ->and($report['payment_transactions']['total'])->toBe(3)
        ->and($report['payment_transactions']['linked_to_payments'])->toBe(1)
        ->and($report['withdrawals']['total'])->toBe(1)
        ->and($report['integrity']['missing_payment_users'])->toBe(0)
        ->and($report['integrity']['missing_intent_users'])->toBe(1)
        ->and(DB::table('payments')->count())->toBe(0)
        ->and(DB::table('payment_transactions')->count())->toBe(0)
        ->and(DB::table('withdrawals')->count())->toBe(0);
});

it('imports legacy billing rows with normalized providers statuses and amounts', function (): void {
    $importer = LegacyBillingSqlImporter::make($this->legacyBillingSqlPath);

    $first = $importer->apply();
    $second = $importer->apply();

    $clickPayment = DB::table('payments')
        ->join('payment_providers', 'payment_providers.id', '=', 'payments.provider_id')
        ->where('payments.user_id', 1)
        ->where('payment_providers.code', 'click')
        ->select('payments.*', 'payment_providers.code as provider_code')
        ->first();

    $freePayment = DB::table('payments')
        ->join('payment_providers', 'payment_providers.id', '=', 'payments.provider_id')
        ->where('payments.user_id', 2)
        ->where('payment_providers.code', 'admin_grant')
        ->where('payments.amount_minor', 0)
        ->select('payments.*')
        ->first();

    $withdrawal = DB::table('withdrawals')->first();

    expect($first['payments']['total'])->toBe(5)
        ->and($second['payments']['total'])->toBe(5)
        ->and(DB::table('payment_providers')->whereIn('code', ['click', 'paynet', 'global_pay', 'admin_grant'])->count())->toBe(4)
        ->and((bool) DB::table('payment_providers')->where('code', 'global_pay')->value('is_active'))->toBeFalse()
        ->and(DB::table('payments')->count())->toBe(5)
        ->and((string) $clickPayment->status)->toBe('paid')
        ->and((int) $clickPayment->amount_minor)->toBe(2_900_000)
        ->and((string) $clickPayment->external_transaction_id)->toBe('3511227612')
        ->and((string) $freePayment->status)->toBe('paid')
        ->and((int) $freePayment->is_synthetic)->toBe(1)
        ->and(DB::table('payment_intents')->where('status', 'paid')->count())->toBe(1)
        // The orphaned intent (user 999, missing) must be skipped without blocking the apply.
        ->and(DB::table('payment_intents')->count())->toBe(2)
        ->and(DB::table('payment_transactions')->count())->toBe(3)
        ->and(DB::table('payment_transactions')->whereNotNull('payment_id')->count())->toBe(1)
        ->and(DB::table('payment_transactions')->where('external_id', '3511227612')->exists())->toBeTrue()
        ->and(DB::table('payment_transactions')->where('external_id', '28821029469')->exists())->toBeTrue()
        ->and(DB::table('payment_transactions')->where('external_id', 'ec778646-470b-4e9b-bbd4-67c74a8a8576')->exists())->toBeTrue()
        ->and(DB::table('withdrawals')->count())->toBe(1)
        ->and((string) $withdrawal->status)->toBe('paid')
        ->and((int) $withdrawal->amount_minor)->toBe(5_000_000)
        ->and((string) $withdrawal->destination_label)->toBe('Withdrawal')
        ->and((string) $withdrawal->note)->not->toContain('8600123412341234');
});

/**
 * SEC-12: `payment_providers.is_active` defaults to 1, so a row the import creates without
 * naming the column opens a rail. The operator's flip is the only activation path: an
 * operator-closed row stays closed and a row the import invents is born closed.
 */
it('never opens a payment rail through the legacy billing import', function (): void {
    DB::table('payment_providers')->insert([
        'code' => 'click',
        'name' => 'Click',
        'is_active' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    LegacyBillingSqlImporter::make($this->legacyBillingSqlPath)->apply();

    $states = DB::table('payment_providers')
        ->whereIn('code', ['click', 'paynet', 'global_pay', 'admin_grant'])
        ->pluck('is_active', 'code')
        ->map(fn ($active): bool => (bool) $active)
        ->all();

    expect($states)->toEqual([
        'click' => false,
        'paynet' => false,
        'global_pay' => false,
        'admin_grant' => false,
    ]);
});

it('imports only missing billing rows without changing existing ledger rows', function (): void {
    $importer = LegacyBillingSqlImporter::make($this->legacyBillingSqlPath);
    $importer->apply();

    $withdrawalPublicId = DB::table('withdrawals')->value('public_id');
    DB::table('payments')->where('public_id', 'LPAY0000000000000000000001')->update(['note' => 'current note']);
    DB::table('withdrawals')->where('public_id', $withdrawalPublicId)->update(['note' => 'current withdrawal']);

    $report = $importer->applyMissing();

    expect($report['payments']['existing'])->toBe(5)
        ->and($report['payments']['inserted'])->toBe(0)
        ->and(DB::table('payments')->where('public_id', 'LPAY0000000000000000000001')->value('note'))->toBe('current note')
        ->and(DB::table('withdrawals')->where('public_id', $withdrawalPublicId)->value('note'))->toBe('current withdrawal')
        ->and(DB::table('payments')->count())->toBe(5)
        ->and(DB::table('payment_transactions')->count())->toBe(3);
});

it('requires confirmation before applying the legacy billing import command', function (): void {
    $this->artisan('legacy:import-billing', [
        'source' => $this->legacyBillingSqlPath,
        '--apply' => true,
    ])
        ->expectsOutputToContain('PREVIEW')
        ->expectsConfirmation('Apply the legacy billing import?', 'no')
        ->expectsOutputToContain('Cancelled.')
        ->assertFailed();

    expect(DB::table('payments')->count())->toBe(0);

    $this->artisan('legacy:import-billing', [
        'source' => $this->legacyBillingSqlPath,
        '--apply' => true,
    ])
        ->expectsOutputToContain('PREVIEW')
        ->expectsConfirmation('Apply the legacy billing import?', 'yes')
        ->expectsOutputToContain('APPLIED')
        ->assertSuccessful();

    expect(DB::table('payments')->count())->toBe(5)
        ->and(DB::table('withdrawals')->count())->toBe(1);
});
