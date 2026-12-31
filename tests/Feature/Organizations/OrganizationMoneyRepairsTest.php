<?php

use App\Enums\OrganizationInvoiceStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Jobs\SendLicenceReviewAlertJob;
use App\Models\Organization;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationLicenceEntry;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\RefundRules;
use App\Services\Billing\CheckoutService;
use App\Services\Organizations\OrganizationAuditService;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo('2026-12-30 10:00:00');
    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'organizations.enabled' => true,
    ]);
    $this->seed([PlansSeeder::class, RolesAndPermissionsSeeder::class]);
    activeLocalPaymentProviders();
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();
    Bus::fake([SendLicenceReviewAlertJob::class]);
});

/**
 * What the release before the rows left of a transfer: the paid invoice, the payment without
 * an order and the lines of the audit.
 */
function repairsOldTransfer(bool $deferred = false, string $paidAt = '2026-11-23 09:00:00'): OrganizationSubscription
{
    test()->travelTo($paidAt);
    $school = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($school, 6);
    $licence->entries()->delete();
    OrganizationTestSupport::openInvoices();
    $quote = app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 6, OrganizationQuoteService::CHANNEL_INVOICE);
    $invoice = app(OrganizationInvoiceService::class)->issue($school, $licence, $quote, OrganizationInvoice::KIND_RENEWAL);
    $invoice->forceFill(['status' => OrganizationInvoiceStatus::Paid->value, 'paid_at' => now()])->save();
    repairsPayment($licence, 'organization-invoice:'.$invoice->number);
    $audit = app(OrganizationAuditService::class);
    $audit->record($school, $deferred ? 'invoice.licence_activation_deferred' : 'licence.renewed', null, null, $deferred
        ? ['invoice_id' => (int) $invoice->getKey(), 'licence_id' => (int) $licence->getKey(), 'reason' => 'seats_below_used']
        : ['licence_id' => (int) $licence->getKey()]);
    $audit->record($school, 'invoice.paid', null, null, ['invoice_id' => (int) $invoice->getKey()]);
    test()->travelTo('2026-12-30 10:00:00');

    return $licence;
}

function repairsPayment(OrganizationSubscription $licence, ?string $note): Payment
{
    $payment = (new Payment)->forceFill([
        'public_id' => 'PAY-OLD-'.Payment::query()->count(),
        'user_id' => $licence->organization->owner_user_id,
        'organization_subscription_id' => $licence->getKey(),
        'provider_id' => App\Models\PaymentProvider::query()->firstOrCreate(['code' => 'bank_transfer'], ['name' => 'Bank Transfer', 'is_active' => false])->getKey(),
        'amount_minor' => 119_400_000,
        'currency' => 'UZS',
        'status' => 'paid',
        'note' => $note,
        'paid_at' => now(),
    ]);
    $payment->save();

    return $payment;
}

function repairsCounted(): int
{
    return app(BillingInvariantMonitor::class)->snapshot()['organization_paid_without_active_licence'];
}

function repairsSuperadminSchool(string $status = 'suspended', bool $licensed = true): Organization
{
    $owner = User::factory()->create();
    $owner->assignRole(config('admin.roles.superadmin'));
    $school = OrganizationTestSupport::organization($owner->fresh());
    $licensed && OrganizationTestSupport::licence($school, 6);
    $school->forceFill(['status' => $status])->save();

    return $school;
}

function repairsForm(Organization $school): array
{
    return [
        'organization' => $school->uuid, 'seats' => 6, 'name' => 'School', 'type' => 'school', 'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor', 'contact_phone' => '+998901234567', 'payment_method' => 'click',
    ];
}

it('does not count a transfer an earlier release applied, whether its row is written or not', function (bool $adopted): void {
    $licence = repairsOldTransfer();

    if ($adopted) {
        $this->artisan('organizations:record-licence-entries', ['--write' => true])->assertExitCode(0);
        expect($licence->entries()->sole()->only('reason', 'payment_id'))->toBe(['reason' => OrganizationLicenceEntry::REASON_ADOPTED, 'payment_id' => null]);
    }

    expect(repairsCounted())->toBe(0);
    $this->artisan('organizations:record-licence-entries')->doesntExpectOutputToContain('not attached')->assertExitCode(0);
})->with(['row written' => true, 'no row yet' => false]);

it('counts a transfer an earlier release could not apply', function (bool $adopted): void {
    repairsOldTransfer(deferred: true);
    $adopted && $this->artisan('organizations:record-licence-entries', ['--write' => true])->assertExitCode(0);

    expect(repairsCounted())->toBe(1);
})->with(['row written' => true, 'no row yet' => false]);

