<?php

use App\Services\Billing\RefundService;
use App\Services\Billing\AdminPaymentAnalyticsService;
use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Jobs\SendLicenceReviewAlertJob;
use App\Jobs\SendPaymentReceiptEmailJob;
use App\Models\AdminAuditLog;
use App\Models\Organization;
use App\Models\OrganizationAuditLog;
use App\Models\OrganizationLicenceEntry;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\PaymentProvider;
use App\Models\PaymentReceipt;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentReceiptMailService;
use App\Services\Billing\PaymentReceiptService;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\OrganizationLicenceLedger;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\ReceivedMoney;
use App\Services\Organizations\SeatCapacityService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-29 10:00:00'));
    config()->set('organizations.enabled', true);
    $this->seed([PlansSeeder::class, RolesAndPermissionsSeeder::class]);
    activeLocalPaymentProviders();
    Bus::fake([SendLicenceReviewAlertJob::class]);
    Filament::setCurrentPanel('admin');
});

const OFFSITE_YEAR = 6 * 19_900_000;

function offsiteStaff(?array $permissions = null): User
{
    $staff = User::factory()->create();
    $permissions === null
        ? $staff->assignRole(config('admin.roles.superadmin'))
        : $staff->givePermissionTo([config('admin.permissions.admin_access'), ...array_map(fn (string $key): string => config('admin.permissions.'.$key), $permissions)]);
    test()->actingAs($staff->fresh(), 'admin');

    return $staff->fresh();
}

function offsiteMoney(int|string $soum = 1_194_000, string $via = 'bank', string $day = '2026-12-29', ?string $reference = 'MT-1'): ReceivedMoney
{
    return ReceivedMoney::entered($soum, $via, $day, $reference);
}

function offsiteGrant(Organization $school, User $staff, int $months = 12, ?ReceivedMoney $money = null, ?string $window = null, bool &$repeated = false): OrganizationSubscription
{
    return app(OrganizationLicenceService::class)->grantByAdmin($school, OrganizationTestSupport::teamPlan(), 6, $months, $staff, $window, $money, $repeated);
}

/**
 * @return array{school: Organization, staff: User, licence: OrganizationSubscription, entry: OrganizationLicenceEntry}
 */
function offsiteLicence(): array
{
    test()->travelTo(Carbon::parse('2026-12-27 15:00:00'));
    $staff = offsiteStaff();
    $school = OrganizationTestSupport::organization();
    $licence = offsiteGrant($school, $staff);
    test()->travelTo(Carbon::parse('2026-12-29 10:00:00'));

    return ['school' => $school, 'staff' => $staff, 'licence' => $licence->fresh(), 'entry' => $licence->entries()->sole()];
}

it('writes one paid payment with a grant, on the day the money came', function (): void {
    $staff = offsiteStaff();
    $school = OrganizationTestSupport::organization();
    $licence = offsiteGrant($school, $staff, money: offsiteMoney());
    $payment = Payment::query()->sole();
    $entry = $licence->entries()->sole();

    expect($payment->only(['user_id', 'organization_subscription_id', 'seats', 'amount_minor', 'currency', 'is_synthetic']))->toBe([
        'user_id' => $school->owner_user_id,
        'organization_subscription_id' => $licence->getKey(),
        'seats' => 6,
        'amount_minor' => OFFSITE_YEAR,
        'currency' => 'UZS',
        'is_synthetic' => false,
    ])
        ->and($payment->status->value)->toBe('paid')
        ->and($payment->provider->code)->toBe('bank_transfer')
        ->and($payment->provider->is_active)->toBeFalse()
        ->and($payment->fee_minor)->toBe(0)
        ->and([$payment->paid_at->toDateTimeString(), $payment->created_at->toDateTimeString(), $payment->updated_at->toDateTimeString()])->toBe(array_fill(0, 3, '2026-12-29 00:00:00'))
        ->and($entry->payment_id)->toBe($payment->getKey())
        ->and($entry->granted_by_admin_id)->toBe($staff->getKey())
        ->and($entry->received_via)->toBe('bank')
        ->and($payment->note)->not->toContain('bank')->not->toContain('MT-1')
        ->and(OrganizationInvoiceService::typedReference($payment))->toBe('MT-1');
});

it('enters money for a licence already on and moves no seat, no date and no status', function (): void {
    ['school' => $school, 'staff' => $staff, 'licence' => $licence, 'entry' => $entry] = offsiteLicence();
    $before = $licence->getAttributes();
    $rowBefore = $entry->getAttributes();

    $payment = app(OrganizationLicenceService::class)->enterPaymentFor($school, $entry->getKey(), offsiteMoney(day: '2026-12-27'), $staff);
    $row = $entry->fresh();

    expect($licence->fresh()->getAttributes())->toBe($before)
        ->and(array_diff_assoc($row->getAttributes(), $rowBefore))->toHaveKeys(['payment_id', 'received_via'])
        ->and(array_diff_key(array_diff_assoc($row->getAttributes(), $rowBefore), array_flip(['payment_id', 'received_via', 'updated_at'])))->toBe([])
        ->and($row->payment_id)->toBe($payment->getKey())
        ->and($row->granted_by_admin_id)->toBe($staff->getKey())
        ->and($payment->fresh()->created_at->toDateTimeString())->toBe('2026-12-27 00:00:00');
});

