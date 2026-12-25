<?php

use App\Filament\Resources\PaymentEvents\Pages\ListPaymentEvents;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Models\AdminAuditLog;
use App\Models\PaymentEvent;
use App\Models\User;
use App\Models\UserAuditLog;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('names the actions of the user journal in the language of the panel', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    $user = User::factory()->create();

    AdminAuditLog::query()->create(['actor_user_id' => $admin->getKey(), 'target_user_id' => $user->getKey(), 'action' => 'payment.purchase_resolved']);
    UserAuditLog::query()->create(['user_id' => $user->getKey(), 'actor_user_id' => $user->getKey(), 'action' => 'profile.account.delete_failed']);

    app()->setLocale('uz');
    Filament::setCurrentPanel(config('admin.panel.id'));
    $this->actingAs($admin, 'admin');
    $this->actingAs($admin);

    Livewire::test(ViewUser::class, ['record' => $user->getKey()])
        ->assertSee('Kutilayotgan karta to\'lovi hal qilindi')
        ->assertSee('Hisobni o\'chirish amalga oshmadi')
        ->assertDontSee('Payment Purchase Resolved')
        ->assertDontSee('Profile Account Delete Failed');
});

it('names the kinds of payment events in the language of the panel', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    PaymentEvent::query()->create(['event' => 'billing.checkout.charge_for_closed_account', 'severity' => 'error']);

    app()->setLocale('uz');
    Filament::setCurrentPanel(config('admin.panel.id'));
    $this->actingAs($admin, 'admin');
    $this->actingAs($admin);

    Livewire::test(ListPaymentEvents::class)
        ->assertCanSeeTableRecords(PaymentEvent::query()->get())
        ->assertTableColumnFormattedStateSet('event', 'Yopilgan hisob uchun to\'lov keldi', PaymentEvent::query()->sole());
});

it('has a name for every kind of payment event', function (string $locale): void {
    $named = array_keys(__('admin.payment_events.events', locale: $locale));

    expect(array_values(array_diff(PaymentEvent::EVENTS, $named)))->toBe([]);
})->with(['en', 'uz']);