it('counts a transfer that nothing says was applied', function (string $case): void {
    $licence = repairsOldTransfer();
    $note = Payment::query()->sole()->note;

    match ($case) {
        'no audit' => App\Models\OrganizationAuditLog::query()->where('action', 'invoice.paid')->delete(),
        'invoice of another licence' => repairsPayment(OrganizationTestSupport::licence(OrganizationTestSupport::organization(), 6), $note),
        'another number' => Payment::query()->update(['note' => $note.'9']),
        'no note' => Payment::query()->update(['note' => null]),
        'after the first row' => [
            $this->artisan('organizations:record-licence-entries', ['--write' => true])->assertExitCode(0),
            Payment::query()->update(['paid_at' => now()->addMinute()]),
        ],
    };

    expect(repairsCounted())->toBe(1);
})->with(['no audit', 'invoice of another licence', 'another number', 'no note', 'after the first row']);

it('opens no order for a suspended or closed school even when its head is a superadmin', function (string $status, string $key, bool $licensed): void {
    $school = repairsSuperadminSchool($status, $licensed);
    $text = __('organization.errors.'.$key, [], 'uz');
    $this->actingAs($school->owner);

    $this->get('/uz/checkout/team?organization='.$school->uuid)->assertOk()
        ->assertSee('data-purchase-refused', false)
        ->assertSee($text)
        ->assertDontSee('id="org-name"', false);
    $this->post('/uz/checkout/team', repairsForm($school))->assertSessionHasErrors(['seats' => $text]);

    if ($licensed) {
        $this->post('/uz/dashboard/organization/seats', ['organization' => $school->uuid, 'added_seats' => 1, 'payment_method' => 'click'])
            ->assertSessionHasErrors(['seats' => $text]);
        $this->get('/uz/dashboard/organization/billing?organization='.$school->uuid)->assertOk()->assertDontSee('data-pay-next-period', false);
    }

    expect(PaymentIntent::query()->count())->toBe(0)
        ->and($school->licences()->count())->toBe($licensed ? 1 : 0);
})->with([
    'suspended' => ['suspended', 'organization_suspended', true],
    'suspended, never had a licence' => ['suspended', 'organization_suspended', false],
    'closed' => ['closed', 'organization_closed', true],
]);

it('answers the quote for places of a suspended school with the same refusal', function (): void {
    $school = repairsSuperadminSchool();

    $this->actingAs($school->owner)
        ->getJson('/api/v1/organizations/'.$school->uuid.'/seats/quote?seats=1', [
            'User-Agent' => 'Pest Test Browser', 'X-Requested-With' => 'XMLHttpRequest', 'Origin' => config('app.url'), 'Referer' => config('app.url').'/uz/dashboard',
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'organization_suspended');

    expect(fn () => app(OrganizationLicenceService::class)->seatsQuote($school->latestLicence(), OrganizationTestSupport::teamPlan(), 1))
        ->toThrow(SeatConflictException::class, SeatConflictException::SCHOOL_SUSPENDED);
});

it('refuses an ordinary head of a suspended school as before', function (): void {
    $school = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($school, 6);
    $school->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($school->owner);

    $this->get('/uz/checkout/team?organization='.$school->uuid)->assertForbidden()->assertSee(__('organization.errors.organization_suspended', [], 'uz'));
    $this->post('/uz/checkout/team', repairsForm($school))->assertForbidden();
    $this->post('/uz/dashboard/organization/seats', ['organization' => $school->uuid, 'added_seats' => 1, 'payment_method' => 'click'])->assertForbidden();

    expect(PaymentIntent::query()->count())->toBe(0);
});

it('leaves our staff the held payment, the grant and the lifting of a suspension', function (): void {
    $school = repairsSuperadminSchool('active');
    $licence = $school->latestLicence();
    $plan = OrganizationTestSupport::teamPlan();
    $intent = app(CheckoutService::class)->createOrganizationIntent($school->owner, $licence, $plan, app(OrganizationQuoteService::class)->quote($plan, 6), 'click')['intent'];
    $school->forceFill(['status' => 'suspended'])->save();
    app(CheckoutService::class)->confirmPaid($intent, 'ext-1', []);
    $licences = app(OrganizationLicenceService::class);
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));

    expect($licences->decide($licence->entries()->awaitingDecision()->sole(), $staff->fresh(), true))->toBeTrue()
        ->and($licence->entries()->where('payment_id', $intent->payment->getKey())->sole()->applied_at)->not->toBeNull();

    $licences->grantByAdmin($school, $plan, 6, 12, $staff->fresh());
    expect($licence->entries()->whereNull('payment_id')->where('granted_by_admin_id', $staff->getKey())->exists())->toBeTrue();

    $this->actingAs($staff->fresh(), 'admin');
    Filament::setCurrentPanel('admin');
    Livewire::test(ListOrganizations::class)->callAction(TestAction::make('toggleSuspension')->table($school->fresh()));
    expect($school->fresh()->status)->toBe('active')
        ->and($licences->seatsQuote($licence->fresh(), $plan, 1)['added_seats'])->toBe(1);
});

