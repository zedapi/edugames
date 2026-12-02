<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\RelationManagers\SubscriptionsRelationManager;
use App\Models\Payment;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\RefundRules;
use App\Services\Billing\RefundService;
use App\Services\Billing\WithdrawalManagementService;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();

    $this->admin = User::factory()->create();
    $this->admin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($this->admin, 'admin');
    $this->actingAs($this->admin);

    Filament::setCurrentPanel(config('admin.panel.id'));
});

function ledgerPayment(User $user, string $providerCode, string $status, int $amountMinor, bool $synthetic = false): Payment
{
    $provider = PaymentProvider::query()->firstOrCreate(
        ['code' => $providerCode],
        ['name' => Str::headline($providerCode), 'is_active' => false],
    );

    return Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => 'UZS',
        'status' => $status,
        'is_synthetic' => $synthetic,
        'refunded_at' => $status === PaymentStatus::Refunded->value ? now() : null,
    ]);
}

it('leaves the lifetime refund allowance unspent when the only refunded row moved no money', function (Closure $priorRefund): void {
    $user = User::factory()->create();
    $priorRefund($user);
    $candidate = ledgerPayment($user, 'click', PaymentStatus::Paid->value, 2_900_000);

    expect(Payment::query()->where('user_id', $user->getKey())->where('status', PaymentStatus::Refunded)->count())->toBe(1)
        ->and(RefundRules::allowanceIsSpent($candidate))->toBeFalse();
})->with([
    'an admin grant with an amount reversed through the refund service' => [function (User $user): void {
        $subscription = app(AdminSubscriptionManagementService::class)->createForUser($user, [
            'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
            'status' => SubscriptionStatus::Active->value,
            'payment_amount' => '500',
        ]);
        $grant = Payment::query()->where('subscription_id', $subscription->getKey())->sole();

        expect((bool) $grant->is_synthetic)->toBeFalse();

        app(RefundService::class)->refund($grant, 'Reverse an admin grant.');
    }],
    'a synthetic row on a paying rail' => [fn (User $user) => ledgerPayment($user, 'click', PaymentStatus::Refunded->value, 2_900_000, synthetic: true)],
    'a zero-amount row on a paying rail' => [fn (User $user) => ledgerPayment($user, 'click', PaymentStatus::Refunded->value, 0)],
]);

it('still spends the lifetime refund allowance on a refunded row that moved money', function (): void {
    $user = User::factory()->create();
    ledgerPayment($user, 'click', PaymentStatus::Refunded->value, 2_900_000);
    $candidate = ledgerPayment($user, 'click', PaymentStatus::Paid->value, 2_900_000);

    expect(RefundRules::allowanceIsSpent($candidate))->toBeTrue();
});

it('records a zero-amount grant as synthetic, outside the withdrawable balance and the upgrade credit', function (): void {
    $user = User::factory()->create();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();

    $subscription = app(AdminSubscriptionManagementService::class)->createForUser($user, [
        'plan_id' => $plus->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'payment_amount' => 0,
    ]);
    $grant = Payment::query()->where('subscription_id', $subscription->getKey())->sole();
    $quote = app(CheckoutService::class)->quote(Plan::query()->where('code', 'vip')->firstOrFail(), $user, null, 'paynet');

    expect((bool) $grant->is_synthetic)->toBeTrue()
        ->and((int) $grant->amount_minor)->toBe(0)
        ->and(Payment::query()->whereKey($grant->getKey())->withdrawalBalanceEligible()->exists())->toBeFalse()
        ->and(app(WithdrawalManagementService::class)->availableBalance())->toBe(0)
        ->and($quote['proration_credit_minor'])->toBe(0)
        ->and($quote['change_type'])->toBe('upgrade_uncredited');
});

it('defaults the grant amount to zero after a plan is picked', function (): void {
    $target = User::factory()->create();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();

    $form = Livewire::test(ViewUser::class, ['record' => $target->getKey()])
        ->mountAction('grant_subscription');

    expect($form->get('mountedActions.0.data.payment_amount'))->not->toBeNull()->toEqual(0);

    $form->fillForm(['plan_id' => $plus->getKey()]);

    expect($form->get('mountedActions.0.data.payment_amount'))->not->toBeNull()->toEqual(0);
});