it('moves the revenue of the month the money came in', function (): void {
    ['school' => $school, 'staff' => $staff, 'entry' => $entry] = offsiteLicence();
    $this->travelTo(Carbon::parse('2027-01-05 10:00:00'));
    app(OrganizationLicenceService::class)->enterPaymentFor($school, $entry->getKey(), offsiteMoney(day: '2026-12-27'), $staff);

    $sales = function (string $moment) use ($staff): array {
        Cache::flush();
        $this->travelTo(Carbon::parse($moment));

        return app(AdminDashboardAnalyticsService::class)->sales($staff, 'UZS');
    };

    expect($sales('2027-01-05 10:00:00'))->toMatchArray(['month_amount_minor' => 0, 'total_amount_minor' => OFFSITE_YEAR])
        ->and($sales('2026-12-31 10:00:00'))->toMatchArray(['month_amount_minor' => OFFSITE_YEAR, 'month_count' => 1]);
});

it('writes nothing for an empty sum and a zero', function (int|string|null $sum): void {
    $staff = offsiteStaff();
    $school = OrganizationTestSupport::organization();
    $licence = offsiteGrant($school, $staff, money: ReceivedMoney::entered($sum, 'bank', '2026-12-29', 'MT-1'));

    expect($licence->isUsable())->toBeTrue()
        ->and(Payment::query()->count())->toBe(0)
        ->and($licence->entries()->sole()->payment_id)->toBeNull();
})->with(['empty' => '', 'none' => null, 'zero' => 0, 'typed zero' => '0']);

it('adds nothing for a second window and a second entry of cash and says so', function (): void {
    $staff = offsiteStaff();
    $school = OrganizationTestSupport::organization();
    $repeated = false;
    offsiteGrant($school, $staff, money: offsiteMoney(via: 'cash'), window: 'window-1', repeated: $repeated);
    expect($repeated)->toBeFalse();
    $licence = offsiteGrant($school, $staff, money: offsiteMoney(via: 'cash'), window: 'window-1', repeated: $repeated);

    expect($repeated)->toBeTrue()
        ->and(app(OrganizationLicenceService::class)->enterPaymentFor($school, $licence->entries()->sole()->getKey(), offsiteMoney(via: 'cash'), $staff))->toBeNull()
        ->and(Payment::query()->count())->toBe(1)
        ->and(OrganizationInvoiceService::typedReference(Payment::query()->sole()))->toBe('');
});

it('keeps two payments with one reference, or with none, apart', function (string $via): void {
    $staff = offsiteStaff();

    foreach ([1, 2] as $ignored) {
        offsiteGrant(OrganizationTestSupport::organization(), $staff, money: offsiteMoney(via: $via));
    }

    expect(Payment::query()->count())->toBe(2);
})->with(['bank', 'cash']);

it('accepts at most the price of the months given', function (int $months, int $soum, bool $accepted): void {
    $staff = offsiteStaff();
    $school = OrganizationTestSupport::organization();
    $grant = fn () => offsiteGrant($school, $staff, $months, offsiteMoney($soum));

    if (! $accepted) {
        expect($grant)->toThrow(ValidationException::class)
            ->and(OrganizationLicenceEntry::query()->count())->toBe(0)
            ->and(Payment::query()->count())->toBe(0)
            ->and($school->fresh()->currentLicence())->toBeNull();

        return;
    }

    $grant();
    expect(Payment::query()->sole()->amount_minor)->toBe($soum * 100)
        ->and(app(OrganizationLicenceService::class)->grantPriceMinor(OrganizationTestSupport::teamPlan(), 6, $months))->toBeGreaterThanOrEqual($soum * 100);
})->with([
    'the price of a year' => [12, 1_194_000, true],
    'above the price of a year' => [12, 1_194_001, false],
    'a discount' => [12, 900_000, true],
    'twice the year for two years' => [24, 2_388_000, true],
    'above two years' => [24, 2_388_001, false],
    'above one month' => [1, 99_501, false],
]);

it('refuses a day in the future or more than ninety days before the period, read in Tashkent', function (string $day, bool $accepted): void {
    ['school' => $school, 'staff' => $staff, 'entry' => $entry] = offsiteLicence();
    $this->travelTo(Carbon::parse('2026-12-29 00:30:00', 'Asia/Tashkent'));
    $enter = fn () => app(OrganizationLicenceService::class)->enterPaymentFor($school, $entry->getKey(), offsiteMoney(day: $day), $staff);

    $accepted ? $enter() : expect($enter)->toThrow(ValidationException::class);

    expect(Payment::query()->count())->toBe($accepted ? 1 : 0);
})->with([
    'the day it began' => ['2026-12-27', true],
    'today' => ['2026-12-29', true],
    'tomorrow' => ['2026-12-30', false],
    'the day before' => ['2026-12-26', true],
    'ninety days before' => ['2026-09-28', true],
    'ninety-one days before' => ['2026-09-27', false],
]);

