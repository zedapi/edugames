<?php

use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Jobs\SendLicenceReviewAlertJob;
use App\Models\OrganizationLicenceEntry;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\User;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\RefundService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\ReceivedMoney;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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

function findingsBuy(OrganizationSubscription $licence, int $seats, bool $added = false): Payment
{
    $plan = OrganizationTestSupport::teamPlan();
    $quote = $added
        ? app(OrganizationLicenceService::class)->seatsQuote($licence->fresh(), $plan, $seats)
        : app(OrganizationQuoteService::class)->quote($plan, $seats);
    $intent = app(CheckoutService::class)->createOrganizationIntent($licence->organization->owner, $licence->fresh(), $plan, $quote, 'click')['intent'];
    app(CheckoutService::class)->confirmPaid($intent, 'ext-'.$intent->getKey(), []);
    expect($intent->payment->licenceEntries()->whereNotNull('applied_at')->exists())->toBeTrue();

    return $intent->fresh()->payment;
}

function findingsLicence(int $seats): OrganizationSubscription
{
    $school = OrganizationTestSupport::organization();
    app(OrganizationLicenceService::class)->grantByAdmin($school, OrganizationTestSupport::teamPlan(), $seats, 12, User::factory()->create());

    return $school->latestLicence();
}

function findingsRefund(Payment $payment): void
{
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    test()->actingAs($staff->fresh(), 'admin');
    $refunds = app(RefundService::class);
    $refunds->settleManually($refunds->refund($payment, 'The school asked for it'), 'BACK-1');
}

function findingsNextYear(OrganizationSubscription $licence): void
{
    test()->travelTo('2027-12-30 10:30:00');
    test()->artisan('organizations:maintain')->assertSuccessful();
    expect($licence->refresh()->current_period_starts_at->toDateTimeString())->toBe('2027-12-30 10:00:00');
}

function findingsOversold(OrganizationSubscription $licence, int $used): int
{
    $licence->refresh()->forceFill(['seats_used' => $used])->save();

    return app(BillingInvariantMonitor::class)->snapshot()['organization_licences_oversold'];
}

it('raises more used than paid after a renewal and excuses only what was held before it', function (int $before, int $after, int $used, int $counted): void {
    $licence = findingsLicence($before);
    findingsBuy($licence, $after);
    findingsNextYear($licence);

    expect($licence->seats_paid)->toBe($after)
        ->and(findingsOversold($licence, $used))->toBe($counted);

    $this->travelTo('2028-10-01 10:00:00');
    expect(findingsOversold($licence, $used))->toBe($counted);
})->with([
    'same size, far above' => [4, 4, 40, 1],
    'same size, one above' => [4, 4, 5, 1],
    'smaller, nobody left' => [5, 3, 5, 0],
    'smaller, one more than ever' => [5, 3, 6, 1],
]);

it('raises more used than paid when the year was bought after the one before it had ended', function (): void {
    $licence = findingsLicence(4);
    $this->travelTo('2027-12-31 10:00:00');
    $this->artisan('organizations:maintain')->assertSuccessful();
    findingsBuy($licence, 4);

    expect(findingsOversold($licence, 40))->toBe(1);
});

it('excuses the places added to a year that ended', function (int $used, int $counted): void {
    $licence = findingsLicence(4);
    findingsBuy($licence, 2, added: true);
    expect($licence->refresh()->seats_paid)->toBe(6);
    findingsBuy($licence, 4);
    findingsNextYear($licence);

    expect($licence->seats_paid)->toBe(4)
        ->and(findingsOversold($licence, $used))->toBe($counted);
})->with([[6, 0], [7, 1]]);

it('excuses places taken back by a refund up to their number', function (int $used, int $counted): void {
    $licence = findingsLicence(4);
    $payment = findingsBuy($licence, 1, added: true);
    $this->travelTo('2027-02-01 10:00:00');
    findingsRefund($payment);

    expect($licence->refresh()->seats_paid)->toBe(4)
        ->and($licence->entries()->where('status', OrganizationLicenceEntry::STATUS_REVERSED)->count())->toBe(1);

    $this->travelTo('2027-03-01 10:00:00');
    expect(findingsOversold($licence, $used))->toBe($counted);
})->with([[5, 0], [6, 1]]);

it('excuses nothing for places refunded in the year before', function (): void {
    $licence = findingsLicence(4);
    $payment = findingsBuy($licence, 1, added: true);
    $this->travelTo('2027-02-01 10:00:00');
    findingsRefund($payment);
    findingsBuy($licence, 4);
    findingsNextYear($licence);

    expect(findingsOversold($licence, 5))->toBe(1);
});

it('excuses nothing for a bigger year refunded before it began', function (): void {
    $licence = findingsLicence(4);
    $payment = findingsBuy($licence, 9);
    $this->travelTo('2027-02-01 10:00:00');
    findingsRefund($payment);

    expect($licence->entries()->where('status', OrganizationLicenceEntry::STATUS_REVERSED)->count())->toBe(1)
        ->and(findingsOversold($licence, 5))->toBe(1);
});

