<?php

use App\Filament\Resources\OrganizationInvoices\Pages\ListOrganizationInvoices;
use App\Models\OrganizationInvoice;
use App\Models\User;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
    OrganizationTestSupport::openInvoices();
    $this->seed(RolesAndPermissionsSeeder::class);

    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($staff->fresh(), 'admin');
    Filament::setCurrentPanel('admin');
});

it('warns the operator instead of announcing an active licence when the renewal is deferred', function (): void {
    $organization = OrganizationTestSupport::organization(User::factory()->create());
    $licence = OrganizationTestSupport::licence($organization, 10, ['seats_next' => 5]);
    $endsBefore = $licence->current_period_ends_at?->toIso8601String();

    $quote = app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 5, OrganizationQuoteService::CHANNEL_INVOICE);
    $invoice = app(OrganizationInvoiceService::class)->issue($organization, $licence, $quote, OrganizationInvoice::KIND_RENEWAL);

    $licence->forceFill(['seats_used' => 6])->save();

    Livewire::test(ListOrganizationInvoices::class)
        ->callAction(TestAction::make('markPaid')->table($invoice), ['payment_reference' => 'MT-940-DEFER'])
        ->assertHasNoActionErrors()
        ->assertNotified(Notification::make()
            ->warning()
            ->title(__('admin.organization_invoices.marked_paid_licence_deferred'))
            ->body(__('admin.organization_invoices.licence_deferred_body', [
                'reason' => __('organization.errors.seats_below_used', ['used' => 6]),
            ])));

    expect($licence->fresh()->current_period_ends_at?->toIso8601String())->toBe($endsBefore);
});

it('keeps the success toast when the licence activates', function (): void {
    $organization = OrganizationTestSupport::organization(User::factory()->create());
    $plan = OrganizationTestSupport::teamPlan();
    $quote = app(OrganizationQuoteService::class)->quote($plan, 5, OrganizationQuoteService::CHANNEL_INVOICE);
    $licence = app(OrganizationLicenceService::class)->createPending($organization, $plan, $quote, 'invoice');
    $invoice = app(OrganizationInvoiceService::class)->issue($organization, $licence, $quote);

    Livewire::test(ListOrganizationInvoices::class)
        ->callAction(TestAction::make('markPaid')->table($invoice), ['payment_reference' => 'MT-940-OK'])
        ->assertHasNoActionErrors()
        ->assertNotified(Notification::make()->success()->title(__('admin.organization_invoices.marked_paid')));

    expect($licence->fresh()->isUsable())->toBeTrue();
});