it('promises receipts and not invoices while invoices are closed', function (string $locale, string $receipts): void {
    $read = fn () => $this->get('/'.$locale.'/pricing')->assertOk();

    $read()->assertSee($receipts)->assertDontSee(__('organization.pricing.console_features.invoices', [], $locale));

    OrganizationTestSupport::openInvoices();
    $read()->assertSee(__('organization.pricing.console_features.invoices', [], $locale));
})->with([
    ['uz', "To'lov cheklari"], ['en', 'Payment receipts'], ['ru', 'Чеки об оплате'], ['de', 'Zahlungsbelege'], ['es', 'Recibos de pago'],
]);

it('gives the payer of a licence the receipt of a Click payment', function (): void {
    Storage::fake('local');
    $school = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($school, 6);
    $plan = OrganizationTestSupport::teamPlan();
    $intent = app(CheckoutService::class)->createOrganizationIntent($school->owner, $licence, $plan, app(OrganizationQuoteService::class)->quote($plan, 6), 'click')['intent'];
    app(CheckoutService::class)->confirmPaid($intent, 'ext-1', []);
    $path = '/uz/payments/'.$intent->fresh()->payment->public_id.'/receipt';

    $this->actingAs($school->owner)->get('/uz/payments')->assertOk()->assertSee($path, false);
    $this->get($path)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertDownload();
});

it('hides the invoices of a school that has none while they are closed', function (string $case, bool $shown): void {
    $licence = $case === 'an old invoice' ? repairsOldTransfer() : OrganizationTestSupport::licence(OrganizationTestSupport::organization(), 6);
    app()->forgetInstance(App\Services\Organizations\OrganizationInvoiceAvailability::class);
    $case === 'open' && OrganizationTestSupport::openInvoices();

    $page = $this->actingAs($licence->organization->owner)->get('/uz/dashboard/organization/billing')->assertOk();
    $title = '>'.e(__('organization.console.billing.invoices', [], 'uz')).'</h2>';

    $shown ? $page->assertSee($title, false) : $page->assertDontSee($title, false)
        ->assertDontSee(__('organization.console.billing.invoices_empty_description', [], 'uz'));

    if ($case === 'an old invoice') {
        $page->assertSee(OrganizationInvoice::query()->sole()->number);
    }
})->with([['closed', false], ['an old invoice', true], ['open', true]]);

it('reads a deferred transfer with no row as undelivered, before and after it is returned', function (): void {
    $licence = repairsOldTransfer(deferred: true);
    $transfer = Payment::query()->sole();
    $earlier = repairsPayment($licence, null);
    $earlier->forceFill(['status' => 'refunded'])->save();

    expect(RefundRules::allowanceIsSpent($transfer))->toBeFalse()
        ->and(app(OrganizationLicenceService::class)->recoverUnrecorded())->toBe(1)
        ->and(RefundRules::allowanceIsSpent($transfer->fresh()))->toBeFalse();

    $licence->entries()->delete();
    $earlier->forceFill(['status' => 'paid'])->save();
    $transfer->forceFill(['status' => 'refunded'])->save();

    expect(RefundRules::allowanceIsSpent($earlier))->toBeFalse();
});

it('keeps an applied transfer with no row as a purchase of the school', function (): void {
    $licence = repairsOldTransfer();
    $transfer = Payment::query()->sole();
    $other = repairsPayment($licence, null);
    $other->forceFill(['status' => 'refunded'])->save();

    expect(RefundRules::allowanceIsSpent($transfer))->toBeTrue();

    $other->forceFill(['status' => 'paid'])->save();
    $transfer->forceFill(['status' => 'refunded'])->save();

    expect(RefundRules::allowanceIsSpent($other))->toBeTrue();
});