it('records a grant submitted without an amount as a synthetic zero entry on every grant form', function (Closure $grant): void {
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();

    $target = $grant($plus);
    $grantPayment = Payment::query()->where('user_id', $target->getKey())->sole();

    expect((int) $grantPayment->amount_minor)->toBe(0)
        ->and((bool) $grantPayment->is_synthetic)->toBeTrue()
        ->and(app(WithdrawalManagementService::class)->availableBalance())->toBe(0);
})->with([
    'the user page action' => [function (Plan $plan): User {
        $target = User::factory()->create();

        Livewire::test(ViewUser::class, ['record' => $target->getKey()])
            ->mountAction('grant_subscription')
            ->fillForm(['plan_id' => $plan->getKey(), 'status' => SubscriptionStatus::Active->value])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        return $target;
    }],
    'the users table action' => [function (Plan $plan): User {
        $target = User::factory()->create();

        Livewire::test(ListUsers::class)
            ->mountAction(TestAction::make('grant_subscription')->table($target))
            ->fillForm(['plan_id' => $plan->getKey(), 'status' => SubscriptionStatus::Active->value])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        return $target;
    }],
    'the subscriptions relation manager' => [function (Plan $plan): User {
        $target = User::factory()->create();

        Livewire::test(SubscriptionsRelationManager::class, ['ownerRecord' => $target, 'pageClass' => ViewUser::class])
            ->mountAction(TestAction::make('create')->table())
            ->fillForm(['plan_id' => $plan->getKey(), 'status' => SubscriptionStatus::Active->value])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        return $target;
    }],
    'the create user page' => [function (Plan $plan): User {
        publishLegalArchive();

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Granted Teacher',
                'username' => 'granted_teacher',
                'email' => 'granted-teacher@example.test',
                'password' => 'secret123',
                'roles' => Role::query()->where('name', config('admin.roles.user'))->value('id'),
                'subscription_enabled' => true,
            ])
            ->fillForm(['subscription_plan_id' => $plan->getKey(), 'subscription_status' => SubscriptionStatus::Active->value])
            ->call('create')
            ->assertHasNoFormErrors();

        return User::query()->where('email', 'granted-teacher@example.test')->sole();
    }],
]);

it('refuses a grant amount above the price of the plan currently picked', function (): void {
    $target = User::factory()->create();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $vip = Plan::query()->where('code', 'vip')->firstOrFail();

    expect((int) $vip->price_minor)->toBeGreaterThan((int) $plus->price_minor);

    Livewire::test(ViewUser::class, ['record' => $target->getKey()])
        ->mountAction('grant_subscription')
        ->fillForm(['plan_id' => $vip->getKey(), 'status' => SubscriptionStatus::Active->value])
        ->fillForm(['payment_amount' => Money::major((int) $vip->price_minor)])
        ->fillForm(['plan_id' => $plus->getKey()])
        ->callMountedAction()
        ->assertHasFormErrors(['payment_amount' => 'max']);

    expect(Payment::query()->where('user_id', $target->getKey())->count())->toBe(0)
        ->and($target->subscriptions()->count())->toBe(0);
});

it('hides the amount on the subscription edit form, which never writes a payment', function (): void {
    $target = User::factory()->create();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $subscription = app(AdminSubscriptionManagementService::class)->createForUser($target, [
        'plan_id' => $plus->getKey(),
        'status' => SubscriptionStatus::Active->value,
    ]);

    Livewire::test(SubscriptionsRelationManager::class, ['ownerRecord' => $target, 'pageClass' => ViewUser::class])
        ->mountAction(TestAction::make('edit')->table($subscription))
        ->assertSchemaComponentHidden('payment_amount', 'mountedActionSchema0')
        ->assertSchemaComponentVisible('plan_id', 'mountedActionSchema0');
});