it('takes with the grant the money that came the day before, in its own month', function (): void {
    $staff = offsiteStaff();
    $school = OrganizationTestSupport::organization();
    $this->travelTo(Carbon::parse('2027-01-01 09:00:00'));
    offsiteGrant($school, $staff, money: offsiteMoney(day: '2026-12-31'));

    expect(Payment::query()->sole()->created_at->toDateTimeString())->toBe('2026-12-31 00:00:00')
        ->and($school->fresh()->currentLicence()->entries()->sole()->starts_at->toDateString())->toBe('2027-01-01');

    $sales = function (string $moment) use ($staff): int {
        Cache::flush();
        $this->travelTo(Carbon::parse($moment));

        return app(AdminDashboardAnalyticsService::class)->sales($staff, 'UZS')['month_amount_minor'];
    };

    expect($sales('2027-01-02 10:00:00'))->toBe(0)
        ->and($sales('2026-12-31 10:00:00'))->toBe(OFFSITE_YEAR);
});

it('takes money for a year ahead from the earlier of the licence and ninety days before the year', function (string $day, bool $accepted): void {
    ['school' => $school, 'staff' => $staff] = offsiteLicence();
    $grant = fn () => offsiteGrant($school, $staff, money: offsiteMoney(day: $day));

    $accepted ? $grant() : expect($grant)->toThrow(ValidationException::class);

    expect(Payment::query()->count())->toBe($accepted ? 1 : 0);
})->with(['the day the licence began' => ['2026-12-27', true], 'the day before it' => ['2026-12-26', false]]);

it('refuses a sum, a day or a way that says nothing', function (mixed $sum, ?string $via, ?string $day): void {
    expect(fn () => ReceivedMoney::entered($sum, $via, $day, null))->toThrow(ValidationException::class);
})->with([
    'below zero' => [-5, 'bank', '2026-12-29'],
    'letters' => ['abc', 'bank', '2026-12-29'],
    'no way' => [100, null, '2026-12-29'],
    'an unknown way' => [100, 'click', '2026-12-29'],
    'no day' => [100, 'cash', null],
]);

it('lets only staff who manage payments enter a sum and keeps the free grant for the rest', function (): void {
    $staff = offsiteStaff(['payments_view', 'subscriptions_manage']);
    $school = OrganizationTestSupport::organization();

    expect(fn () => offsiteGrant($school, $staff, money: offsiteMoney()))->toThrow(AuthorizationException::class)
        ->and(OrganizationLicenceEntry::query()->count())->toBe(0);

    Livewire::test(ListOrganizations::class)
        ->mountAction(TestAction::make('grantLicence')->table($school))
        ->assertMountedActionModalDontSee(__('admin.organizations.received_sum'))
        ->fillForm(['seats' => 6, 'duration_months' => 12, 'received_sum' => 1_194_000, 'received_via' => 'cash', 'received_on' => '2026-12-29'])
        ->callMountedAction()
        ->assertHasNoFormErrors();
    $entry = $school->fresh()->currentLicence()->entries()->sole();

    expect($entry->payment_id)->toBeNull()
        ->and(fn () => app(OrganizationLicenceService::class)->enterPaymentFor($school, $entry->getKey(), offsiteMoney(), $staff))->toThrow(AuthorizationException::class)
        ->and(Payment::query()->count())->toBe(0);

    Livewire::test(ViewOrganization::class, ['record' => $school->getRouteKey()])->assertActionHidden('enterPayment');
});

it('takes the money in the window of a grant', function (): void {
    offsiteStaff();
    $school = OrganizationTestSupport::organization();
    $form = ['plan_id' => OrganizationTestSupport::teamPlan()->getKey(), 'seats' => 6, 'duration_months' => 12, 'grant_key' => 'window-1'];
    $grant = fn (array $money) => Livewire::test(ListOrganizations::class)
        ->callAction(TestAction::make('grantLicence')->table($school), data: $form + $money);

    $grant(['received_sum' => 1_194_001, 'received_via' => 'bank', 'received_on' => '2026-12-29'])
        ->assertNotified(__('admin.organizations.licence_not_granted'));
    expect(OrganizationLicenceEntry::query()->count())->toBe(0);

    $grant(['received_sum' => 1_000_000])->assertHasFormErrors(['received_via', 'received_on']);
    $grant(['received_sum' => 1_000_000, 'received_via' => 'bank', 'received_on' => '2026-12-29', 'received_reference' => 'MT-7'])
        ->assertHasNoFormErrors()
        ->assertNotified(__('admin.organizations.licence_granted'));
    $grant(['extend' => true, 'received_sum' => 1_000_000, 'received_via' => 'bank', 'received_on' => '2026-12-29'])
        ->assertNotified(__('admin.organizations.licence_already_granted'));

    expect(Payment::query()->sole()->amount_minor)->toBe(100_000_000);

    Livewire::test(ListPayments::class)
        ->assertTableColumnStateSet('external_transaction_id', 'MT-7', Payment::query()->sole())
        ->assertTableColumnStateSet('fee_minor', 0, Payment::query()->sole())
        ->assertTableColumnStateSet('net_minor', 100_000_000, Payment::query()->sole());
});

