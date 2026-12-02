<?php

use App\Enums\OrganizationInvoiceStatus;
use App\Models\OrganizationBillingProfile;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
});

function issuedInvoice(int $seats = 5): array
{
    $organization = OrganizationTestSupport::organization();
    $plan = OrganizationTestSupport::teamPlan();
    $quote = app(OrganizationQuoteService::class)->quote($plan, $seats, 'invoice');

    $licence = app(OrganizationLicenceService::class)->createPending($organization, $plan, $quote, 'invoice');

    OrganizationBillingProfile::query()->create([
        'organization_id' => $organization->getKey(),
        'legal_name' => 'Test School LLC',
        'tin' => '123456789',
        'bank_name' => 'Test Bank',
        'bank_mfo' => '00123',
        'bank_account' => '20208000900000000001',
        'legal_address' => 'Toshkent, Chilonzor 1',
        'director_name' => 'Direktor',
        'contact_phone' => '+998901234567',
        'contact_email' => 'buh@example.test',
    ]);

    $invoice = app(OrganizationInvoiceService::class)->issue($organization, $licence, $quote);

    return [$organization, $licence, $invoice, $quote];
}

function invoiceStaff(): User
{
    test()->seed(RolesAndPermissionsSeeder::class);
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));

    return $staff->fresh();
}

// 14. markPaid is idempotent.
it('activates one licence and writes one revenue row however often the transfer is confirmed', function (): void {
    [$organization, $licence, $invoice] = issuedInvoice(5);

    $admin = invoiceStaff();
    $service = app(OrganizationInvoiceService::class);

    $service->markPaid($invoice, $admin, 'REF-1');
    $service->markPaid($invoice->refresh(), $admin, 'REF-2');
    $service->markPaid($invoice->refresh(), $admin, 'REF-3');

    $licence->refresh();

    expect($invoice->refresh()->status)->toBe(OrganizationInvoiceStatus::Paid)
        ->and($invoice->payment_reference)->toBe('REF-1')
        ->and($licence->status->value)->toBe('active')
        ->and(Payment::query()->where('organization_subscription_id', $licence->getKey())->count())->toBe(1)
        ->and(App\Models\OrganizationSubscription::query()->where('organization_id', $organization->getKey())->count())->toBe(1)
        ->and(Subscription::query()->where('organization_subscription_id', $licence->getKey())->count())->toBe(1)
        ->and($licence->seats_used)->toBe(1)
        // The lazily created bank-transfer rail stays closed: only `billing:open-rail` opens one.
        ->and((bool) App\Models\PaymentProvider::query()->where('code', 'bank_transfer')->value('is_active'))->toBeFalse();
});

it('stores the gross total as the charge and the derived split for the accountant', function (): void {
    [, , $invoice, $quote] = issuedInvoice(10);

    expect($invoice->total_minor)->toBe((int) $quote['total_gross_minor'])
        ->and($invoice->subtotal_minor + $invoice->vat_minor)->toBe($invoice->total_minor)
        ->and($invoice->unit_price_minor)->toBe(179_100 * 100)
        ->and($invoice->vat_rate_bp)->toBe(1200);
});

it('allocates invoice numbers from a counter instead of a row count', function (): void {
    [, , $first] = issuedInvoice(3);
    [, , $second] = issuedInvoice(3);

    $first->delete();
    [, , $third] = issuedInvoice(3);

    expect($first->number)->toBe('EG-'.now()->format('Y').'-000001')
        ->and($second->number)->toBe('EG-'.now()->format('Y').'-000002')
        ->and($third->number)->toBe('EG-'.now()->format('Y').'-000003');
});

it('streams the invoice documents only to an organization admin', function (): void {
    Storage::fake('local');

    [$organization, , $invoice] = issuedInvoice(3);
    $outsider = User::factory()->create();

    $this->actingAs($outsider)
        ->get('/uz/dashboard/organization/invoices/'.$invoice->uuid)
        ->assertForbidden();

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/invoices/'.$invoice->uuid.'?document=invoice')
        ->assertOk();

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/invoices/'.$invoice->uuid.'?document=contract')
        ->assertOk();
});

// A document rendered before the transfer cleared must never be served again as the
// paid act: the school files it for accounting.
it('renders the invoice document again once the transfer is confirmed', function (): void {
    Storage::fake('local');

    [, , $invoice] = issuedInvoice(3);
    $service = app(OrganizationInvoiceService::class);

    $beforePath = $service->documentPath($invoice, 'act', 'uz');

    $service->markPaid($invoice->refresh(), invoiceStaff(), 'REF-DOC-1');

    $afterPath = $service->documentPath($invoice->refresh(), 'act', 'uz');

    expect($afterPath)->not->toBe($beforePath)
        ->and(Storage::disk('local')->exists($beforePath))->toBeFalse()
        ->and(Storage::disk('local')->exists($afterPath))->toBeTrue();
});

it('refuses an unknown document name', function (): void {
    Storage::fake('local');

    [$organization, , $invoice] = issuedInvoice(3);

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/invoices/'.$invoice->uuid.'?document=../../secret')
        ->assertNotFound();
});

// SEC-17 of reports/full-audit/2026-09-24-security-02.md: the service authorizes the confirmation
// itself, so a second caller cannot activate a licence and write a paid row past the panel gate.
it('refuses to mark an invoice paid for a user without the payments permission', function (): void {
    [, , $invoice] = issuedInvoice(3);

    expect(fn () => app(OrganizationInvoiceService::class)->markPaid($invoice, User::factory()->create(), 'REF-NOPE'))
        ->toThrow(\Illuminate\Auth\Access\AuthorizationException::class);

    expect(OrganizationInvoiceStatus::normalize($invoice->fresh()->status))->not->toBe(OrganizationInvoiceStatus::Paid);
});
