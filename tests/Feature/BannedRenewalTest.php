<?php

use App\Filament\Resources\Users\Pages\ViewUser;
use App\Jobs\CancelProviderSubscription;
use App\Models\PaymentIntent;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Auth\AdminUserManagementService;
use App\Services\Billing\CheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Billing\SubscriptionQueueTestSupport;

uses(RefreshDatabase::class, SubscriptionQueueTestSupport::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->bootQueueScenario();
    $this->fakeClickPaidById();
    $this->openAdminPanel();
    config(['broadcasting.default' => 'null']);
});

it('switches renewal off on every row and requests one provider cancellation at the ban', function (): void {
    $user = User::factory()->create();
    $card = $this->cardRow($user, now()->subMonth(), now()->addHours(6));
    $provider = $this->cardRow($user, now()->subMonth(), now()->addMonth(), planCode: 'premium');
    LemonSqueezyTestSupport::linkProviderSubscription($provider->fresh(), 'sub-banned');
    $users = app(AdminUserManagementService::class);

    $users->setBanState($this->admin, $user, true);

    expect($card->fresh()->auto_renew)->toBeFalsy()
        ->and($provider->fresh()->provider_cancel_requested_at)->not->toBeNull();
    Queue::assertPushed(CancelProviderSubscription::class, 1);
    Queue::assertPushed(CancelProviderSubscription::class, fn (CancelProviderSubscription $job): bool => $job->subscriptionId === (int) $provider->getKey());

    $users->setBanState($this->admin, $user->fresh(), false);

    expect($card->fresh()->auto_renew)->toBeFalsy();
    Queue::assertPushed(CancelProviderSubscription::class, 1);
});

it('leaves a banned owner out of the due renewals', function (): void {
    $user = User::factory()->create();
    $this->cardRow($user, now()->subMonth(), now()->addHours(6));
    $user->forceFill(['is_ban' => true])->save();

    expect(app(CheckoutService::class)->subscriptionsDueForRenewal())->toBeEmpty();
});

it('charges nothing when the ban lands after the row was selected', function (): void {
    $user = User::factory()->create();
    $card = $this->cardRow($user, now()->subMonth(), now()->addHours(6));
    $selected = app(CheckoutService::class)->subscriptionsDueForRenewal();
    $user->forceFill(['is_ban' => true])->save();

    expect($selected->modelKeys())->toBe([$card->getKey()])
        ->and(app(CheckoutService::class)->chargeRenewal($selected->first()))->toBeFalse()
        ->and($this->cardCharges())->toBe(0)
        ->and(PaymentIntent::query()->where('user_id', $user->getKey())->count())->toBe(0)
        ->and(Subscription::query()->findOrFail($card->getKey())->renewal_claimed_period)->toBeNull();
});

it('says in the ban and unban dialogs what happens to automatic renewal', function (): void {
    $user = User::factory()->create();
    app()->setLocale('en');
    $dialog = fn (): string => (string) Livewire::test(ViewUser::class, ['record' => $user->getKey()])
        ->instance()
        ->getAction('toggle_ban')
        ->getModalDescription();

    expect($dialog())->toContain('Automatic renewal is also turned off.');

    app(AdminUserManagementService::class)->setBanState($this->admin, $user, true);
    app()->setLocale('en');

    expect($dialog())->toContain('Automatic renewal stays off.');
});

it('switches card renewal off at an admin delete and leaves it off after a restore', function (): void {
    $user = User::factory()->create();
    $card = $this->cardRow($user, now()->subMonth(), now()->addHours(6));
    $users = app(AdminUserManagementService::class);

    expect($card->fresh()->auto_renew)->toBeTruthy()
        ->and($users->softDeleteByAdmin($this->admin, $user))->toBeTrue()
        ->and($card->fresh()->auto_renew)->toBeFalsy();

    $users->restoreByAdmin($this->admin, User::withTrashed()->findOrFail($user->getKey()));

    expect(User::query()->find($user->getKey()))->not->toBeNull()
        ->and($card->fresh()->auto_renew)->toBeFalsy();
});