it('names our own rail, takes no fee on it and says that we return the money ourselves', function (string $locale, string $label, string $reason): void {
    offsiteGrant(OrganizationTestSupport::organization(), offsiteStaff(), money: offsiteMoney());
    app()->setLocale($locale);
    $payment = Payment::query()->sole();
    $rail = app(AdminPaymentAnalyticsService::class)->providers(Payment::query(), 'UZS')->firstWhere('code', 'bank_transfer');

    expect($rail['name'])->toBe($label)
        ->and($rail['fee_unknown'])->toBeFalse()
        ->and((float) $rail['fee_amount'])->toBe(0.0)
        ->and($rail['net_amount'])->toBe($rail['paid_amount']);

    app(RefundService::class)->refund($payment, 'refund');

    Livewire::test(ListPayments::class)
        ->assertSee($label)
        ->assertDontSee('Bank Transfer')
        ->assertTableColumnStateSet('refund_review_reason', $reason, $payment->fresh());
    expect(data_get($payment->transactions()->sole()->payload, 'gateway.review_reason'))->toBe('provider_not_supported');
})->with([
    ['uz', 'Bank yoki naqd pul', "Pulni o'zimiz qaytaramiz, so'ng shu yerda belgilaymiz"],
    ['en', 'Bank or cash', 'We return the money ourselves, then record it here'],
]);

it('offers the separate entry only for a period our staff gave and nobody paid for', function (): void {
    ['school' => $school, 'staff' => $staff, 'entry' => $entry] = offsiteLicence();
    $page = fn () => Livewire::test(ViewOrganization::class, ['record' => $school->getRouteKey()]);
    $licences = app(OrganizationLicenceService::class);

    $intent = app(CheckoutService::class)->createOrganizationIntent($school->owner, $school->currentLicence(), OrganizationTestSupport::teamPlan(), app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 6), 'click')['intent'];
    app(CheckoutService::class)->confirmPaid($intent, 'ext-1', []);
    $bought = $intent->fresh()->payment->licenceEntries()->sole();

    expect($licences->entriesWithoutPayment($school->fresh())->pluck('id')->all())->toBe([$entry->getKey()])
        ->and(fn () => $licences->enterPaymentFor($school, $bought->getKey(), offsiteMoney(), $staff))->toThrow(ValidationException::class);

    $page()->assertActionVisible('enterPayment')
        ->callAction('enterPayment', data: ['entry_id' => $entry->getKey(), 'received_sum' => 0])
        ->assertNotified(__('admin.organizations.received_sum_empty'));
    expect($entry->fresh()->payment_id)->toBeNull();

    $page()->callAction('enterPayment', data: ['entry_id' => $entry->getKey(), 'received_sum' => 1_194_000, 'received_via' => 'cash', 'received_on' => '2026-12-27'])
        ->assertHasNoFormErrors()
        ->assertNotified(__('admin.organizations.payment_entered'));

    expect($entry->fresh()->payment->created_at->toDateString())->toBe('2026-12-27');
    $page()->assertActionHidden('enterPayment');

    $other = OrganizationTestSupport::organization();
    offsiteGrant($other, $staff);
    expect(fn () => $licences->enterPaymentFor($school, $other->currentLicence()->entries()->sole()->getKey(), offsiteMoney(), $staff))->toThrow(ValidationException::class);
});

