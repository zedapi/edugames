<?php

use App\Enums\OrganizationInvoiceStatus;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Models\AppSetting;
use App\Models\OrganizationBillingProfile;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\PaymentReceiptService;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
    OrganizationTestSupport::openInvoices();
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

it('confirms two invoices that carry the same bank reference', function (): void {
    [, $firstLicence, $first] = issuedInvoice(3);
    [, $secondLicence, $second] = issuedInvoice(3);

    $admin = invoiceStaff();
    $service = app(OrganizationInvoiceService::class);

    $service->markPaid($first, $admin, '15');
    $service->markPaid($second, $admin, '15');
    $service->markPaid($second->refresh(), $admin, '15');

    expect($first->refresh()->status)->toBe(OrganizationInvoiceStatus::Paid)
        ->and($second->refresh()->status)->toBe(OrganizationInvoiceStatus::Paid)
        ->and($first->payment_reference)->toBe('15')
        ->and($second->payment_reference)->toBe('15')
        ->and(Payment::query()->where('organization_subscription_id', $firstLicence->getKey())->count())->toBe(1)
        ->and(Payment::query()->where('organization_subscription_id', $secondLicence->getKey())->count())->toBe(1);
});

it('shows the bank reference as it was typed on the receipt and in the payments table', function (): void {
    [, $licence, $invoice] = issuedInvoice(3);
    $admin = invoiceStaff();

    app(OrganizationInvoiceService::class)->markPaid($invoice, $admin, 'MT-940/15');

    $payment = Payment::query()->where('organization_subscription_id', $licence->getKey())->firstOrFail();

    expect(app(PaymentReceiptService::class)->data($payment, 'uz')['providerReference'])->toBe('MT-940/15');

    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListPayments::class)
        ->searchTable('MT-940/15')
        ->assertCanSeeTableRecords([$payment])
        ->assertTableColumnStateSet('external_transaction_id', 'MT-940/15', $payment);
});

it('keeps showing and matching a payment stored with the bare bank reference', function (): void {
    [, $licence, $invoice] = issuedInvoice(3);
    $service = app(OrganizationInvoiceService::class);
    $admin = invoiceStaff();

    $service->markPaid($invoice, $admin, 'REF-OLD');

    $payment = Payment::query()->where('organization_subscription_id', $licence->getKey())->firstOrFail();
    $payment->forceFill(['external_transaction_id' => 'REF-OLD'])->save();

    $service->markPaid($invoice->refresh(), $admin, 'REF-OLD');

    expect(app(PaymentReceiptService::class)->data($payment->refresh(), 'uz')['providerReference'])->toBe('REF-OLD')
        ->and(Payment::query()->where('organization_subscription_id', $licence->getKey())->count())->toBe(1);
});

it('stores the longest bank reference the form accepts without losing a character', function (): void {
    [, $licence, $invoice] = issuedInvoice(3);
    $reference = str_repeat('я', 120);

    app(OrganizationInvoiceService::class)->markPaid($invoice, invoiceStaff(), $reference);

    $payment = Payment::query()->where('organization_subscription_id', $licence->getKey())->firstOrFail();

    expect(mb_strlen((string) $payment->external_transaction_id))->toBeLessThanOrEqual(255)
        ->and(OrganizationInvoiceService::typedReference($payment))->toBe($reference);
});

it('starts the yearly invoice counter at one and keeps a single counter row', function (): void {
    $this->travelTo('2031-01-02 10:00:00');

    [, , $first] = issuedInvoice(3);
    [, , $second] = issuedInvoice(3);

    $counter = AppSetting::query()->where('group', 'organizations')->where('key', 'org_invoice_seq_2031')->get();

    expect($first->number)->toBe('EG-2031-000001')
        ->and($second->number)->toBe('EG-2031-000002')
        ->and($counter)->toHaveCount(1)
        ->and($counter->first()->value)->toBe(2)
        ->and($counter->first()->type)->toBe('integer')
        ->and($counter->first()->created_at)->not->toBeNull();
});

// SQLite has no row locks, so the other writer is played by a row that appears right after the first counter lookup.
it('issues an invoice when another writer creates the yearly counter at the same moment', function (): void {
    $this->travelTo('2031-01-02 10:00:00');
    $appeared = false;

    DB::listen(function (QueryExecuted $query) use (&$appeared): void {
        if ($appeared || ! str_starts_with($query->sql, 'select') || ! in_array('org_invoice_seq_2031', $query->bindings, true)) {
            return;
        }

        $appeared = true;
        DB::table('app_settings')->insert([
            'group' => 'organizations',
            'key' => 'org_invoice_seq_2031',
            'type' => 'integer',
            'value' => '1',
        ]);
    });

    [, , $invoice] = issuedInvoice(3);

    expect($appeared)->toBeTrue()
        ->and($invoice->number)->toBe('EG-2031-000002');
});
