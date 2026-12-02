<?php

use App\Filament\Resources\PaymentEvents\Pages\ListPaymentEvents;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Filament\Resources\WebhookEvents\Pages\ListWebhookEvents;
use App\Models\PaymentProvider;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Billing\RefundRequestTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    config()->set('broadcasting.default', 'null');
});

function providerTitleAdmin(string $locale): User
{
    $admin = User::factory()->admin()->create(['locale' => $locale]);
    $admin->assignRole(config('admin.roles.superadmin'));

    return $admin;
}

function providerTitleClickCardRow(): PaymentProvider
{
    return PaymentProvider::query()->create(['code' => 'click_card', 'name' => 'Click Card', 'is_active' => true]);
}

it('names the refund request method by its title in the admin language, not the provider row name', function (string $locale, string $title): void {
    providerTitleClickCardRow();
    RefundRequestTestSupport::pendingRequest(providerCode: 'click_card');

    $this->actingAs(providerTitleAdmin($locale), 'admin')
        ->get('/admin/refund-requests')
        ->assertOk()
        ->assertSee($title)
        ->assertDontSee('Click Card');
})->with([
    'uz' => ['uz', 'Click karta'],
    'en' => ['en', 'Click card'],
]);

it('falls back to the provider code on the admin refund requests list when the method has neither title nor row name', function (): void {
    PaymentProvider::query()->create(['code' => 'bank_transfer', 'name' => '', 'is_active' => false]);
    RefundRequestTestSupport::pendingRequest(providerCode: 'bank_transfer');

    $this->actingAs(providerTitleAdmin('uz'), 'admin')
        ->get('/admin/refund-requests')
        ->assertOk()
        ->assertSee('bank_transfer');
});

it('names the method of a recent payment on the admin user page by its title in the admin language', function (string $locale, string $title): void {
    providerTitleClickCardRow();
    ['user' => $payer] = RefundRequestTestSupport::scenario(providerCode: 'click_card');

    $this->actingAs(providerTitleAdmin($locale), 'admin')
        ->get('/admin/users/'.$payer->getKey())
        ->assertOk()
        ->assertSee($title)
        ->assertDontSee('Click Card');
})->with([
    'uz' => ['uz', 'Click karta'],
    'en' => ['en', 'Click card'],
]);

it('falls back to the headline of the provider code on the admin user page when the method has neither title nor row name', function (): void {
    PaymentProvider::query()->create(['code' => 'bank_transfer', 'name' => '', 'is_active' => false]);
    ['user' => $payer] = RefundRequestTestSupport::scenario(providerCode: 'bank_transfer');

    $this->actingAs(providerTitleAdmin('uz'), 'admin')
        ->get('/admin/users/'.$payer->getKey())
        ->assertOk()
        ->assertSee('Bank Transfer');
});

it('lists the provider filter options of every admin billing table by title, falling back to the row name', function (string $page): void {
    $clickCard = providerTitleClickCardRow();
    $paynet = PaymentProvider::query()->create(['code' => 'paynet', 'name' => 'PAYNET UZ', 'is_active' => true]);
    $bank = PaymentProvider::query()->create(['code' => 'bank_transfer', 'name' => 'Bank Transfer', 'is_active' => false]);
    $lemon = PaymentProvider::query()->where('code', 'lemon_squeezy')->sole();

    expect(PaymentProvider::query()->orderBy('id')->pluck('code')->all())->toBe(['lemon_squeezy', 'click_card', 'paynet', 'bank_transfer']);

    $expectedByLocale = [
        'uz' => [$bank->getKey() => 'Bank Transfer', $clickCard->getKey() => 'Click karta', $lemon->getKey() => 'Lemon Squeezy', $paynet->getKey() => 'Paynet'],
        'en' => [$bank->getKey() => 'Bank Transfer', $clickCard->getKey() => 'Click card', $lemon->getKey() => 'Lemon Squeezy', $paynet->getKey() => 'Paynet'],
    ];

    foreach ($expectedByLocale as $locale => $expected) {
        $this->actingAs(providerTitleAdmin($locale), 'admin');
        Filament::setCurrentPanel('admin');
        app()->setLocale($locale);

        $options = Livewire::test($page)->instance()->getTable()->getFilter('provider_id')->getOptions();

        expect($options)->toBe($expected);
    }
})->with([
    'payments' => [ListPayments::class],
    'payment events' => [ListPaymentEvents::class],
    'webhook events' => [ListWebhookEvents::class],
]);