it('lets our staff name the period when several wait for money', function (): void {
    ['school' => $school, 'staff' => $staff, 'entry' => $entry] = offsiteLicence();
    offsiteGrant($school, $staff);
    $ahead = OrganizationLicenceEntry::query()->latest('id')->first();

    Livewire::test(ViewOrganization::class, ['record' => $school->getRouteKey()])
        ->mountAction('enterPayment')
        ->assertActionDataSet(['entry_id' => null])
        ->fillForm(['entry_id' => $ahead->getKey(), 'received_sum' => 1_194_000])
        ->fillForm(['received_via' => 'cash', 'received_on' => '2026-12-28'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($ahead->fresh()->payment_id)->not->toBeNull()
        ->and($entry->fresh()->payment_id)->toBeNull();
});

it('takes the money of a licence given before its row was written', function (): void {
    $staff = offsiteStaff();
    $school = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($school, 6, [
        'granted_by_admin_id' => $staff->getKey(),
        'total_price_minor' => OFFSITE_YEAR,
        'starts_at' => Carbon::parse('2026-12-27 15:00:00'),
        'current_period_starts_at' => Carbon::parse('2026-12-27 15:00:00'),
        'current_period_ends_at' => Carbon::parse('2027-12-27 15:00:00'),
    ]);
    $licences = app(OrganizationLicenceService::class);

    expect($licences->entriesWithoutPayment($school))->toBeEmpty();

    $this->artisan('organizations:record-licence-entries', ['--write' => true])->assertSuccessful();
    $entry = $licences->entriesWithoutPayment($school)->sole();
    $payment = $licences->enterPaymentFor($school, $entry->getKey(), offsiteMoney(day: '2026-12-27'), $staff);

    expect($payment->amount_minor)->toBe(OFFSITE_YEAR)
        ->and($entry->fresh()->reason)->toBe(OrganizationLicenceEntry::REASON_ADOPTED);
});

it('neither lists the payment to the payer nor makes a receipt for it', function (): void {
    $staff = offsiteStaff();
    $school = OrganizationTestSupport::organization();
    offsiteGrant($school, $staff, money: offsiteMoney());
    $payment = Payment::query()->sole();
    $listed = Payment::query()->create(['public_id' => 'PAY-20261229-ABCDEF12', 'user_id' => $school->owner_user_id, 'amount_minor' => 100, 'currency' => 'UZS', 'status' => 'paid', 'provider_id' => $payment->provider_id]);

    $this->actingAs($school->owner)->get('/uz/payments')->assertOk()
        ->assertViewHas('payments', fn ($payments): bool => $payments->modelKeys() === [$listed->getKey()]);
    $this->actingAs($school->owner)->get('/uz/payments/'.$payment->public_id.'/receipt')->assertNotFound();

    $mailer = Mockery::mock(PaymentReceiptMailService::class);
    $mailer->shouldNotReceive('send');
    app()->instance(PaymentReceiptMailService::class, $mailer);
    dispatch_sync(new SendPaymentReceiptEmailJob($payment->getKey()));

    expect(PaymentReceipt::query()->where('payment_id', $payment->getKey())->count())->toBe(0);
});

it('takes back only what the money paid for once the refund is settled by hand', function (): void {
    ['school' => $school, 'staff' => $staff, 'licence' => $licence, 'entry' => $free] = offsiteLicence();
    offsiteGrant($school, $staff, money: offsiteMoney(600_000, day: '2026-12-29'));
    $payment = Payment::query()->sole();
    $paid = $payment->licenceEntries()->sole();

    Livewire::test(ListPayments::class)
        ->assertTableActionHidden('settle_licence_refund', $payment)
        ->callTableAction('refund', $payment, data: ['reason' => 'The school asked for its money back'])
        ->assertHasNoTableActionErrors();

    expect($payment->fresh()->status->value)->toBe('paid')
        ->and($paid->fresh()->status)->toBe(OrganizationLicenceEntry::STATUS_APPLIED)
        ->and(PaymentTransaction::query()->where('type', 'refund')->sole()->status)->toBe('pending_manual_review');

    Livewire::test(ListPayments::class)
        ->callTableAction('settle_licence_refund', $payment->fresh(), data: ['reference' => 'MT-BACK-1'])
        ->assertHasNoTableActionErrors()
        ->assertNotified(__('admin.refund_requests.settled_title'));

    $after = $licence->fresh();
    expect($payment->fresh()->status->value)->toBe('refunded')
        ->and($paid->fresh()->status)->toBe(OrganizationLicenceEntry::STATUS_REVERSED)
        ->and($free->fresh()->status)->toBe(OrganizationLicenceEntry::STATUS_APPLIED)
        ->and($after->isUsable())->toBeTrue()
        ->and($after->current_period_ends_at->equalTo($free->ends_at))->toBeTrue();
});

it('records who entered what in our log and a plain line in the log of the school', function (): void {
    ['school' => $school, 'staff' => $staff, 'licence' => $licence, 'entry' => $entry] = offsiteLicence();
    app(OrganizationLicenceService::class)->enterPaymentFor($school, $entry->getKey(), offsiteMoney(day: '2026-12-27'), $staff);

    $log = AdminAuditLog::query()->where('action', 'payment.entered_by_hand')->sole();
    $line = OrganizationAuditLog::query()->where('action', 'licence.payment_entered')->sole();

    expect($log->actor_user_id)->toBe($staff->getKey())
        ->and($log->after)->toMatchArray(['licence_id' => $licence->getKey(), 'payment_amount_minor' => OFFSITE_YEAR, 'received_on' => '2026-12-27', 'received_via' => 'bank'])
        ->and(json_encode($line->getAttributes()))->not->toContain('MT-1')->not->toContain((string) OFFSITE_YEAR);

    $this->actingAs($school->owner)->get('/uz/dashboard/organization')->assertOk()
        ->assertSee(__('organization.audit.licence_payment_entered', locale: 'uz'));
});

/**
 * The one live school as it stood on production before its licence had a row.
 *
 * @return array{school: Organization, staff: User, licence: OrganizationSubscription, payment: Payment}
 */
function offsiteLiveSchool(array $licence = [], array $payment = []): array
{
    $staff = offsiteStaff();
    $began = Carbon::parse('2026-12-27 16:20:30');
    OrganizationTestSupport::licence(OrganizationTestSupport::organization(), 3, ['status' => 'expired', 'current_period_ends_at' => $began]);
    $school = OrganizationTestSupport::organization();
    $live = OrganizationTestSupport::licence($school, 6, $licence + [
        'granted_by_admin_id' => $staff->getKey(),
        'unit_price_minor' => 19_900_000,
        'total_price_minor' => 119_400_000,
        'duration_months' => 12,
        'starts_at' => $began,
        'current_period_starts_at' => $began,
        'current_period_ends_at' => $began->copy()->addYear(),
        'ends_at' => $began->copy()->addYear(),
    ]);
    expect($live->getKey())->toBe(2);

    return ['school' => $school, 'staff' => $staff, 'licence' => $live, 'payment' => offsiteEarlierPayment($live, $payment)];
}

function offsiteEarlierPayment(OrganizationSubscription $licence, array $attributes = []): Payment
{
    $rail = PaymentProvider::query()->firstOrCreate(['code' => 'bank_transfer'], ['name' => 'Bank Transfer', 'is_active' => false]);
    $payment = (new Payment)->forceFill($attributes + [
        'id' => 777,
        'public_id' => 'PAY-20261227-00000777',
        'user_id' => $licence->organization->owner_user_id,
        'plan_id' => $licence->plan_id,
        'organization_subscription_id' => $licence->getKey(),
        'seats' => 6,
        'amount_minor' => 119_400_000,
        'currency' => 'UZS',
        'status' => 'paid',
        'provider_id' => $rail->getKey(),
        'external_transaction_id' => 'organization-grant:licence-2|2026-12-27',
        'note' => 'organization-grant:licence:2',
        'paid_at' => '2026-12-27 16:20:30',
        'created_at' => '2026-12-27 16:20:30',
    ]);
    $payment->save();

    return $payment;
}

function offsiteSecondPayment(OrganizationSubscription $licence): Payment
{
    return offsiteEarlierPayment($licence, ['id' => 955, 'public_id' => 'PAY-20261227-00000955', 'external_transaction_id' => 'organization-grant:licence-2|again']);
}

/**
 * @return array{school: Organization, staff: User, licence: OrganizationSubscription, payment: Payment}
 */
function offsiteDoubtfulSchool(string $case): array
{
    $live = offsiteLiveSchool(
        $case === 'not a grant' ? ['granted_by_admin_id' => null] : [],
        $case === 'above the price' ? ['amount_minor' => 119_400_001] : [],
    );
    $case === 'two of them' && offsiteSecondPayment($live['licence']);

    return $live;
}

it('shows the earlier payment of the live school and writes it on its row', function (): void {
    ['school' => $school, 'staff' => $staff, 'licence' => $licence] = offsiteLiveSchool();
    $before = $licence->fresh()->getAttributes();
    $licences = app(OrganizationLicenceService::class);

    expect($licences->entriesWithoutPayment($school))->toBeEmpty();

    $this->artisan('organizations:record-licence-entries')
        ->expectsTable(
            ['licence', 'organization', 'grant', 'seats', 'months', 'starts_at', 'ends_at', 'payment'],
            [['2', (string) $school->getKey(), 'yes', '6', '12', '2026-12-27 16:20:30', '2027-12-27 16:20:30', '777']],
        )
        ->doesntExpectOutputToContain('not attached')
        ->doesntExpectOutputToContain('has no row')
        ->assertSuccessful();
    expect(OrganizationLicenceEntry::query()->count())->toBe(0);

    $this->artisan('organizations:record-licence-entries', ['--write' => true])
        ->expectsOutputToContain('777')
        ->doesntExpectOutputToContain('not attached')
        ->doesntExpectOutputToContain('has no row')
        ->assertSuccessful();
    $entry = OrganizationLicenceEntry::query()->sole();

    $this->artisan('organizations:record-licence-entries', ['--write' => true])
        ->expectsOutputToContain('written=0')
        ->doesntExpectOutputToContain('Licence')
        ->assertSuccessful();

    expect(OrganizationLicenceEntry::query()->count())->toBe(1)
        ->and($entry->payment_id)->toBe(777)
        ->and($entry->received_via)->toBeNull()
        ->and($licence->fresh()->getAttributes())->toBe($before)
        ->and($licences->entriesWithoutPayment($school))->toBeEmpty()
        ->and($licences->enterPaymentFor($school, $entry->getKey(), offsiteMoney(day: '2026-12-27'), $staff))->toBeNull()
        ->and(Payment::query()->count())->toBe(1);

    Livewire::test(ViewOrganization::class, ['record' => $school->getRouteKey()])->assertActionHidden('enterPayment');
});

it('writes the earlier payment on the first row when the next year is given', function (): void {
    ['school' => $school, 'staff' => $staff] = offsiteLiveSchool();
    offsiteGrant($school, $staff, money: offsiteMoney(1_000_000));
    [$first, $next] = OrganizationLicenceEntry::query()->orderBy('starts_at')->get()->all();

    expect($first->payment_id)->toBe(777)
        ->and($next->payment_id)->not->toBeNull()->not->toBe(777)
        ->and(Payment::query()->count())->toBe(2);
});

it('writes nothing for a licence whose earlier payment is in doubt and says so, and writes the others', function (string $case, string $warning): void {
    ['licence' => $licence] = offsiteDoubtfulSchool($case);
    $other = OrganizationTestSupport::licence(OrganizationTestSupport::organization(), 3);
    $run = function (array $options = []): string {
        expect(Artisan::call('organizations:record-licence-entries', $options))->toBe(1);

        return Artisan::output();
    };

    expect($run())->toContain('Licence 2: payment '.$warning.'. Nothing would be written for it.', 'would_write=1')
        ->and(OrganizationLicenceEntry::query()->count())->toBe(0)
        ->and($run(['--write' => true]))->toContain('Licence 2: payment '.$warning.'. Nothing was written for it.', 'written=1')
        ->and(OrganizationLicenceEntry::query()->sole()->organization_subscription_id)->toBe((int) $other->getKey())
        ->and($licence->entries()->count())->toBe(0)
        ->and($run(['--write' => true]))->toContain('Licence 2: payment '.$warning, 'written=0');
})->with([
    'two of them' => ['two of them', '777, 955 not attached, there is more than one'],
    'above the price' => ['above the price', '777 not attached, the sum is above the price of the row or the licence had rows before'],
    'not a grant' => ['not a grant', '777 not attached, the licence was not given by our staff'],
]);

it('decides about the earlier payment under the lock it writes with', function (): void {
    ['licence' => $licence] = offsiteLiveSchool();
    $capacity = app(SeatCapacityService::class);
    $this->mock(SeatCapacityService::class)->shouldReceive('lockSchoolAndLicence')->once()->andReturnUsing(function (int $school) use ($capacity, $licence): array {
        offsiteSecondPayment($licence);

        return $capacity->lockSchoolAndLicence($school);
    });

    $this->artisan('organizations:record-licence-entries', ['--write' => true])
        ->expectsOutputToContain('777, 955 not attached, there is more than one. Nothing was written for it.')
        ->expectsOutputToContain('written=0')
        ->assertFailed();

    expect(OrganizationLicenceEntry::query()->count())->toBe(0);
});

it('attaches none when the row is written beside a payment in doubt and takes no second one', function (string $case): void {
    ['school' => $school, 'staff' => $staff, 'licence' => $licence] = offsiteDoubtfulSchool($case);
    $ledger = app(OrganizationLicenceLedger::class);
    $entry = DB::transaction(fn (): ?OrganizationLicenceEntry => $ledger->adopt($ledger->hold($licence->fresh())));
    $licences = app(OrganizationLicenceService::class);

    expect($entry->fresh()->payment_id)->toBeNull()
        ->and($licences->entriesWithoutPayment($school))->toBeEmpty()
        ->and(fn () => $licences->enterPaymentFor($school, $entry->getKey(), offsiteMoney(day: '2026-12-27'), $staff))->toThrow(ValidationException::class);
})->with(['two of them', 'above the price', 'not a grant']);

it('attaches the earlier payment of this licence alone and only while it is paid', function (string $case): void {
    offsiteLiveSchool(payment: match ($case) {
        'refunded' => ['status' => 'refunded'],
        'another licence' => ['note' => 'organization-grant:licence:20'],
    });

    $this->artisan('organizations:record-licence-entries', ['--write' => true])->assertSuccessful();

    expect(OrganizationLicenceEntry::query()->sole()->payment_id)->toBeNull();
})->with(['refunded', 'another licence']);

it('names a paid payment of the licence whose note is not ours, before its row is written and after', function (?string $note): void {
    ['licence' => $licence] = offsiteLiveSchool(payment: ['note' => $note]);
    offsiteEarlierPayment($licence, ['id' => 955, 'public_id' => 'PAY-20261227-00000955', 'external_transaction_id' => null, 'note' => 'organization-grant:licence:2', 'status' => 'refunded']);
    $run = function (array $options = []): string {
        expect(Artisan::call('organizations:record-licence-entries', $options))->toBe(0);

        return Artisan::output();
    };
    $named = 'Licence 2: payment 777 is paid and has no row, ';

    expect($run())->toContain($named.'the row of the licence would be written without it.', 'would_write=1')
        ->and(OrganizationLicenceEntry::query()->count())->toBe(0)
        ->and($run(['--write' => true]))->toContain($named.'the row of the licence was written without it.', 'written=1')
        ->and(OrganizationLicenceEntry::query()->sole()->payment_id)->toBeNull()
        ->and($run())->toContain($named.'the rows of the licence are written without it.', 'would_write=0')
        ->and($run(['--write' => true]))->toContain($named, 'written=0');
})->with(['typed by hand' => ['Organization-grant: licence 2'], 'another licence' => ['organization-grant:licence:20'], 'no note' => [null]]);

it('names every paid payment of a licence it leaves for a person', function (): void {
    ['licence' => $licence] = offsiteDoubtfulSchool('two of them');
    offsiteEarlierPayment($licence, ['id' => 956, 'public_id' => 'PAY-20261227-00000956', 'external_transaction_id' => null, 'note' => null]);

    expect(Artisan::call('organizations:record-licence-entries', ['--write' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('Licence 2: payment 777, 955 not attached', 'Licence 2: payment 956 is paid and has no row')
        ->and($licence->entries()->count())->toBe(0);
});

it('goes on naming the payment in doubt once the next purchase wrote the row without it', function (string $case, string $ids): void {
    ['school' => $school, 'staff' => $staff, 'licence' => $licence] = offsiteDoubtfulSchool($case);
    expect(Artisan::call('organizations:record-licence-entries'))->toBe(1);

    offsiteGrant($school, $staff, money: offsiteMoney(1_000_000));
    expect($licence->entries()->where('reason', OrganizationLicenceEntry::REASON_ADOPTED)->sole()->payment_id)->toBeNull();

    foreach ([[], ['--write' => true]] as $options) {
        expect(Artisan::call('organizations:record-licence-entries', $options))->toBe(0)
            ->and(Artisan::output())->toContain('Licence 2: payment '.$ids.' is paid and has no row', '=0');
    }

    expect($licence->entries()->count())->toBe(2);
})->with(['two of them' => ['two of them', '777, 955'], 'above the price' => ['above the price', '777'], 'not a grant' => ['not a grant', '777']]);

it('treats the earlier payment as entered by hand in every reader', function (): void {
    ['school' => $school, 'payment' => $payment] = offsiteLiveSchool();

    expect($payment->isEnteredByHand())->toBeTrue()
        ->and(OrganizationInvoiceService::typedReference($payment))->toBe('2026-12-27');

    Livewire::test(ListPayments::class)->assertTableColumnStateSet('external_transaction_id', '2026-12-27', $payment);

    $this->actingAs($school->owner)->get('/uz/payments')->assertOk()
        ->assertViewHas('payments', fn ($payments): bool => $payments->isEmpty());
    $this->actingAs($school->owner)->get('/uz/payments/'.$payment->public_id.'/receipt')->assertNotFound();

    $mailer = Mockery::mock(PaymentReceiptMailService::class);
    $mailer->shouldNotReceive('send');
    app()->instance(PaymentReceiptMailService::class, $mailer);
    dispatch_sync(new SendPaymentReceiptEmailJob(777));

    expect(PaymentReceipt::query()->count())->toBe(0);
});

it('takes back the row of the earlier payment with its refund, written before or not', function (bool $written): void {
    ['licence' => $licence, 'payment' => $payment] = offsiteLiveSchool();

    if ($written) {
        $this->artisan('organizations:record-licence-entries', ['--write' => true])->assertSuccessful();
    }

    Livewire::test(ListPayments::class)
        ->callTableAction('refund', $payment, data: ['reason' => 'The school asked for its money back'])
        ->assertHasNoTableActionErrors();
    Livewire::test(ListPayments::class)
        ->callTableAction('settle_licence_refund', $payment->fresh(), data: ['reference' => 'MT-BACK-2'])
        ->assertHasNoTableActionErrors();
    $entry = OrganizationLicenceEntry::query()->sole();

    expect($payment->fresh()->status->value)->toBe('refunded')
        ->and($entry->payment_id)->toBe(777)
        ->and($entry->status)->toBe(OrganizationLicenceEntry::STATUS_REVERSED)
        ->and($licence->fresh()->isUsable())->toBeFalse();
})->with(['written' => true, 'not written' => false]);

it('renders no receipt for money entered by hand, whoever asks the service for one', function (string $shape): void {
    Storage::fake('local');

    if ($shape === 'entry') {
        offsiteGrant(OrganizationTestSupport::organization(), offsiteStaff(), money: offsiteMoney());
        $payment = Payment::query()->sole();
    } else {
        ['payment' => $payment] = offsiteLiveSchool();
    }

    expect(fn () => app(PaymentReceiptService::class)->generate($payment->fresh(), 'uz'))
        ->toThrow(RuntimeException::class, 'payment_receipt_entered_by_hand')
        ->and(PaymentReceipt::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles('payment-receipts'))->toBeEmpty();
})->with(['entry', 'earlier grant']);

it('serves neither a receipt nor a provider invoice for money entered by hand', function (): void {
    $rail = LemonSqueezyTestSupport::configure();
    Http::fake(['api.lemonsqueezy.com/v1/orders/*' => Http::response([
        'data' => ['attributes' => ['urls' => ['receipt' => 'https://app.lemonsqueezy.com/my-orders/synthetic']]],
    ])]);
    ['school' => $school, 'payment' => $payment] = offsiteLiveSchool(payment: ['public_id' => (string) Str::ulid()]);
    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $rail->getKey(),
        'external_id' => 'synthetic-charge-1',
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => $payment->amount_minor,
        'payload' => ['data' => ['type' => 'orders', 'id' => '1']],
    ]);

    $this->actingAs($school->owner)
        ->get(route('payments.receipts.download', ['locale' => 'uz', 'payment' => $payment->public_id]))
        ->assertNotFound();
    $this->actingAs($school->owner)
        ->get(route('payments.provider_invoice', ['locale' => 'uz', 'payment' => $payment->public_id]))
        ->assertNotFound();

    Http::assertNothingSent();
});

it('still lists and receipts an ordinary payment of the same owner beside the hidden one', function (): void {
    Storage::fake('local');
    ['school' => $school, 'payment' => $hidden] = offsiteLiveSchool();
    $ordinary = Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $school->owner_user_id,
        'provider_id' => PaymentProvider::query()->where('code', 'click')->firstOrFail()->getKey(),
        'amount_minor' => 100_00,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);

    $this->actingAs($school->owner)->get('/uz/payments')->assertOk()
        ->assertViewHas('payments', fn ($payments): bool => $payments->modelKeys() === [$ordinary->getKey()]);
    $this->actingAs($school->owner)->get('/uz/payments/'.$ordinary->public_id.'/receipt')->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    $mailer = Mockery::mock(PaymentReceiptMailService::class);
    $mailer->shouldReceive('send')->once()->andReturnTrue();
    app()->instance(PaymentReceiptMailService::class, $mailer);
    dispatch_sync(new SendPaymentReceiptEmailJob($ordinary->getKey()));

    expect(PaymentReceipt::query()->pluck('payment_id')->unique()->values()->all())->toBe([$ordinary->getKey()])
        ->and($hidden->receipts()->count())->toBe(0);
});