it('excuses the places of a year taken back in the running period up to their number', function (int $used, int $counted): void {
    $licence = findingsLicence(6);
    $row = $licence->entries()->sole();
    $this->travelTo('2027-02-01 10:00:00');
    $row->replicate()->forceFill(['seats' => 3, 'starts_at' => now(), 'ends_at' => now()->addYear(), 'applied_at' => now(), 'grant_key' => null])->save();
    $row->forceFill(['status' => OrganizationLicenceEntry::STATUS_REVERSED, 'reversed_at' => now()])->save();
    $licence->forceFill(['seats_paid' => 3, 'current_period_starts_at' => now(), 'current_period_ends_at' => now()->addYear()])->save();

    expect(findingsOversold($licence, $used))->toBe($counted);
})->with([[6, 0], [7, 1]]);

it('excuses nothing for money that was returned without giving a place', function (): void {
    $licence = findingsLicence(4);
    $licence->entries()->sole()->replicate()->forceFill([
        'kind' => OrganizationLicenceEntry::KIND_SEATS, 'grant_key' => null, 'status' => OrganizationLicenceEntry::STATUS_REVERSED, 'starts_at' => null, 'applied_at' => null, 'reversed_at' => now(),
    ])->save();

    expect(findingsOversold($licence, 5))->toBe(1);
});

it('raises a licence never renewed or without rows as before', function (bool $rows): void {
    $licence = findingsLicence(4);
    $rows || $licence->entries()->delete();

    expect(findingsOversold($licence, 4))->toBe(0)
        ->and(findingsOversold($licence, 5))->toBe(1);
})->with(['with its row' => true, 'without rows' => false]);

it('reads the rows of several oversold licences at once and none of a healthy one', function (): void {
    $reads = function (int $oversold): int {
        for ($i = 0; $i < $oversold; $i++) {
            findingsLicence(4)->forceFill(['seats_used' => 9])->save();
        }

        DB::enableQueryLog();
        DB::flushQueryLog();
        app(BillingInvariantMonitor::class)->snapshot();

        return collect(DB::getQueryLog())->filter(fn (array $query): bool => str_starts_with($query['query'], 'select * from "organization_licence_entries"'))->count();
    };
    findingsLicence(4);

    expect($reads(0))->toBe(0)
        ->and($reads(1))->toBe(1)
        ->and($reads(3))->toBe(1);
});

it('takes a sum in whole soums only', function (int|float|string $sum, ?int $minor): void {
    $enter = fn (): ?ReceivedMoney => ReceivedMoney::entered($sum, ReceivedMoney::VIA_BANK, '2026-12-29', 'MT-1');

    $minor === null
        ? expect($enter)->toThrow(ValidationException::class, __('admin.organizations.received_sum_invalid'))
        : expect($enter()?->amountMinor)->toBe($minor);
})->with([
    ['1 194 000', 119_400_000],
    ['1194000.00', 119_400_000],
    ['1194000,0', 119_400_000],
    [1_194_000, 119_400_000],
    [1_194_000.0, 119_400_000],
    ['1000000.49', null],
    ['1000000,5', null],
    [1_000_000.49, null],
    ['1000000.001', null],
    ['0.5', null],
    ['1.5e6', null],
    [-5, null],
]);

it('writes no payment for a sum with tiyin from either window', function (string $window): void {
    $licence = findingsLicence(6);
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($staff->fresh(), 'admin');
    Filament::setCurrentPanel('admin');
    $money = ['received_sum' => '1000000.49', 'received_via' => 'bank', 'received_on' => '2026-12-30'];

    $page = $window === 'entry'
        ? Livewire::test(ViewOrganization::class, ['record' => $licence->organization->getRouteKey()])
            ->callAction('enterPayment', data: ['entry_id' => $licence->entries()->sole()->getKey()] + $money)
        : Livewire::test(ListOrganizations::class)
            ->callAction(TestAction::make('grantLicence')->table($licence->organization), data: ['plan_id' => OrganizationTestSupport::teamPlan()->getKey(), 'seats' => 6, 'duration_months' => 12, 'grant_key' => 'w-1', 'extend' => true] + $money);

    $page->assertNotified(__('admin.organizations.'.($window === 'entry' ? 'payment_not_entered' : 'licence_not_granted')));

    expect(Payment::query()->count())->toBe(0)
        ->and($licence->entries()->count())->toBe(1);
})->with(['entry', 'grant']);

it('tells the head of a closed school that it is closed', function (string $status, string $key): void {
    $school = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($school, 6);
    $school->forceFill(['status' => $status])->save();

    foreach (['/checkout/team', '/dashboard/organization/billing'] as $path) {
        $this->actingAs($school->owner)->get('/uz'.$path.'?organization='.$school->uuid)
            ->assertForbidden()
            ->assertSee(__('organization.errors.'.$key, [], 'uz'));
    }
})->with([['closed', 'organization_closed'], ['suspended', 'organization_suspended']]);
