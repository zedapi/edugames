<?php

use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\RelationManagers\SubscriptionsRelationManager;
use App\Filament\Resources\Withdrawals\Pages\CreateWithdrawal;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Billing\WithdrawalManagementService;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.payments.settlement.no_fee_codes', ['', 'manual_test']);
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();

    $this->admin = User::factory()->create();
    $this->admin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($this->admin, 'admin');
    $this->actingAs($this->admin);

    Filament::setCurrentPanel(config('admin.panel.id'));
});

function capturedRevenue(User $user, int $amountMinor): void
{
    Payment::query()->create([
        'public_id' => 'PAY-ADMIN-FORM-'.uniqid(),
        'user_id' => $user->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);
}

it('stores the withdrawal amount entered in the admin form converted to minor units exactly once', function (): void {
    capturedRevenue($this->admin, 50_000_000);

    Livewire::test(CreateWithdrawal::class)
        ->fillForm([
            'amount_minor' => 2900,
            'status' => Withdrawal::STATUS_PENDING,
            'destination_type' => Withdrawal::DESTINATION_BANK_CARD,
            'destination_label' => 'Primary corporate card',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect((int) Withdrawal::query()->sole()->amount_minor)->toBe(290_000);
});

it('shows the available balance in major units on the withdrawal form', function (): void {
    capturedRevenue($this->admin, 50_000_000);

    Livewire::test(CreateWithdrawal::class)
        ->assertSee('500 000 UZS')
        ->assertDontSee('50 000 000 UZS');
});

it('reports the available balance in major units when the service rejects an oversized withdrawal', function (): void {
    capturedRevenue($this->admin, 50_000_000);

    try {
        app(WithdrawalManagementService::class)->create($this->admin, [
            'amount_minor' => '900000',
            'status' => Withdrawal::STATUS_PENDING,
            'destination_type' => Withdrawal::DESTINATION_BANK_CARD,
            'destination_label' => 'Primary corporate card',
        ]);

        $this->fail('An oversized withdrawal must be rejected.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['amount_minor'][0] ?? '')
            ->toContain('500 000 UZS')
            ->not->toContain('50 000 000 UZS');
    }
});

it('records the granted subscription payment at the plan price exactly once', function (): void {
    $target = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    Livewire::test(SubscriptionsRelationManager::class, [
        'ownerRecord' => $target,
        'pageClass' => ViewUser::class,
    ])
        ->callAction(TestAction::make('create')->table(), [
            'plan_id' => $plan->getKey(),
            'status' => 'active',
            'payment_amount' => Money::major((int) $plan->price_minor),
        ])
        ->assertHasNoFormErrors();

    expect((int) Payment::query()->where('user_id', $target->getKey())->sole()->amount_minor)
        ->toBe((int) $plan->price_minor);
});

/**
 * ARCH-05 (`reports/full-audit/2026-09-28-audit.md`): the form field is read-only, which binds
 * no caller that posts its own payload. The service accepts anything from nothing to the plan
 * price (owner ruling 2026-09-28) and records no revenue above it.
 */
it('refuses a granted subscription payment above the plan price at the service boundary', function (int $overMinor): void {
    $target = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    try {
        app(\App\Services\Billing\AdminSubscriptionManagementService::class)->createForUser($target, [
            'plan_id' => $plan->getKey(),
            'status' => 'active',
            'payment_amount' => Money::major((int) $plan->price_minor + $overMinor),
        ]);

        $this->fail('An amount above the plan price must be refused.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('payment_amount');
    }

    expect(Payment::query()->where('user_id', $target->getKey())->count())->toBe(0)
        ->and($target->subscriptions()->count())->toBe(0);
})->with([
    'one unit over' => [100],
    'a hundred times over' => [99 * 100_000_000],
]);

it('still records a granted subscription payment anywhere from nothing to the plan price', function (string $major, int $expectedMinor, bool $synthetic): void {
    $target = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    expect((int) $plan->price_minor)->toBe(4_800_000);

    app(\App\Services\Billing\AdminSubscriptionManagementService::class)->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'payment_amount' => $major,
    ]);

    $payment = Payment::query()->where('user_id', $target->getKey())->sole();

    expect($target->subscriptions()->count())->toBe(1)
        ->and((int) $payment->amount_minor)->toBe($expectedMinor)
        ->and((bool) $payment->is_synthetic)->toBe($synthetic);
})->with([
    'nothing' => ['0', 0, true],
    'five hundred' => ['500', 50_000, false],
    'the plan price' => ['48000', 4_800_000, false],
]);
