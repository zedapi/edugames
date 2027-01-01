<?php

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Filament\Resources\Organizations\RelationManagers\LicenceReviewsRelationManager;
use App\Filament\Resources\Organizations\RelationManagers\MembersRelationManager;
use App\Jobs\SendLicenceReviewAlertJob;
use App\Models\AdminAuditLog;
use App\Models\OrganizationAuditLog;
use App\Models\OrganizationInvite;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationJoinRequest;
use App\Models\OrganizationLicenceEntry;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentReceiptService;
use App\Services\Billing\RefundService;
use App\Services\Notifications\TelegramBotApiClient;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\LicenceRecoveryCounter;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\OrganizationLicenceLedger;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\OrganizationService;
use App\Services\Organizations\ReceivedMoney;
use App\Services\Organizations\SeatService;
use App\Support\RecentAuthentication;
use Database\Seeders\PlansSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Testing\Fakes\BusFake;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2026, 12, 29)->setTime(10, 0));
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
    config()->set('organizations.enabled', true);
    Bus::fake([SendLicenceReviewAlertJob::class]);
});

/**
 * @return array{0: User, 1: OrganizationSubscription}
 */
function ledgerSchool(int $seats = 6, array $attributes = []): array
{
    $owner = User::factory()->create();

    return [$owner, OrganizationTestSupport::licence(OrganizationTestSupport::organization($owner), $seats, $attributes)];
}

function ledgerPeriodOrder(User $owner, OrganizationSubscription $licence, int $seats): PaymentIntent
{
    $plan = OrganizationTestSupport::teamPlan();

    return app(CheckoutService::class)->createOrganizationIntent(
        $owner,
        $licence,
        $plan,
        app(OrganizationQuoteService::class)->quote($plan, $seats),
        'click',
    )['intent'];
}

function ledgerSeatsOrder(User $owner, OrganizationSubscription $licence, int $added): PaymentIntent
{
    $plan = OrganizationTestSupport::teamPlan();

    return app(CheckoutService::class)->createOrganizationIntent(
        $owner,
        $licence,
        $plan,
        app(OrganizationLicenceService::class)->seatsQuote($licence->fresh(), $plan, $added),
        'click',
    )['intent'];
}

function ledgerPay(PaymentIntent $intent): PaymentIntent
{
    app(CheckoutService::class)->confirmPaid($intent, 'ext-'.$intent->getKey(), []);

    return $intent->fresh(['payment']);
}

function ledgerReturn(PaymentIntent $intent): void
{
    DB::transaction(fn () => app(OrganizationLicenceService::class)->reverseForPayment($intent->fresh()->payment, 'refund'));
}

function ledgerStaff(): User
{
    test()->seed(RolesAndPermissionsSeeder::class);
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));

    return $staff->fresh();
}

function ledgerColumns(OrganizationSubscription $licence): array
{
    $fresh = $licence->fresh();

    return [
        $fresh->status->value,
        (int) $fresh->seats_paid,
        $fresh->current_period_starts_at?->toDateTimeString(),
        $fresh->current_period_ends_at?->toDateTimeString(),
        $fresh->ends_at?->toDateTimeString(),
    ];
}

it('keeps a year paid between the read of the hourly job and its lock', function (): void {
    [, $licence] = ledgerSchool(6, ['current_period_starts_at' => now()->subYear()->subMinute(), 'current_period_ends_at' => now()->subMinute()]);
    $licences = app(OrganizationLicenceService::class);
    $seen = $licences->licencesDueForExpiry()->first();

    $licences->renew($licence, app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 6));
    $licences->expire($seen);

    expect($licence->refresh()->isUsable())->toBeTrue()
        ->and($licence->current_period_ends_at->equalTo(now()->addYear()))->toBeTrue()
        ->and($licence->seats_used)->toBe(1);
});

it('ends a licence at the very second of its end and not a second before', function (): void {
    [, $licence] = ledgerSchool(6);
    $endsAt = $licence->current_period_ends_at->copy();

    $this->travelTo($endsAt->copy()->subSecond());
    $this->artisan('organizations:maintain')->assertExitCode(0);
    expect($licence->refresh()->status->value)->toBe('active');

    $this->travelTo($endsAt);
    $this->artisan('organizations:maintain')->assertExitCode(0);
    expect($licence->refresh()->status->value)->toBe('expired');
});

it('starts the year paid ahead at the very second the running year ends', function (): void {
    [$owner, $licence] = ledgerSchool(3);
    $endsAt = $licence->current_period_ends_at->copy();
    ledgerPay(ledgerPeriodOrder($owner, $licence, 10));

    $this->travelTo($endsAt);
    $this->artisan('organizations:maintain')->assertExitCode(0);

    expect(ledgerColumns($licence))->toBe([
        'active',
        10,
        $endsAt->toDateTimeString(),
        $endsAt->copy()->addYear()->toDateTimeString(),
        $endsAt->copy()->addYear()->toDateTimeString(),
    ])->and(OrganizationAuditLog::query()->where('action', 'licence.period_started')->count())->toBe(1);

    $this->artisan('organizations:maintain')->assertExitCode(0);
    expect(OrganizationAuditLog::query()->where('action', 'licence.period_started')->count())->toBe(1);
});

it('keeps the monthly allowance of a teacher when the year paid ahead begins', function (): void {
    [$owner, $licence] = ledgerSchool(3);
    $member = app(SeatService::class)->activate(OrganizationTestSupport::member($licence->organization));
    $anchor = $member->refresh()->subscription->current_period_starts_at->toDateTimeString();
    $endsAt = $licence->current_period_ends_at->copy();
    ledgerPay(ledgerPeriodOrder($owner, $licence, 3));

    $this->travelTo($endsAt);
    $this->artisan('organizations:maintain')->assertExitCode(0);

    expect($member->refresh()->hasLiveSeat())->toBeTrue()
        ->and($member->subscription->current_period_starts_at->toDateTimeString())->toBe($anchor)
        ->and($member->subscription->current_period_ends_at->equalTo($endsAt->copy()->addYear()))->toBeTrue()
        ->and($licence->refresh()->usage_period_starts_at?->toDateTimeString())->toBe($anchor);
});

it('takes the term of a paid year from its order after a grant of any length', function (int $grantMonths): void {
    $owner = User::factory()->create();
    $licence = app(OrganizationLicenceService::class)->grantByAdmin(
        OrganizationTestSupport::organization($owner),
        OrganizationTestSupport::teamPlan(),
        6,
        $grantMonths,
        User::factory()->create(),
    );
    $grantEndsAt = $licence->current_period_ends_at->copy();
    expect($grantEndsAt->equalTo(now()->addMonthsNoOverflow($grantMonths)))->toBeTrue();

    ledgerPay(ledgerPeriodOrder($owner, $licence, 6));

    expect($licence->refresh()->current_period_ends_at->equalTo($grantEndsAt->copy()->addYear()))->toBeTrue();
})->with([1, 12, 24]);

it('ends a year on the last day the calendar has', function (string $startsAt, int $months, string $endsAt): void {
    $this->travelTo(Carbon::parse($startsAt));

    $licence = app(OrganizationLicenceService::class)->grantByAdmin(
        OrganizationTestSupport::organization(),
        OrganizationTestSupport::teamPlan(),
        3,
        $months,
        User::factory()->create(),
    );

    expect($licence->current_period_ends_at->toDateTimeString())->toBe($endsAt);
})->with([
    '29 February, one year' => ['2028-02-29 10:00:00', 12, '2029-02-28 10:00:00'],
    '31 January, one month' => ['2027-01-31 10:00:00', 1, '2027-02-28 10:00:00'],
    '31 January, one month, leap year' => ['2028-01-31 10:00:00', 1, '2028-02-29 10:00:00'],
]);

it('leaves the seats of today alone when next year is bought early', function (int $today, int $next): void {
    [$owner, $licence] = ledgerSchool($today);
    $startsAt = $licence->current_period_starts_at->toDateTimeString();
    $endsAt = $licence->current_period_ends_at->copy();
    $intent = ledgerPay(ledgerPeriodOrder($owner, $licence, $next));

    expect($intent->status)->toBe('paid')
        ->and(ledgerColumns($licence))->toBe([
            'active',
            $today,
            $startsAt,
            $endsAt->copy()->addYear()->toDateTimeString(),
            $endsAt->copy()->addYear()->toDateTimeString(),
        ]);

    $this->travelTo($endsAt);
    app(OrganizationLicenceService::class)->advancePeriods();
    expect((int) $licence->refresh()->seats_paid)->toBe($next);
})->with(['fewer' => [10, 5], 'more' => [3, 10], 'the same' => [6, 6]]);

it('buys the same year whether the number was planned before or after the order was made', function (bool $plannedFirst): void {
    [$owner, $licence] = ledgerSchool(10);
    $licences = app(OrganizationLicenceService::class);
    $endsAt = $licence->current_period_ends_at->copy();

    $plannedFirst && $licences->setSeatsNext($licence, 5);
    $intent = ledgerPeriodOrder($owner, $licence, 5);
    $plannedFirst || $licences->setSeatsNext($licence, 7);
    ledgerPay($intent);

    expect((int) $licence->refresh()->seats_paid)->toBe(10)
        ->and($licence->seats_next)->toBeNull()
        ->and($licence->current_period_ends_at->equalTo($endsAt->copy()->addYear()))->toBeTrue()
        ->and((int) $licence->entries()->where('payment_id', $intent->payment->getKey())->sole()->seats)->toBe(5);
})->with(['planned then ordered' => true, 'ordered then planned' => false]);

it('gives one confirmation once and holds a second order for a year already paid', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $endsAt = $licence->current_period_ends_at->copy();
    $first = ledgerPeriodOrder($owner, $licence, 6);
    $second = ledgerPeriodOrder($owner, $licence, 6);

    ledgerPay($first);
    ledgerPay($first);
    $second = ledgerPay($second);

    expect($licence->refresh()->current_period_ends_at->equalTo($endsAt->copy()->addYear()))->toBeTrue()
        ->and($second->payment->status->value)->toBe('paid')
        ->and(data_get($second->metadata, 'licence_activation_error'))->toBe(SeatConflictException::NEXT_YEAR_PAID)
        ->and($licence->entries()->awaitingDecision()->sole()->payment_id)->toBe((int) $second->payment->getKey());

    Bus::assertDispatchedTimes(SendLicenceReviewAlertJob::class, 1);
});

it('stops at 99 seats however many orders are open', function (): void {
    [$owner, $licence] = ledgerSchool(98);
    $first = ledgerSeatsOrder($owner, $licence, 1);
    $second = ledgerSeatsOrder($owner, $licence, 1);

    ledgerPay($first);
    $second = ledgerPay($second);

    expect((int) $licence->refresh()->seats_paid)->toBe(99)
        ->and($second->payment->status->value)->toBe('paid')
        ->and(data_get($second->metadata, 'licence_activation_error'))->toBe(SeatConflictException::SEATS_OVER_LIMIT);
});

it('never lets seats run longer than the end they were priced for', function (): void {
    [$owner, $licence] = ledgerSchool(6, ['current_period_starts_at' => now()->subDays(364), 'current_period_ends_at' => now()->addHour()]);
    $endsAt = $licence->current_period_ends_at->copy();
    $intent = ledgerSeatsOrder($owner, $licence, 1);

    app(OrganizationLicenceService::class)->renew($licence, app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 6));
    ledgerPay($intent);

    expect((int) $licence->refresh()->seats_paid)->toBe(7)
        ->and($licence->entries()->where('kind', 'seats')->sole()->ends_at->equalTo($endsAt))->toBeTrue();

    $this->travelTo($endsAt);
    $this->artisan('organizations:maintain')->assertExitCode(0);

    expect((int) $licence->refresh()->seats_paid)->toBe(6)
        ->and($licence->isUsable())->toBeTrue();
});

it('charges a seat the next year already holds only until that year begins', function (): void {
    [$owner, $licence] = ledgerSchool(3);
    $endsAt = $licence->current_period_ends_at->copy();
    ledgerPay(ledgerPeriodOrder($owner, $licence, 10));

    $oneYearSeat = (int) ledgerPay(ledgerSeatsOrder($owner, $licence, 1))->amount_minor;
    expect($oneYearSeat)->toBe(19_900_000)
        ->and((int) $licence->refresh()->seats_paid)->toBe(4)
        ->and($licence->entries()->where('kind', 'seats')->sole()->ends_at->equalTo($endsAt))->toBeTrue();

    ledgerPay(ledgerSeatsOrder($owner, $licence, 7));
    $parts = $licence->entries()->where('kind', 'seats')->orderBy('id')->get()->slice(1)->values();

    expect((int) $licence->refresh()->seats_paid)->toBe(11)
        ->and($parts->map(fn (OrganizationLicenceEntry $entry): array => [(int) $entry->seats, $entry->ends_at->toDateString()])->all())
        ->toBe([[6, $endsAt->toDateString()], [1, $endsAt->copy()->addYear()->toDateString()]]);

    $this->travelTo($endsAt);
    app(OrganizationLicenceService::class)->advancePeriods();
    expect((int) $licence->refresh()->seats_paid)->toBe(11);
});

it('holds seats whose term passed before their money came, and their return changes no later year', function (): void {
    [$owner, $licence] = ledgerSchool(6, ['current_period_starts_at' => now()->subDays(364), 'current_period_ends_at' => now()->addMinute()]);
    $licences = app(OrganizationLicenceService::class);
    $intent = ledgerSeatsOrder($owner, $licence, 1);

    $this->travel(2)->minutes();
    $licences->expire($licence);
    $intent = ledgerPay($intent);

    expect(data_get($intent->metadata, 'licence_activation_error'))->toBe(SeatConflictException::LICENCE_INACTIVE);

    $licences->activate($licence->fresh(), app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 6));
    expect($licences->renewalAwaitsReview($licence->fresh()))->toBeTrue();

    $before = ledgerColumns($licence);
    ledgerReturn($intent);

    expect(ledgerColumns($licence))->toBe($before)
        ->and((int) $licence->fresh()->seats_paid)->toBe(6)
        ->and($licences->renewalAwaitsReview($licence->fresh()))->toBeFalse();
});

it('changes nothing when a renewal that was never applied is returned', function (): void {
    [$owner, $licence] = ledgerSchool(10);
    $intent = ledgerPeriodOrder($owner, $licence, 5);
    $licence->forceFill(['seats_used' => 6])->save();
    $intent = ledgerPay($intent);
    expect(data_get($intent->metadata, 'licence_activation_error'))->toBe(SeatConflictException::SEATS_BELOW_USED);

    $before = ledgerColumns($licence);
    ledgerReturn($intent);

    expect(ledgerColumns($licence))->toBe($before)
        ->and($licence->fresh()->isUsable())->toBeTrue()
        ->and($licence->entries()->where('payment_id', $intent->payment->getKey())->sole()->status)->toBe('reversed');
});

it('takes nothing from a later year when seats of a past year are returned', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $intent = ledgerPay(ledgerSeatsOrder($owner, $licence, 2));
    expect((int) $licence->refresh()->seats_paid)->toBe(8);

    $this->travel(370)->days();
    app(OrganizationLicenceService::class)->expire($licence->fresh());
    app(OrganizationLicenceService::class)->activate($licence->fresh(), app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 8));

    ledgerReturn($intent);

    expect((int) $licence->refresh()->seats_paid)->toBe(8)
        ->and($licence->isUsable())->toBeTrue();
});

it('returns next year only and leaves the year already paid for', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $before = ledgerColumns($licence);
    $intent = ledgerPay(ledgerPeriodOrder($owner, $licence, 8));

    ledgerReturn($intent);

    expect(ledgerColumns($licence))->toBe($before);
});

it('takes back one act at a time, and nothing a second time', function (): void {
    $owner = User::factory()->create();
    $licences = app(OrganizationLicenceService::class);
    $organization = OrganizationTestSupport::organization($owner);
    $staff = ledgerStaff();
    OrganizationTestSupport::openInvoices();

    $licence = $licences->createPending($organization, OrganizationTestSupport::teamPlan(), app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 6), 'card');
    $yearA = ledgerPay(ledgerPeriodOrder($owner, $licence, 6));
    $firstEnd = $licence->refresh()->current_period_ends_at->copy();
    $yearB = ledgerPay(ledgerPeriodOrder($owner, $licence, 8));
    $seatsC = ledgerPay(ledgerSeatsOrder($owner, $licence, 2));
    $licences->grantByAdmin($organization, OrganizationTestSupport::teamPlan(), 9, 12, $staff);

    expect($licence->refresh()->seats_paid)->toBe(8)
        ->and($licence->current_period_ends_at->equalTo($firstEnd->copy()->addYears(2)))->toBeTrue();

    foreach ([1, 2] as $attempt) {
        ledgerReturn($seatsC);
        expect((int) $licence->refresh()->seats_paid)->toBe(6);
    }

    foreach ([1, 2] as $attempt) {
        ledgerReturn($yearB);
        expect((int) $licence->refresh()->seats_paid)->toBe(6)
            ->and($licence->current_period_ends_at->equalTo($firstEnd))->toBeTrue()
            ->and($licence->isUsable())->toBeTrue();
    }

    foreach ([1, 2] as $attempt) {
        ledgerReturn($yearA);
        expect($licence->refresh()->isUsable())->toBeTrue()
            ->and((int) $licence->seats_paid)->toBe(6);
    }

    $waiting = $licence->entries()->awaitingDecision()->sole();
    expect($waiting->reason)->toBe('refund_waits')
        ->and($waiting->payment_id)->toBe((int) $yearA->payment->getKey());

    expect($licences->decide($waiting, $staff, false))->toBeTrue()
        ->and($licences->decide($waiting, $staff, false))->toBeFalse()
        ->and($licence->refresh()->status->value)->toBe('cancelled');

    $this->travelTo($firstEnd->copy()->addYear());
    $this->artisan('organizations:maintain')->assertExitCode(0);

    expect($licence->refresh()->isUsable())->toBeTrue()
        ->and((int) $licence->seats_paid)->toBe(9);
});

it('returns a year paid by bank transfer as it returns any other', function (): void {
    [, $licence] = ledgerSchool(6);
    OrganizationTestSupport::openInvoices();
    $before = ledgerColumns($licence);
    $invoices = app(OrganizationInvoiceService::class);
    $invoice = $invoices->issue(
        $licence->organization,
        $licence,
        app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 7, OrganizationQuoteService::CHANNEL_INVOICE),
        OrganizationInvoice::KIND_RENEWAL,
    );
    $invoices->markPaid($invoice, ledgerStaff(), 'MT-940-RETURN');

    $entry = $licence->entries()->where('organization_invoice_id', $invoice->getKey())->sole();
    expect((int) $entry->seats)->toBe(7)
        ->and($entry->status)->toBe('applied')
        ->and($licence->refresh()->current_period_ends_at->toDateTimeString())->not->toBe($before[3]);

    DB::transaction(fn () => app(OrganizationLicenceService::class)->reverseForPayment($entry->payment, 'refund'));

    expect(ledgerColumns($licence))->toBe($before);
});

it('changes no seats for a payment without a row or a part of the money, and tells our staff', function (string $case): void {
    [$owner, $licence] = ledgerSchool(6);
    $intent = ledgerPay(ledgerPeriodOrder($owner, $licence, 6));
    $payment = $intent->payment;

    if ($case === 'no row') {
        $licence->entries()->where('payment_id', $payment->getKey())->delete();
        OrganizationTestSupport::licence(OrganizationTestSupport::organization(), 3);
    }

    $before = ledgerColumns($licence);

    $case === 'no row'
        ? ledgerReturn($intent)
        : app(OrganizationLicenceService::class)->reportPartialRefund($payment);

    expect(ledgerColumns($licence))->toBe($before)
        ->and(OrganizationAuditLog::query()->where('action', 'licence.refund_review')->sole()->context['reason'])
        ->toBe($case === 'no row' ? 'refund_without_entry' : 'partial_refund');

    Bus::assertDispatchedTimes(SendLicenceReviewAlertJob::class, 1);
})->with(['no row', 'a part']);

it('gives out no seat until the used number is below the paid one after a return', function (): void {
    [$owner, $licence] = ledgerSchool(3);
    $intent = ledgerPay(ledgerSeatsOrder($owner, $licence, 1));
    $seats = app(SeatService::class);
    $seats->activate($licence->organization->members()->first());

    foreach (range(1, 3) as $number) {
        $member = $seats->activate(OrganizationTestSupport::member($licence->organization));
    }

    ledgerReturn($intent);

    expect((int) $licence->refresh()->seats_paid)->toBe(3)
        ->and($licence->seats_used)->toBe(4)
        ->and($licence->seatsAvailable())->toBe(0);

    $seats->release($member->fresh(), OrganizationMember::RELEASE_MEMBER_LEFT);
    expect($licence->refresh()->seatsAvailable())->toBe(0);

    expect(fn () => $seats->activate(OrganizationTestSupport::member($licence->organization)))
        ->toThrow(SeatConflictException::class);
});

it('keeps the date of a receipt after the next year is bought', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $intent = ledgerPay(ledgerPeriodOrder($owner, $licence, 6));
    $receipt = fn (): array => app(PaymentReceiptService::class)->data($intent->fresh()->payment, 'uz')['receipt'];
    $before = $receipt();

    app(OrganizationLicenceService::class)->grantByAdmin($licence->organization, OrganizationTestSupport::teamPlan(), 6, 12, ledgerStaff());

    expect($before['end_date'])->not->toBeEmpty()
        ->and($receipt()['end_date'])->toBe($before['end_date']);
});

it('shows a held payment until our staff decide, whatever is granted meanwhile', function (bool $apply): void {
    [$owner, $licence] = ledgerSchool(6);
    $licences = app(OrganizationLicenceService::class);
    $staff = ledgerStaff();
    $intent = ledgerPeriodOrder($owner, $licence, 4);
    $licence->forceFill(['seats_used' => 5])->save();
    $intent = ledgerPay($intent);
    $endsAt = $licence->refresh()->current_period_ends_at->copy();

    $licences->grantByAdmin($licence->organization, OrganizationTestSupport::teamPlan(), 6, 12, $staff);

    $seen = fn (): array => [
        $licences->renewalAwaitsReview($licence->fresh()),
        app(CheckoutService::class)->licenceActivationDeferred($intent->fresh()),
        app(BillingInvariantMonitor::class)->snapshot()['organization_paid_without_active_licence'],
    ];

    expect($seen())->toBe([true, true, 1]);
    $apply || $intent->payment->forceFill(['status' => 'refunded'])->save();

    expect($licences->decide($licence->entries()->awaitingDecision()->sole(), $staff, $apply))->toBeTrue()
        ->and($seen())->toBe([false, false, 0])
        ->and($licence->refresh()->current_period_ends_at->equalTo($endsAt->copy()->addYears($apply ? 2 : 1)))->toBeTrue()
        ->and($licences->decide($licence->entries()->where('payment_id', $intent->payment->getKey())->sole(), $staff, $apply))->toBeFalse();
})->with(['applied' => true, 'money returned' => false]);

it('lets only those who manage licences decide on a held payment', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $intent = ledgerPeriodOrder($owner, $licence, 4);
    $licence->forceFill(['seats_used' => 5])->save();
    ledgerPay($intent);

    expect(fn () => app(OrganizationLicenceService::class)->decide($licence->entries()->awaitingDecision()->sole(), $owner, true))
        ->toThrow(Illuminate\Auth\Access\AuthorizationException::class)
        ->and($licence->entries()->awaitingDecision()->count())->toBe(1);
});

it('records the money when the licence part breaks', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $intent = ledgerPeriodOrder($owner, $licence, 6);
    $before = ledgerColumns($licence);
    $failed = false;

    OrganizationSubscription::updating(function (OrganizationSubscription $updating) use (&$failed): void {
        if (! $failed && $updating->isDirty('current_period_ends_at')) {
            $failed = true;

            throw new RuntimeException('broken licence');
        }
    });

    $intent = ledgerPay($intent);

    expect($failed)->toBeTrue()
        ->and($intent->status)->toBe('paid')
        ->and($intent->payment->status->value)->toBe('paid')
        ->and(ledgerColumns($licence))->toBe($before)
        ->and($licence->entries()->awaitingDecision()->sole()->reason)->toBe(SeatConflictException::PROCESSING_FAILED);

    Bus::assertDispatchedTimes(SendLicenceReviewAlertJob::class, 1);
});

it('applies an order written before the release', function (string $kind): void {
    [$owner, $licence] = ledgerSchool(6);
    $endsAt = $licence->current_period_ends_at->copy();
    $intent = $kind === 'seats' ? ledgerSeatsOrder($owner, $licence, 2) : ledgerPeriodOrder($owner, $licence, 6);
    $metadata = $intent->metadata;
    unset($metadata['seat_parts'], $metadata['duration_months']);
    $intent->forceFill(['metadata' => $metadata])->save();

    $this->travel(10)->minutes();
    ledgerPay($intent);

    expect((int) $licence->refresh()->seats_paid)->toBe($kind === 'seats' ? 8 : 6)
        ->and($licence->current_period_ends_at->equalTo($kind === 'seats' ? $endsAt : $endsAt->copy()->addYear()))->toBeTrue()
        ->and($licence->entries()->where('payment_id', $intent->payment->getKey())->sole()->ends_at->equalTo($licence->current_period_ends_at))->toBeTrue();
})->with(['seats', 'period']);

it('gives old seat orders the end they were priced to when a year was bought in between', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $endsAt = $licence->current_period_ends_at->copy();
    $intent = ledgerSeatsOrder($owner, $licence, 2);
    $metadata = $intent->metadata;
    unset($metadata['seat_parts']);
    $intent->forceFill(['metadata' => $metadata])->save();

    $this->travel(10)->minutes();
    ledgerPay(ledgerPeriodOrder($owner, $licence, 6));
    ledgerPay($intent);

    expect((int) $licence->refresh()->seats_paid)->toBe(8)
        ->and($licence->entries()->where('kind', 'seats')->sole()->ends_at->equalTo($endsAt))->toBeTrue();
});

it('applies an invoice written before the release for the term of the plan', function (): void {
    [, $licence] = ledgerSchool(6, ['duration_months' => 1]);
    $endsAt = $licence->current_period_ends_at->copy();
    OrganizationTestSupport::openInvoices();
    $invoices = app(OrganizationInvoiceService::class);
    $invoice = $invoices->issue(
        $licence->organization,
        $licence,
        app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 6, OrganizationQuoteService::CHANNEL_INVOICE),
        OrganizationInvoice::KIND_RENEWAL,
    );
    expect($invoice->duration_months)->toBe(12);
    $invoice->forceFill(['duration_months' => null])->save();

    $invoices->markPaid($invoice, ledgerStaff(), 'MT-940-OLD');

    expect($licence->refresh()->current_period_ends_at->equalTo($endsAt->copy()->addYear()))->toBeTrue();
});

it('leaves a licence without rows as it stands, hour after hour', function (): void {
    [, $licence] = ledgerSchool(6);
    $member = app(SeatService::class)->activate(OrganizationTestSupport::member($licence->organization));
    $before = ledgerColumns($licence);

    $this->artisan('organizations:maintain')->assertExitCode(0);
    $this->travel(200)->days();
    $this->artisan('organizations:maintain')->assertExitCode(0);

    expect(ledgerColumns($licence))->toBe($before)
        ->and($member->refresh()->hasLiveSeat())->toBeTrue()
        ->and(OrganizationLicenceEntry::query()->count())->toBe(0);
});

it('shows the row of a running licence first and writes it only when told', function (): void {
    $staff = User::factory()->create();
    [, $licence] = ledgerSchool(6, ['granted_by_admin_id' => $staff->getKey(), 'current_period_ends_at' => now()->addDays(363), 'ends_at' => now()->addDays(363)]);
    OrganizationTestSupport::licence(OrganizationTestSupport::organization(), 3, ['status' => 'expired', 'current_period_ends_at' => now()->subDay()]);
    $before = ledgerColumns($licence);

    $this->artisan('organizations:record-licence-entries')->expectsOutputToContain('would_write=1')->assertExitCode(0);
    expect(OrganizationLicenceEntry::query()->count())->toBe(0);

    $this->artisan('organizations:record-licence-entries', ['--write' => true])->expectsOutputToContain('written=1')->assertExitCode(0);
    $this->artisan('organizations:record-licence-entries', ['--write' => true])->expectsOutputToContain('written=0')->assertExitCode(0);

    $entry = OrganizationLicenceEntry::query()->sole();
    $term = app(OrganizationLicenceLedger::class)->termAt($licence->fresh(), now());

    expect(ledgerColumns($licence))->toBe($before)
        ->and($entry->organization_subscription_id)->toBe((int) $licence->getKey())
        ->and($entry->granted_by_admin_id)->toBe((int) $staff->getKey())
        ->and((int) $entry->seats)->toBe(6)
        ->and($term->seats)->toBe(6)
        ->and($term->endsAt->toDateTimeString())->toBe($before[3])
        ->and(app(OrganizationLicenceLedger::class)->differsFromColumns($licence->fresh(), $term))->toBeFalse();
});

it('gives one grant for two presses of the same window', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licences = app(OrganizationLicenceService::class);
    $staff = User::factory()->create();

    $first = $licences->grantByAdmin($organization, OrganizationTestSupport::teamPlan(), 6, 12, $staff, 'window-1');
    $second = $licences->grantByAdmin($organization->fresh(), OrganizationTestSupport::teamPlan(), 6, 12, $staff, 'window-1');

    expect($second->current_period_ends_at->equalTo($first->current_period_ends_at))->toBeTrue()
        ->and(OrganizationLicenceEntry::query()->count())->toBe(1);

    $third = $licences->grantByAdmin($organization->fresh(), OrganizationTestSupport::teamPlan(), 6, 12, $staff, 'window-2');
    expect($third->current_period_ends_at->equalTo($first->current_period_ends_at->copy()->addYear()))->toBeTrue();
});

it('renders the receipt anew and mails it once our staff applied the payment', function (): void {
    Bus::fake([SendLicenceReviewAlertJob::class, App\Jobs\SendPaymentReceiptEmailJob::class]);
    Illuminate\Support\Facades\Storage::fake('local');
    [$owner, $licence] = ledgerSchool(6);
    $intent = ledgerPeriodOrder($owner, $licence, 4);
    $licence->forceFill(['seats_used' => 5])->save();
    $intent = ledgerPay($intent);
    $receipts = app(PaymentReceiptService::class);
    $held = [$receipts->generate($intent->payment, 'uz'), $receipts->generate($intent->payment, 'en')];
    Bus::assertNotDispatched(App\Jobs\SendPaymentReceiptEmailJob::class);

    app(OrganizationLicenceService::class)->decide($licence->entries()->awaitingDecision()->sole(), ledgerStaff(), true);

    foreach ($held as $receipt) {
        Illuminate\Support\Facades\Storage::disk('local')->assertMissing($receipt->path);
    }

    Bus::assertDispatchedTimes(App\Jobs\SendPaymentReceiptEmailJob::class, 1);
    expect($receipts->data($intent->payment->fresh(), 'uz')['receipt']['end_date'])->not->toBeEmpty();
});

it('counts added seats that still run when the next year is bought again', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $year = ledgerPay(ledgerPeriodOrder($owner, $licence, 6));
    ledgerPay(ledgerSeatsOrder($owner, $licence, 1));
    ledgerReturn($year);

    $again = ledgerPay(ledgerPeriodOrder($owner, $licence, 99));

    expect(data_get($again->metadata, 'licence_activation_error'))->toBe(SeatConflictException::SEATS_OVER_LIMIT)
        ->and((int) $licence->refresh()->seats_paid)->toBe(7);
});

it('sends our staff to the page of the school without naming it', function (): void {
    [, $licence] = ledgerSchool(6);
    config()->set('edugames.contact.telegram_chat_id', '100');
    $sent = '';
    $client = Mockery::mock(App\Services\Notifications\TelegramBotApiClient::class);
    $client->shouldReceive('sendMessage')->once()->andReturnUsing(function (string $chat, string $text) use (&$sent): bool {
        $sent = $text;

        return true;
    });

    (new SendLicenceReviewAlertJob((int) $licence->organization_id, 5, SeatConflictException::NEXT_YEAR_PAID))->handle($client);

    preg_match('#https?://\S+#', $sent, $link);
    expect($sent)->not->toContain($licence->organization->name);

    $this->actingAs(ledgerStaff(), 'admin')->get($link[0])->assertOk();
});

/**
 * @return array{0: User, 1: OrganizationSubscription, 2: Carbon}
 */
function ledgerSmallerNextTerm(int $seated): array
{
    [$owner, $licence] = ledgerSchool(6);

    foreach (range(1, $seated) as $seat) {
        app(SeatService::class)->activate(OrganizationTestSupport::member($licence->organization));
    }

    ledgerPay(ledgerPeriodOrder($owner, $licence->fresh(), $seated === 3 ? 4 : $seated));

    return [$owner, $licence->fresh(), $licence->fresh()->current_period_starts_at->copy()->addYear()];
}

function ledgerInvite(User $owner, OrganizationSubscription $licence, string $email): ?array
{
    return app(InviteService::class)->issueWithinSeats($licence->organization, $licence->fresh(), [$email], OrganizationRole::Teacher, $owner);
}

it('admits nobody above the seats of a smaller term that has begun', function (int $secondsFromBoundary, bool $jobFirst, int $seatsUsed): void {
    [$owner, $licence, $boundary] = ledgerSmallerNextTerm(3);
    $this->travelTo($boundary->copy()->subMinute());
    $teachers = collect(['a@school.test', 'b@school.test'])->map(fn (string $email): User => User::factory()->create(['email' => $email]));
    $invites = $teachers->map(fn (User $teacher): OrganizationInvite => ledgerInvite($owner, $licence, $teacher->email)[0]['invite']);

    $this->travelTo($boundary->copy()->addSeconds($secondsFromBoundary));

    if ($jobFirst) {
        $this->artisan('organizations:maintain')->assertExitCode(0);
    }

    foreach ([0, 1] as $index) {
        try {
            app(SeatService::class)->acceptInvite($invites[$index]->fresh(), $teachers[$index]);
        } catch (HttpExceptionInterface|SeatConflictException) {
        }
    }

    $this->artisan('organizations:maintain')->assertExitCode(0);
    $this->artisan('organizations:maintain')->assertExitCode(0);

    expect((int) $licence->refresh()->seats_used)->toBe($seatsUsed)
        ->and((int) $licence->seats_paid)->toBe($secondsFromBoundary < 0 ? 6 : 4);
})->with([
    'a second before, accepted first' => [-1, false, 5],
    'a second before, job first' => [-1, true, 5],
    'at the boundary, accepted first' => [0, false, 4],
    'at the boundary, job first' => [0, true, 4],
    'a second after, accepted first' => [1, false, 4],
    'a second after, job first' => [1, true, 4],
]);

it('reads the smaller term before it offers a seat, approves a request or resumes one', function (string $admission): void {
    [$owner, $licence, $boundary] = ledgerSmallerNextTerm(4);
    $licence->forceFill(['seats_paid' => 6])->save();
    $teacher = User::factory()->create(['email' => 'late@school.test']);
    $this->travelTo($boundary);

    $admit = match ($admission) {
        'invitation' => fn () => expect(ledgerInvite($owner, $licence, $teacher->email))->toBeNull(),
        'approval' => function () use ($owner, $licence, $teacher): void {
            $request = OrganizationJoinRequest::query()->create([
                'organization_id' => $licence->organization_id,
                'user_id' => $teacher->getKey(),
                'status' => OrganizationJoinRequest::STATUS_PENDING,
            ]);

            expect(fn () => app(OrganizationService::class)->decideJoinRequest($request->fresh(), $owner, true, $request->fresh()->updated_at->getTimestamp()))
                ->toThrow(SeatConflictException::class);
        },
        'resumption' => function () use ($owner, $licence, $teacher): void {
            $member = OrganizationTestSupport::member($licence->organization, $teacher);

            expect(fn () => app(SeatService::class)->change($member, $owner, null, 'resume'))
                ->toThrow(SeatConflictException::class);
        },
    };

    $admit();

    expect((int) $licence->refresh()->seats_used)->toBe(4);
})->with(['invitation', 'approval', 'resumption']);

it('reads the smaller term before an invitation already sent is accepted', function (): void {
    [$owner, $licence, $boundary] = ledgerSmallerNextTerm(4);
    $licence->forceFill(['seats_paid' => 6])->save();
    $teacher = User::factory()->create(['email' => 'accepting@school.test']);
    $this->travelTo($boundary->copy()->subMinute());
    $issued = ledgerInvite($owner, $licence, $teacher->email);
    $invite = OrganizationInvite::query()->where('organization_id', $licence->organization_id)->sole();
    $this->travelTo($boundary);

    $refused = null;

    try {
        app(InviteService::class)->accept($invite->fresh(), $teacher);
    } catch (Throwable $exception) {
        $refused = $exception::class;
    }

    expect($issued)->not->toBeNull()
        ->and($refused)->not->toBeNull()
        ->and((int) $licence->refresh()->seats_used)->toBe(4)
        ->and(OrganizationMember::query()->where('organization_id', $licence->organization_id)->where('seat_status', 'active')->count())->toBe(4);
});

/**
 * The running year was paid back while the next one is already paid.
 *
 * @return array{0: OrganizationSubscription, 1: PaymentIntent, 2: PaymentIntent}
 */
function ledgerRefundedTerm(): array
{
    $owner = User::factory()->create();
    $plan = OrganizationTestSupport::teamPlan();
    $licence = app(OrganizationLicenceService::class)->createPending(
        OrganizationTestSupport::organization($owner),
        $plan,
        app(OrganizationQuoteService::class)->quote($plan, 6),
        'card',
    );
    $running = ledgerPay(ledgerPeriodOrder($owner, $licence, 6));
    $next = ledgerPay(ledgerPeriodOrder($owner, $licence->refresh(), 8));
    $running->payment->forceFill(['status' => 'refunded', 'refunded_at' => now()])->save();
    ledgerReturn($running);

    return [$licence, $running, $next];
}

it('remembers what our staff decided about a refunded term with a later year paid', function (bool $keep): void {
    [$licence, $yearA, $yearB] = ledgerRefundedTerm();
    $plan = OrganizationTestSupport::teamPlan();
    $staff = ledgerStaff();
    $licences = app(OrganizationLicenceService::class);
    $waiting = $licence->entries()->awaitingDecision()->sole();
    $next = $licence->entries()->where('payment_id', $yearB->payment->getKey())->sole()->getAttributes();

    expect($licences->decide($waiting, $staff, $keep))->toBeTrue();

    $this->artisan('organizations:maintain')->assertExitCode(0);
    ledgerReturn($yearA);

    $decided = $waiting->fresh();
    $leftovers = app(BillingInvariantMonitor::class)->snapshot()['organization_rows_left_by_refund'];

    expect($leftovers)->toBe(0)
        ->and($decided->awaitsDecision())->toBeFalse()
        ->and($decided->decided_by_admin_id)->toBe((int) $staff->getKey())
        ->and($licence->entries()->where('payment_id', $yearB->payment->getKey())->sole()->getAttributes())->toBe($next)
        ->and($licence->refresh()->isUsable())->toBe($keep)
        ->and([$decided->status, $decided->reason])->toBe($keep ? ['applied', 'refund_kept'] : ['reversed', 'returned']);

    if ($keep) {
        expect((int) $licence->seats_paid)->toBe(6)
            ->and($licences->terms($licence)['running']->seats)->toBe(6)
            ->and($licences->seatsQuote($licence, $plan, 1)['added_seats'])->toBe(1);
    }
})->with(['kept' => [true], 'returned' => [false]]);

it('still flags a refunded term nobody has decided about', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $intent = ledgerPay(ledgerPeriodOrder($owner, $licence, 6));
    $intent->payment->forceFill(['status' => 'refunded', 'refunded_at' => now()])->save();

    expect(app(BillingInvariantMonitor::class)->snapshot()['organization_rows_left_by_refund'])->toBe(1)
        ->and($licence->entries()->where('payment_id', $intent->payment->getKey())->sole()->isLeftByRefund())->toBeTrue();
});

/**
 * @return array{0: User, 1: OrganizationSubscription, 2: Payment, 3: Closure}
 */
function ledgerUnrecorded(string $channel, stdClass $storage): array
{
    [$owner, $licence] = ledgerSchool(6);
    $storage->broken = true;
    OrganizationLicenceEntry::creating(function () use ($storage): void {
        if ($storage->broken) {
            throw new RuntimeException('entries unavailable');
        }
    });

    if ($channel === 'card') {
        $intent = ledgerPay(ledgerPeriodOrder($owner, $licence, 6));

        return [$owner, $licence, $intent->payment, fn () => ledgerPay($intent)];
    }

    OrganizationTestSupport::openInvoices();
    $invoices = app(OrganizationInvoiceService::class);
    $invoice = $invoices->issue(
        $licence->organization,
        $licence,
        app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 6, OrganizationQuoteService::CHANNEL_INVOICE),
        OrganizationInvoice::KIND_RENEWAL,
    );
    $staff = ledgerStaff();
    $invoices->markPaid($invoice, $staff, 'MT-940-HELD');
    $payment = Payment::query()->where('organization_subscription_id', $licence->getKey())->sole();

    return [$owner, $licence, $payment, fn () => $invoices->markPaid($invoice->fresh(), $staff, 'MT-940-HELD')];
}

function ledgerFailures(Payment $payment): int
{
    return OrganizationAuditLog::query()
        ->where('action', 'licence.recovery_failed')
        ->where('context->payment_id', (int) $payment->getKey())
        ->count();
}

it('writes one review row for a captured payment once storage is back', function (string $channel): void {
    $storage = new stdClass;
    [, $licence, $payment, $repeat] = ledgerUnrecorded($channel, $storage);
    $before = ledgerColumns($licence);

    expect($payment->status->value)->toBe('paid')
        ->and($licence->entries()->count())->toBe(0)
        ->and(app(OrganizationLicenceService::class)->awaitsReview($licence->fresh()))->toBeTrue();

    $this->artisan('organizations:maintain')
        ->expectsOutputToContain('oldest_unrecorded_payment='.$payment->getKey())
        ->assertExitCode(0);

    expect($licence->entries()->count())->toBe(0)
        ->and(ledgerFailures($payment))->toBe(1);

    $storage->broken = false;
    $this->artisan('organizations:maintain')->assertExitCode(0);
    $this->artisan('organizations:maintain')->assertExitCode(0);
    $repeat();

    $held = $licence->entries()->sole();

    expect([$held->status, $held->reason, (int) $held->payment_id])->toBe(['deferred', SeatConflictException::PROCESSING_FAILED, (int) $payment->getKey()])
        ->and(ledgerColumns($licence))->toBe($before)
        ->and(Payment::query()->where('organization_subscription_id', $licence->getKey())->count())->toBe(1);

    $staff = ledgerStaff();
    $licences = app(OrganizationLicenceService::class);

    expect($licences->decide($held, $staff, true))->toBeTrue()
        ->and($licences->decide($held, $staff, true))->toBeFalse()
        ->and($licence->entries()->where('payment_id', $payment->getKey())->sole()->status)->toBe('applied');
})->with(['card', 'invoice']);

it('stops retrying a payment it cannot record and leaves it to our staff', function (): void {
    $storage = new stdClass;
    [, $licence, $payment] = ledgerUnrecorded('card', $storage);
    $staff = ledgerStaff();
    $licences = app(OrganizationLicenceService::class);

    foreach (range(1, 7) as $hour) {
        $this->artisan('organizations:maintain')->assertExitCode(0);
    }

    expect(ledgerFailures($payment))->toBe(5)
        ->and(fn () => $licences->recordHeldFor($licence->organization, $payment, $staff))->toThrow(RuntimeException::class)
        ->and(AdminAuditLog::query()->where('action', 'payment.review_row_requested')->count())->toBe(1)
        ->and($licence->entries()->count())->toBe(0);

    $storage->broken = false;
    $this->artisan('organizations:maintain')->assertExitCode(0);
    expect($licence->entries()->count())->toBe(0);

    expect($licences->recordHeldFor($licence->organization, $payment, $staff))->toBeTrue()
        ->and($licences->recordHeldFor($licence->organization, $payment, $staff))->toBeFalse()
        ->and($licence->entries()->sole()->status)->toBe('deferred');
});

it('offers our staff the oldest unrecorded payment in the panel', function (): void {
    $storage = new stdClass;
    [, $licence] = ledgerUnrecorded('card', $storage);
    $storage->broken = false;
    $this->actingAs(ledgerStaff());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $page = ['ownerRecord' => $licence->organization, 'pageClass' => ViewOrganization::class];

    Livewire::test(LicenceReviewsRelationManager::class, $page)
        ->callAction(TestAction::make('recordHeldPayment')->table())
        ->assertActionHidden(TestAction::make('recordHeldPayment')->table());

    expect($licence->entries()->sole()->status)->toBe('deferred');
});

it('keeps the panel action from those who may not manage licences', function (): void {
    $storage = new stdClass;
    [$owner, $licence, $payment] = ledgerUnrecorded('card', $storage);

    expect(fn () => app(OrganizationLicenceService::class)->recordHeldFor($licence->organization, $payment, $owner))
        ->toThrow(Illuminate\Auth\Access\AuthorizationException::class)
        ->and(AdminAuditLog::query()->where('action', 'payment.review_row_requested')->count())->toBe(0);
});

it('holds a payment its school was granted a period after, until our staff say it is another purchase', function (): void {
    $storage = new stdClass;
    [, $licence, $payment] = ledgerUnrecorded('card', $storage);
    $storage->broken = false;
    $staff = ledgerStaff();
    $licences = app(OrganizationLicenceService::class);

    $this->travel(1)->hours();
    $licences->grantByAdmin($licence->organization, OrganizationTestSupport::teamPlan(), 6, 12, $staff);
    $endsAt = $licence->refresh()->current_period_ends_at->copy();
    $this->artisan('organizations:maintain')->assertExitCode(0);
    $held = $licence->entries()->awaitingDecision()->sole();

    $grants = $licences->grantIdsSince($licence->refresh(), $held);

    expect($licences->overlapsGrant($held))->toBeTrue()
        ->and(fn () => $licences->decide($held, $staff, true))->toThrow(ValidationException::class)
        ->and(fn () => $licences->decide($held, $staff, true, separateFromGrant: true))->toThrow(ValidationException::class)
        ->and(fn () => $licences->decide($held, $staff, true, reviewedGrantIds: $grants))->toThrow(ValidationException::class, __('admin.organizations.review_grant_overlap'))
        ->and($licence->refresh()->current_period_ends_at->equalTo($endsAt))->toBeTrue()
        ->and($held->fresh()->status)->toBe('deferred')
        ->and(AdminAuditLog::query()->where('action', 'payment.applied_beside_grant')->count())->toBe(0);

    expect($licences->decide($held, $staff, true, separateFromGrant: true, reviewedGrantIds: $grants))->toBeTrue()
        ->and($licence->refresh()->current_period_ends_at->equalTo($endsAt->copy()->addYear()))->toBeTrue()
        ->and(AdminAuditLog::query()->where('action', 'payment.applied_beside_grant')->sole()->after['payment_id'])->toBe($payment->displayReference());
});

it('asks the panel for the same word before it applies a payment beside a grant', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $intent = ledgerPeriodOrder($owner, $licence, 4);
    $licence->forceFill(['seats_used' => 5])->save();
    ledgerPay($intent);
    $staff = ledgerStaff();
    $this->travel(1)->hours();
    app(OrganizationLicenceService::class)->grantByAdmin($licence->organization, OrganizationTestSupport::teamPlan(), 6, 12, $staff);
    $held = $licence->entries()->awaitingDecision()->sole();
    $this->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $apply = TestAction::make('applyEntry')->table($held);
    $panel = fn () => Livewire::test(LicenceReviewsRelationManager::class, ['ownerRecord' => $licence->organization, 'pageClass' => ViewOrganization::class]);

    $panel()->callAction($apply)->assertHasActionErrors(['separate_from_grant']);
    expect($held->fresh()->status)->toBe('deferred');

    $panel()->callAction($apply, data: ['separate_from_grant' => true])->assertHasNoActionErrors();
    expect($held->fresh()->status)->toBe('applied');
});

it('records the payment the panel showed, or nothing when that one has been dealt with', function (bool $dealtWith): void {
    $storage = new stdClass;
    [$owner, $licence, $shown] = ledgerUnrecorded('card', $storage);
    $later = Payment::query()->whereKey(ledgerPay(ledgerPeriodOrder($owner, $licence, 6))->payment->getKey())->sole();
    $shown->forceFill(['paid_at' => now()->subDay()])->save();
    $storage->broken = false;
    $staff = ledgerStaff();
    $this->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $panel = Livewire::test(LicenceReviewsRelationManager::class, ['ownerRecord' => $licence->organization, 'pageClass' => ViewOrganization::class])
        ->mountAction(TestAction::make('recordHeldPayment')->table());

    if ($dealtWith) {
        app(OrganizationLicenceService::class)->recordHeldFor($licence->organization, $shown, $staff);
    }

    $panel->callMountedAction();

    expect($licence->entries()->where('payment_id', $later->getKey())->count())->toBe(0)
        ->and($licence->entries()->where('payment_id', $shown->getKey())->count())->toBe(1)
        ->and(AdminAuditLog::query()->where('action', 'payment.review_row_requested')->count())->toBe(1);
})->with(['resolved while the dialog was open' => true, 'still waiting' => false]);

it('keeps the pinned payment out of the reach of the browser', function (): void {
    [, $licence] = ledgerSchool(6);
    $this->actingAs(ledgerStaff());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $panel = Livewire::test(LicenceReviewsRelationManager::class, ['ownerRecord' => $licence->organization, 'pageClass' => ViewOrganization::class]);

    expect(fn () => $panel->set('shownPaymentId', 1))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('keeps the reviewed grants out of the reach of the browser', function (string $path, mixed $value): void {
    [, $licence] = ledgerSchool(6);
    $this->actingAs(ledgerStaff());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $panel = Livewire::test(LicenceReviewsRelationManager::class, ['ownerRecord' => $licence->organization, 'pageClass' => ViewOrganization::class]);

    expect(fn () => $panel->set($path, $value))->toThrow(CannotUpdateLockedPropertyException::class);
})->with([
    'the whole list' => ['reviewedGrantIds', [1]],
    'one id added to it' => ['reviewedGrantIds.0', 1],
]);

it('reads the role again under the lock before it writes the row', function (): void {
    $storage = new stdClass;
    [, $licence, $payment] = ledgerUnrecorded('card', $storage);
    $storage->broken = false;
    $staff = ledgerStaff();
    $staff->can('manageLicence', $licence->organization);
    User::query()->findOrFail($staff->getKey())->removeRole(config('admin.roles.superadmin'));

    expect(fn () => app(OrganizationLicenceService::class)->recordHeldFor($licence->organization, $payment, $staff))
        ->toThrow(AuthorizationException::class)
        ->and($licence->entries()->count())->toBe(0);
});

function ledgerAttempts(Payment $payment): array
{
    return app(LicenceRecoveryCounter::class)->states([(int) $payment->getKey()])[(int) $payment->getKey()] ?? [];
}

function ledgerOtherWorkerFailed(Payment $payment, bool $alerted): void
{
    $written = false;
    Event::listen(TransactionRolledBack::class, function () use (&$written, $payment, $alerted): void {
        if ($written) {
            return;
        }

        $written = true;
        $counter = app(LicenceRecoveryCounter::class);
        $counter->countFailure((int) $payment->getKey());
        $alerted && $counter->claimAlert((int) $payment->getKey(), OrganizationLicenceService::RECOVERY_ATTEMPTS);
    });
}

it('raises one alert when another worker carries the failures past the limit', function (bool $alreadyRaised): void {
    $storage = new stdClass;
    [, , $payment] = ledgerUnrecorded('card', $storage);

    foreach (range(1, 4) as $hour) {
        $this->artisan('organizations:maintain')->assertExitCode(0);
    }

    $alerts = Bus::dispatched(SendLicenceReviewAlertJob::class)->count();
    ledgerOtherWorkerFailed($payment, $alreadyRaised);
    $this->artisan('organizations:maintain')->assertExitCode(0);

    expect(ledgerAttempts($payment))->toBe(['attempts' => 6, 'alerted' => true])
        ->and(Bus::dispatched(SendLicenceReviewAlertJob::class)->count() - $alerts)->toBe($alreadyRaised ? 0 : 1)
        ->and(OrganizationAuditLog::query()->where('context->alerted', true)->count())->toBe($alreadyRaised ? 0 : 1);
})->with(['not yet raised' => false, 'raised by the other worker' => true]);

it('keeps the limit and the one alert while the audit log cannot be written', function (): void {
    $storage = new stdClass;
    [, , $payment] = ledgerUnrecorded('card', $storage);
    OrganizationAuditLog::creating(function (OrganizationAuditLog $log): void {
        if ($log->action === 'licence.recovery_failed') {
            throw new RuntimeException('audit unavailable');
        }
    });
    $alerts = Bus::dispatched(SendLicenceReviewAlertJob::class)->count();
    $raised = [];

    foreach (range(1, 8) as $hour) {
        $this->artisan('organizations:maintain')->assertExitCode(0);
        $raised[] = Bus::dispatched(SendLicenceReviewAlertJob::class)->count() - $alerts;
    }

    expect($raised)->toBe([0, 0, 0, 0, 1, 1, 1, 1])
        ->and(ledgerFailures($payment))->toBe(0)
        ->and(ledgerAttempts($payment))->toBe(['attempts' => 5, 'alerted' => true]);
});

it('tells our staff once a day when a failed attempt cannot be counted', function (bool $readable): void {
    $storage = new stdClass;
    ledgerUnrecorded('card', $storage);
    $this->app->bind(LicenceRecoveryCounter::class, fn (): LicenceRecoveryCounter => new class($readable) extends LicenceRecoveryCounter
    {
        public function __construct(private readonly bool $readable) {}

        public function states(array $paymentIds): array
        {
            return $this->readable ? parent::states($paymentIds) : throw new RuntimeException('counter unavailable');
        }

        public function countFailure(int $paymentId): void
        {
            throw new RuntimeException('counter unavailable');
        }
    });
    $alerts = Bus::dispatched(SendLicenceReviewAlertJob::class)->count();
    $raised = function (int $runs) use ($alerts): int {
        foreach (range(1, $runs) as $hour) {
            $this->artisan('organizations:maintain')->assertExitCode(0);
        }

        return Bus::dispatched(SendLicenceReviewAlertJob::class)->count() - $alerts;
    };

    expect($raised(3))->toBe(1);

    $this->travel(25)->hours();

    expect($raised(3))->toBe(2);
})->with(['read but not written' => true, 'neither read nor written' => false]);

it('raises the alert again on the next run when Telegram refused it or no chat is set', function (string $chatId): void {
    $storage = new stdClass;
    [$payment] = ledgerExhausted($storage, 1);
    $counter = app(LicenceRecoveryCounter::class);
    $id = (int) $payment->getKey();
    config(['edugames.contact.telegram_chat_id' => $chatId]);
    $this->mock(TelegramBotApiClient::class)->shouldReceive(['sendMessage' => false, 'lastStatus' => 429]);
    $send = fn (string $reason) => SendLicenceReviewAlertJob::dispatchSync(1, $id, $reason);
    Bus::swap(Bus::getFacadeRoot()->dispatcher);

    expect($counter->states([$id])[$id]['alerted'])->toBeTrue();
    $send(SeatConflictException::NEXT_YEAR_PAID);
    expect($counter->states([$id])[$id]['alerted'])->toBeTrue();
    $send(SeatConflictException::PROCESSING_FAILED);
    expect($counter->states([$id])[$id]['alerted'])->toBeFalse();
})->with(['refused' => '-100', 'no chat' => '']);

it('raises the alert the queue refused on the next run, and only once', function (): void {
    $storage = new stdClass;
    [, , $payment] = ledgerUnrecorded('card', $storage);
    $queue = new class(Bus::getFacadeRoot()->dispatcher, [SendLicenceReviewAlertJob::class]) extends BusFake
    {
        public bool $down = true;

        public function dispatch($command)
        {
            throw_if($this->down && $command instanceof SendLicenceReviewAlertJob, new RuntimeException('queue down'));

            return parent::dispatch($command);
        }
    };
    Bus::swap($queue);

    foreach (range(1, 6) as $hour) {
        $this->artisan('organizations:maintain')->assertExitCode(0);
    }

    expect(ledgerAttempts($payment))->toBe(['attempts' => 5, 'alerted' => false]);

    $queue->down = false;
    $this->artisan('organizations:maintain')->assertExitCode(0);
    $this->artisan('organizations:maintain')->assertExitCode(0);

    expect(ledgerAttempts($payment))->toBe(['attempts' => 5, 'alerted' => true])
        ->and($queue->dispatched(SendLicenceReviewAlertJob::class)->count())->toBe(1);
});

function ledgerExhausted(stdClass $storage, int $payments): array
{
    $exhausted = [];

    foreach (range(1, $payments) as $number) {
        [, , $payment] = ledgerUnrecorded('card', $storage);
        $counter = app(LicenceRecoveryCounter::class);

        foreach (range(1, OrganizationLicenceService::RECOVERY_ATTEMPTS) as $attempt) {
            $counter->countFailure((int) $payment->getKey());
        }

        $counter->claimAlert((int) $payment->getKey(), OrganizationLicenceService::RECOVERY_ATTEMPTS);

        $exhausted[] = $payment;
    }

    return $exhausted;
}

function ledgerRecoveryReads(): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    app(OrganizationLicenceService::class)->recoverUnrecorded();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

it('reads eight exhausted payments with no more queries than one', function (): void {
    $storage = new stdClass;
    ledgerExhausted($storage, 1);
    $one = ledgerRecoveryReads();
    ledgerExhausted($storage, 7);
    $storage->broken = false;

    expect(ledgerRecoveryReads())->toBe($one)
        ->and($one)->toBe(4)
        ->and(OrganizationLicenceEntry::query()->count())->toBe(0);
});

it('never reads the held payments in one unbounded query', function (): void {
    $storage = new stdClass;
    ledgerExhausted($storage, 2);
    $storage->broken = false;

    DB::flushQueryLog();
    DB::enableQueryLog();
    app(OrganizationLicenceService::class)->recoverUnrecorded();
    DB::disableQueryLog();

    $unbounded = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $sql): bool => str_contains($sql, 'from "payments"') && ! str_contains($sql, 'limit'))
        ->values()
        ->all();

    expect($unbounded)->toBe([]);
});

it('writes the rows of a batch oldest payment first and passes over the exhausted ones', function (): void {
    $storage = new stdClass;
    [$exhausted] = ledgerExhausted($storage, 1);
    [, , $newer] = ledgerUnrecorded('card', $storage);
    [, , $older] = ledgerUnrecorded('card', $storage);
    $older->forceFill(['paid_at' => now()->subDay()])->save();
    $storage->broken = false;

    expect(app(OrganizationLicenceService::class)->recoverUnrecorded())->toBe(2)
        ->and(OrganizationLicenceEntry::query()->orderBy('id')->pluck('payment_id')->all())->toBe([(int) $older->getKey(), (int) $newer->getKey()])
        ->and(OrganizationLicenceEntry::query()->where('payment_id', $exhausted->getKey())->count())->toBe(0);
});

it('reads the payment again under the lock before it writes the row', function (string $change): void {
    $storage = new stdClass;
    [, $licence, $payment] = ledgerUnrecorded('card', $storage);
    [, $other] = ledgerSchool(6);
    $storage->broken = false;
    AdminAuditLog::created(function () use ($change, $payment, $other): void {
        $change === 'moved to another school'
            ? $payment->newQuery()->whereKey($payment->getKey())->update(['organization_subscription_id' => $other->getKey()])
            : PaymentIntent::query()->whereKey($payment->payment_intent_id)->update(['metadata' => null]);
    });

    expect(app(OrganizationLicenceService::class)->recordHeldFor($licence->organization, $payment, ledgerStaff()))->toBeFalse()
        ->and(OrganizationLicenceEntry::query()->count())->toBe(0);
})->with(['moved to another school', 'no longer held']);

it('leaves an undated exhausted payment behind instead of reading its page again', function (): void {
    $storage = new stdClass;
    [$exhausted] = ledgerExhausted($storage, 1);
    $exhausted->newQuery()->whereKey($exhausted->getKey())->update(['paid_at' => null]);
    $storage->broken = false;

    $pages = 0;
    DB::listen(function (QueryExecuted $query) use (&$pages): void {
        if (str_contains($query->sql, 'from "payments"') && str_contains($query->sql, 'limit')) {
            $pages++;
        }

        if ($pages > 4) {
            throw new RuntimeException('the undated page was read again');
        }
    });

    app(OrganizationLicenceService::class)->recoverUnrecorded();

    expect($pages)->toBeLessThanOrEqual(3)
        ->and(OrganizationLicenceEntry::query()->where('payment_id', $exhausted->getKey())->count())->toBe(0);
});

it('writes the row of a held payment that carries no payment day, once', function (): void {
    $storage = new stdClass;
    [, , $payment] = ledgerUnrecorded('card', $storage);
    $payment->newQuery()->whereKey($payment->getKey())->update(['paid_at' => null]);
    $storage->broken = false;
    $licences = app(OrganizationLicenceService::class);

    expect($licences->recoverUnrecorded())->toBe(1)
        ->and($licences->recoverUnrecorded())->toBe(0)
        ->and(OrganizationLicenceEntry::query()->where('payment_id', $payment->getKey())->count())->toBe(1);
});

it('writes the row of an invoice payment whose note carries the prefix in another case', function (): void {
    $storage = new stdClass;
    [, , $payment] = ledgerUnrecorded('invoice', $storage);
    $payment->newQuery()->whereKey($payment->getKey())->update([
        'note' => Str::ucfirst((string) $payment->note),
    ]);
    $storage->broken = false;

    expect(app(OrganizationLicenceService::class)->recoverUnrecorded())->toBe(1)
        ->and(OrganizationLicenceEntry::query()->where('payment_id', $payment->getKey())->count())->toBe(1);
});

it('refuses the panel word when a grant arrives after the window was opened', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $intent = ledgerPeriodOrder($owner, $licence, 4);
    $licence->forceFill(['seats_used' => 5])->save();
    ledgerPay($intent);
    $staff = ledgerStaff();
    $this->travel(1)->hours();
    $licences = app(OrganizationLicenceService::class);
    $licences->grantByAdmin($licence->organization, OrganizationTestSupport::teamPlan(), 6, 12, $staff);
    $held = $licence->entries()->awaitingDecision()->sole();
    $this->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $panel = Livewire::test(LicenceReviewsRelationManager::class, ['ownerRecord' => $licence->organization, 'pageClass' => ViewOrganization::class])
        ->mountAction(TestAction::make('applyEntry')->table($held))
        ->fillForm(['separate_from_grant' => true]);

    $this->travel(1)->hours();
    $licences->grantByAdmin($licence->organization, OrganizationTestSupport::teamPlan(), 6, 12, $staff);
    $endsAt = $licence->refresh()->current_period_ends_at->copy();

    $panel->callMountedAction()->assertHasNoFormErrors();

    expect($held->fresh()->status)->toBe('deferred')
        ->and($licence->refresh()->current_period_ends_at->equalTo($endsAt))->toBeTrue()
        ->and(AdminAuditLog::query()->where('action', 'payment.applied_beside_grant')->count())->toBe(0);
    $panel->assertNotified(__('admin.organizations.review_not_applied'));
});

it('names the grants it reviewed when it applies a payment beside them', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $intent = ledgerPeriodOrder($owner, $licence, 4);
    $licence->forceFill(['seats_used' => 5])->save();
    ledgerPay($intent);
    $staff = ledgerStaff();
    $this->travel(1)->hours();
    $licences = app(OrganizationLicenceService::class);
    $licences->grantByAdmin($licence->organization, OrganizationTestSupport::teamPlan(), 6, 12, $staff);
    $held = $licence->entries()->awaitingDecision()->sole();
    $grants = $licences->grantIdsSince($licence->refresh(), $held);
    $this->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(LicenceReviewsRelationManager::class, ['ownerRecord' => $licence->organization, 'pageClass' => ViewOrganization::class])
        ->callAction(TestAction::make('applyEntry')->table($held), data: ['separate_from_grant' => true])
        ->assertHasNoActionErrors();

    expect($grants)->not->toBe([])
        ->and(AdminAuditLog::query()->where('action', 'payment.applied_beside_grant')->sole()->after['grant_entry_ids'])->toBe($grants);
});

it('reads the current term on every admission the panel and the dashboard offer', function (string $path): void {
    [$owner, $licence, $boundary] = ledgerSmallerNextTerm(3);
    $licence->forceFill(['seats_paid' => 6])->save();
    $member = OrganizationMember::query()
        ->where('organization_id', $licence->organization_id)
        ->where('seat_status', 'active')
        ->firstOrFail();
    $this->travelTo($boundary->copy()->subMinute());

    if ($path === 'role') {
        $teacher = User::factory()->create(['email' => 'waiting@school.test']);
        $member->forceFill(['role' => OrganizationRole::Admin->value])->save();

        expect(ledgerInvite($member->user, $licence, $teacher->email))->not->toBeNull();
        $this->travel(1)->seconds();
        expect(ledgerInvite($owner, $licence, 'later@school.test'))->not->toBeNull();
    }

    if ($path === 'role' || $path === 'panel') {
        app(SeatService::class)->suspend($member);
    }

    if ($path === 'activate') {
        $member->forceFill(['seat_status' => SeatStatus::PendingPersonalExpiry->value])->save();
    }

    $this->travelTo($boundary);

    match ($path) {
        'panel' => (function () use ($licence, $member): void {
            $this->actingAs(ledgerStaff(), 'admin');
            Filament::setCurrentPanel('admin');
            Livewire::test(MembersRelationManager::class, ['ownerRecord' => $licence->organization, 'pageClass' => ViewOrganization::class])
                ->callAction(TestAction::make('resumeSeat')->table($member->fresh()))
                ->assertHasNoActionErrors();
        })(),
        'activate' => $this->actingAs($member->user)
            ->post('/uz/organizations/seat/activate', ['member' => $member->getKey()])
            ->assertRedirect()
            ->assertSessionHasNoErrors(),
        'role' => (function () use ($owner, $member): void {
            $this->actingAs($owner)
                ->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
                ->patch('/uz/dashboard/organization/members/'.$member->getKey(), ['role' => 'teacher', 'seat_action' => 'resume'])
                ->assertRedirect()
                ->assertSessionHasNoErrors();

            expect(OrganizationInvite::query()->where('status', 'pending')->count())->toBe(0);
        })(),
    };

    expect($member->fresh()->seat_status->value)->toBe('active')
        ->and((int) $licence->fresh()->seats_paid)->toBe(4);
})->with(['activate', 'panel', 'role']);

it('approves a join request whose own invitation is the oldest of a smaller term', function (): void {
    [$owner, $licence, $boundary] = ledgerSmallerNextTerm(3);
    $licence->forceFill(['seats_paid' => 6])->save();
    $asking = User::factory()->create(['email' => 'asking@school.test']);
    $this->travelTo($boundary->copy()->subMinute());
    expect(ledgerInvite($owner, $licence, $asking->email))->not->toBeNull();
    $this->travel(1)->seconds();
    expect(ledgerInvite($owner, $licence, 'later@school.test'))->not->toBeNull();
    $request = OrganizationJoinRequest::query()->create([
        'organization_id' => $licence->organization_id,
        'user_id' => $asking->getKey(),
        'status' => OrganizationJoinRequest::STATUS_PENDING,
    ]);
    $this->travelTo($boundary);

    $this->actingAs($owner)
        ->post('/uz/dashboard/organization/join-requests/'.$request->getKey().'/decide', [
            'decision' => 'approve',
            'version' => $request->fresh()->updated_at->getTimestamp(),
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $member = OrganizationMember::query()->where('organization_id', $licence->organization_id)->where('user_id', $asking->getKey())->sole();

    expect($request->fresh()->status)->toBe(OrganizationJoinRequest::STATUS_APPROVED)
        ->and($member->seat_status->value)->toBe('active')
        ->and((int) $licence->fresh()->seats_paid)->toBe(4)
        ->and((int) $licence->fresh()->seats_used)->toBe(4);
});

it('refuses a join request the outstanding invitations of a smaller term leave no seat for', function (): void {
    [$owner, $licence, $boundary] = ledgerSmallerNextTerm(3);
    $licence->forceFill(['seats_paid' => 6])->save();
    $this->travelTo($boundary->copy()->subMinute());
    expect(ledgerInvite($owner, $licence, 'waiting@school.test'))->not->toBeNull();
    $this->travel(1)->seconds();
    expect(ledgerInvite($owner, $licence, 'later@school.test'))->not->toBeNull();
    $asking = User::factory()->create(['email' => 'asking@school.test']);
    $request = OrganizationJoinRequest::query()->create([
        'organization_id' => $licence->organization_id,
        'user_id' => $asking->getKey(),
        'status' => OrganizationJoinRequest::STATUS_PENDING,
    ]);
    $this->travelTo($boundary);

    $this->actingAs($owner)
        ->post('/uz/dashboard/organization/join-requests/'.$request->getKey().'/decide', [
            'decision' => 'approve',
            'version' => $request->fresh()->updated_at->getTimestamp(),
        ])
        ->assertRedirect()
        ->assertSessionHasErrors();

    expect($request->fresh()->status)->toBe(OrganizationJoinRequest::STATUS_PENDING)
        ->and((int) $licence->fresh()->seats_used)->toBe(3)
        ->and(OrganizationInvite::query()->where('status', 'pending')->count())->toBe(2);
});

/**
 * @return array{0: User, 1: OrganizationSubscription, 2: OrganizationLicenceEntry, 3: User}
 */
function ledgerHeldPeriod(int $seats = 4): array
{
    [$owner, $licence] = ledgerSchool(6);
    $intent = ledgerPeriodOrder($owner, $licence, $seats);
    $licence->forceFill(['seats_used' => 5])->save();
    ledgerPay($intent);
    test()->travel(1)->hours();

    return [$owner, $licence, $licence->entries()->awaitingDecision()->sole(), ledgerStaff()];
}

function ledgerGrant(OrganizationSubscription $licence, User $staff, int $seats = 6, int $months = 12): OrganizationLicenceEntry
{
    app(OrganizationLicenceService::class)->grantByAdmin($licence->organization, OrganizationTestSupport::teamPlan(), $seats, $months, $staff);

    return $licence->entries()->whereNotNull('granted_by_admin_id')->latest('id')->firstOrFail();
}

it('closes a held payment with the period given for it and frees the school to buy again', function (string $channel): void {
    $storage = new stdClass;
    [, $licence, $payment] = ledgerUnrecorded($channel, $storage);
    $storage->broken = false;
    $this->artisan('organizations:maintain')->assertExitCode(0);
    Bus::fake([SendLicenceReviewAlertJob::class, App\Jobs\SendPaymentReceiptEmailJob::class]);
    $this->travel(1)->hours();
    $staff = ledgerStaff();
    $held = $licence->entries()->awaitingDecision()->sole();
    $invoiceId = $held->organization_invoice_id;
    $grant = ledgerGrant($licence, $staff);
    $columns = ledgerColumns($licence);
    $licences = app(OrganizationLicenceService::class);
    $waiting = fn (): int => app(BillingInvariantMonitor::class)->snapshot()['organization_paid_without_active_licence'];

    expect($licences->awaitsReview($licence->fresh()))->toBeTrue()
        ->and($waiting())->toBe(1)
        ->and($licences->coverByGrant($held, $staff, (int) $grant->getKey()))->toBeTrue()
        ->and($licences->coverByGrant($held, $staff, (int) $grant->getKey()))->toBeFalse();

    $closed = $held->fresh();
    $covered = $grant->fresh();

    expect([$closed->status, $closed->reason, $closed->payment_id, $closed->organization_invoice_id, $closed->decided_by_admin_id])
        ->toBe(['reversed', 'covered', null, null, (int) $staff->getKey()])
        ->and([$covered->status, $covered->payment_id, $covered->organization_invoice_id])
        ->toBe(['applied', (int) $payment->getKey(), $invoiceId])
        ->and($channel === 'invoice')->toBe($invoiceId !== null)
        ->and(ledgerColumns($licence))->toBe($columns)
        ->and($licences->awaitsReview($licence->fresh()))->toBeFalse()
        ->and($waiting())->toBe(0)
        ->and(app(PaymentReceiptService::class)->data($payment->fresh(), 'uz')['documentSubtitle'])->not->toBe(__('billing.receipt.licence_deferred', [], 'uz'));

    $audit = AdminAuditLog::query()->where('action', 'payment.covered_by_grant')->sole();

    expect([$audit->after['payment_id'], $audit->after['licence_entry_id'], $audit->after['grant_entry_id']])
        ->toBe([$payment->displayReference(), (int) $held->getKey(), (int) $grant->getKey()])
        ->and(OrganizationAuditLog::query()->where('action', 'licence.payment_covered')->sole()->context['payment_id'])->toBe((int) $payment->getKey());

    Bus::assertDispatchedTimes(App\Jobs\SendPaymentReceiptEmailJob::class, $channel === 'card' ? 1 : 0);

    $this->artisan('organizations:maintain')->assertExitCode(0);
    expect($licence->entries()->awaitingDecision()->count())->toBe(0);
})->with(['card', 'invoice']);

it('takes the given period back when the payment it covered is refunded', function (): void {
    [, $licence, $held, $staff] = ledgerHeldPeriod();
    $endsAt = $licence->refresh()->current_period_ends_at->copy();
    $grant = ledgerGrant($licence, $staff);
    $licences = app(OrganizationLicenceService::class);
    $payment = $held->payment;

    expect($licence->refresh()->current_period_ends_at->equalTo($endsAt))->toBeFalse()
        ->and($licences->coverByGrant($held, $staff, (int) $grant->getKey()))->toBeTrue();

    $payment->forceFill(['status' => 'refunded', 'refunded_at' => now()])->save();
    DB::transaction(fn () => $licences->reverseForPayment($payment->fresh(), 'refund'));

    expect([$grant->fresh()->status, $grant->fresh()->reason])->toBe(['reversed', 'refunded'])
        ->and($licence->refresh()->current_period_ends_at->equalTo($endsAt))->toBeTrue()
        ->and(app(BillingInvariantMonitor::class)->snapshot()['organization_rows_left_by_refund'])->toBe(0);
});

it('lets the school buy its next year once the payment that stopped it is covered', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $intent = ledgerPeriodOrder($owner, $licence, 4);
    $licence->forceFill(['seats_used' => 5])->save();
    ledgerPay($intent);
    $licences = app(OrganizationLicenceService::class);
    $licences->expire(OrganizationTestSupport::runOut($licence));
    $this->travel(1)->hours();
    $staff = ledgerStaff();
    $held = $licence->entries()->awaitingDecision()->sole();
    $grant = ledgerGrant($licence, $staff);

    expect($licences->purchaseRefusal($licence->fresh())?->reason)->toBe(SeatConflictException::PAYMENT_UNDER_REVIEW)
        ->and($licences->coverByGrant($held, $staff, (int) $grant->getKey()))->toBeTrue()
        ->and($licences->purchaseRefusal($licence->fresh()))->toBeNull();

    ledgerPay(ledgerPeriodOrder($owner, $licence->fresh(), 6));

    expect($licence->entries()->awaitingDecision()->count())->toBe(0)
        ->and($licence->refresh()->current_period_ends_at->equalTo($grant->ends_at->copy()->addYear()))->toBeTrue();
});

it('offers no period that cannot stand for the payment', function (string $case): void {
    [$owner, $licence, $held, $staff] = ledgerHeldPeriod();
    $licences = app(OrganizationLicenceService::class);
    $grant = match ($case) {
        'fewer places' => ledgerGrant($licence, $staff, 6),
        'fewer months' => ledgerGrant($licence, $staff, 6, 6),
        default => ledgerGrant($licence, $staff),
    };

    match ($case) {
        'fewer places' => $held->forceFill(['seats' => 7])->save(),
        'given before the money' => $held->payment->forceFill(['paid_at' => now()->addMinute()])->save(),
        'already paid off the site' => $grant->forceFill(['payment_id' => Payment::query()->create([
            'public_id' => 'PAY-20261229-ABCDEF', 'user_id' => $owner->getKey(), 'plan_id' => $licence->plan_id, 'organization_subscription_id' => $licence->getKey(),
            'amount_minor' => 1, 'currency' => 'UZS', 'status' => 'paid', 'paid_at' => now(),
        ])->getKey()])->save(),
        'taken back' => $grant->forceFill(['status' => 'reversed'])->save(),
        'adopted from the columns' => $grant->forceFill(['reason' => 'adopted'])->save(),
        'day not known' => $grant->forceFill(['applied_at' => null])->save(),
        'of another school' => $grant->forceFill(['organization_subscription_id' => ledgerSchool(6)[1]->getKey()])->save(),
        'added places' => $held->forceFill(['kind' => OrganizationLicenceEntry::KIND_SEATS])->save(),
        default => null,
    };

    expect($licences->grantsCovering($held->fresh())->all())->toBe([])
        ->and(fn () => $licences->coverByGrant($held->fresh(), $staff, (int) $grant->getKey()))->toThrow(ValidationException::class)
        ->and($held->fresh()->status)->toBe('deferred')
        ->and($held->fresh()->payment_id)->not->toBeNull()
        ->and(AdminAuditLog::query()->where('action', 'payment.covered_by_grant')->count())->toBe(0);
})->with(['fewer places', 'fewer months', 'given before the money', 'already paid off the site', 'taken back', 'adopted from the columns', 'day not known', 'of another school', 'added places']);

it('leaves out a period given before the money when a later one can cover it', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $staff = ledgerStaff();
    $before = ledgerGrant($licence, $staff);
    $this->travel(1)->hours();
    $held = $licence->entries()->create([
        'kind' => OrganizationLicenceEntry::KIND_PERIOD, 'part' => 1, 'seats' => 4, 'months' => 12, 'status' => 'deferred',
        'reason' => SeatConflictException::NEXT_YEAR_PAID,
        'payment_id' => tap(new Payment, fn (Payment $payment) => $payment->forceFill([
            'public_id' => 'PAY-20261229-ABCDEF', 'user_id' => $owner->getKey(), 'plan_id' => $licence->plan_id,
            'organization_subscription_id' => $licence->getKey(), 'amount_minor' => 1, 'currency' => 'UZS', 'status' => 'paid', 'paid_at' => now(),
        ])->save())->getKey(),
    ]);
    $this->travel(1)->hours();
    $after = ledgerGrant($licence, $staff);

    expect($after->getKey())->not->toBe($before->getKey())
        ->and(app(OrganizationLicenceService::class)->grantsCovering($held->fresh())->pluck('id')->all())->toBe([(int) $after->getKey()]);
});

it('lets one given period cover one payment only', function (): void {
    [$owner, $licence, $first, $staff] = ledgerHeldPeriod();
    $second = $first->replicate();
    $copy = $first->payment->replicate(['payment_intent_id', 'external_transaction_id']);
    $copy->forceFill(['public_id' => 'PAY-20261229-ABCDEF'])->save();
    $second->payment_id = $copy->getKey();
    $second->save();
    $grant = ledgerGrant($licence, $staff);
    $licences = app(OrganizationLicenceService::class);

    expect($licences->coverByGrant($first, $staff, (int) $grant->getKey()))->toBeTrue()
        ->and(fn () => $licences->coverByGrant($second, $staff, (int) $grant->getKey()))->toThrow(ValidationException::class)
        ->and((int) $grant->fresh()->payment_id)->toBe((int) $first->payment_id)
        ->and($second->fresh()->status)->toBe('deferred')
        ->and(fn () => $licences->decide($second->fresh(), $staff, true))->toThrow(ValidationException::class, __('admin.organizations.review_grant_overlap'));
});

it('ties the payment to the period chosen among several', function (): void {
    [, $licence, $held, $staff] = ledgerHeldPeriod();
    $first = ledgerGrant($licence, $staff);
    $this->travel(1)->minutes();
    $second = ledgerGrant($licence, $staff);
    $licences = app(OrganizationLicenceService::class);

    expect($licences->grantsCovering($held->fresh())->pluck('id')->all())->toBe([(int) $first->getKey(), (int) $second->getKey()])
        ->and($licences->coverByGrant($held, $staff, (int) $second->getKey()))->toBeTrue()
        ->and($first->fresh()->payment_id)->toBeNull()
        ->and((int) $second->fresh()->payment_id)->toBe((int) $held->payment_id);
});

it('does not take a period paid for off the site for one that made up for the payment', function (): void {
    [, $licence, $held, $staff] = ledgerHeldPeriod();
    $licences = app(OrganizationLicenceService::class);
    $licences->grantByAdmin($licence->organization, OrganizationTestSupport::teamPlan(), 6, 12, $staff, 'window', ReceivedMoney::entered(1000, 'cash', now()->toDateString(), null));

    expect($licence->entries()->whereNotNull('granted_by_admin_id')->sole()->payment->isEnteredByHand())->toBeTrue()
        ->and($licences->overlapsGrant($held->fresh()))->toBeFalse()
        ->and($licences->grantsCovering($held->fresh())->all())->toBe([]);
});

/**
 * A bank transfer our staff marked paid the day after they had already given a period for it.
 *
 * @return array{0: OrganizationSubscription, 1: OrganizationInvoice, 2: User, 3: OrganizationLicenceEntry, 4: OrganizationLicenceEntry}
 */
function ledgerLateTransfer(): array
{
    [, $licence] = ledgerSchool(6);
    OrganizationTestSupport::openInvoices();
    $invoices = app(OrganizationInvoiceService::class);
    $invoice = $invoices->issue(
        $licence->organization,
        $licence,
        app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 6, OrganizationQuoteService::CHANNEL_INVOICE),
        OrganizationInvoice::KIND_RENEWAL,
    );
    $staff = ledgerStaff();
    test()->travel(1)->days();
    $grant = ledgerGrant($licence, $staff);
    test()->travel(1)->days();
    $invoices->markPaid($invoice, $staff, 'MT-940-LATE');

    return [$licence, $invoice, $staff, $grant, $licence->entries()->awaitingDecision()->sole()];
}

it('covers a bank transfer with a period given before our staff marked it paid', function (): void {
    [, $invoice, $staff, $grant, $held] = ledgerLateTransfer();
    $licences = app(OrganizationLicenceService::class);

    expect($held->payment->paid_at->greaterThan($grant->applied_at))->toBeTrue()
        ->and(fn () => $licences->decide($held, $staff, true))->toThrow(ValidationException::class, __('admin.organizations.review_grant_overlap'))
        ->and($licences->coverByGrant($held, $staff, (int) $grant->getKey()))->toBeTrue()
        ->and((int) $grant->fresh()->organization_invoice_id)->toBe((int) $invoice->getKey());
});

it('offers the same late transfer in the panel and names the period before it is applied', function (): void {
    [$licence, , $staff, $grant, $held] = ledgerLateTransfer();
    $cover = TestAction::make('coverEntry')->table($held);

    ledgerReviewPanel($licence, $staff)->assertActionVisible($cover)
        ->mountAction(TestAction::make('applyEntry')->table($held))
        ->assertSet('reviewedGrantIds', [(int) $grant->getKey()])
        ->assertMountedActionModalSee(__('admin.organizations.review_separate_from_grant'));

    ledgerReviewPanel($licence, $staff)->callAction($cover, data: ['grant_entry_id' => (int) $grant->getKey()])
        ->assertHasNoActionErrors()
        ->assertNotified(__('admin.organizations.review_covered'));

    expect((int) $grant->fresh()->payment_id)->toBe((int) $held->payment_id);
});

function ledgerRefundOpen(Payment $payment): string
{
    return __('admin.organizations.review_refund_open', [
        'payment' => $payment->displayReference(),
        'settle' => __('admin.refund_requests.settle'),
        'confirm' => __('admin.actions.confirm_stale_refund'),
        'abandon' => __('admin.actions.abandon_refund'),
    ]);
}

it('covers no payment whose refund is open, and a later refund takes the period back', function (): void {
    [, $licence, $held, $staff] = ledgerHeldPeriod();
    $endsAt = $licence->refresh()->current_period_ends_at->copy();
    $grant = ledgerGrant($licence, $staff);
    $licences = app(OrganizationLicenceService::class);
    $payment = $held->payment;
    $open = fn (string $key) => $payment->transactions()->create([
        'provider_id' => $payment->provider_id, 'type' => 'refund', 'idempotency_key' => $key, 'status' => 'pending_manual_review',
        'amount_minor' => $payment->amount_minor, 'payload' => ['gateway' => ['review_reason' => 'provider_not_supported']],
    ]);
    $refund = $open('open-1');
    $this->actingAs($staff);
    $cover = fn (): bool => $licences->coverByGrant($held->fresh(), $staff, (int) $grant->getKey());

    expect($cover)->toThrow(ValidationException::class, ledgerRefundOpen($payment))
        ->and($held->fresh()->status)->toBe('deferred')
        ->and($grant->fresh()->payment_id)->toBeNull();

    app(RefundService::class)->abandonHeld($staff, $refund, 'No money was sent');

    expect($cover())->toBeTrue();

    app(RefundService::class)->settleManually($open('open-2'), 'BACK-1');

    expect($payment->fresh()->status->value)->toBe('refunded')
        ->and([$grant->fresh()->status, $grant->fresh()->reason])->toBe(['reversed', 'refunded'])
        ->and($licence->refresh()->current_period_ends_at->equalTo($endsAt))->toBeTrue();
});

it('applies no held payment whose refund is open, and applies it once the refund is abandoned', function (): void {
    [, $licence, $held, $staff] = ledgerHeldPeriod();
    $endsAt = $licence->refresh()->current_period_ends_at->copy();
    $payment = $held->payment;
    $refund = $payment->transactions()->create([
        'provider_id' => $payment->provider_id, 'type' => 'refund', 'idempotency_key' => 'open-1', 'status' => 'pending_manual_review',
        'amount_minor' => $payment->amount_minor, 'payload' => ['gateway' => ['review_reason' => 'provider_not_supported']],
    ]);
    $this->actingAs($staff);
    $apply = fn (): bool => app(OrganizationLicenceService::class)->decide($held->fresh(), $staff, true);

    expect($apply)->toThrow(ValidationException::class, ledgerRefundOpen($payment))
        ->and([$held->fresh()->status, $held->fresh()->applied_at])->toBe(['deferred', null])
        ->and($licence->refresh()->current_period_ends_at->equalTo($endsAt))->toBeTrue();

    app(RefundService::class)->abandonHeld($staff, $refund, 'No money was sent');

    expect($apply())->toBeTrue()
        ->and($held->fresh()->status)->toBe('applied');
});

it('records the transfer of a held payment although the school has spent its one refund', function (): void {
    [, $licence, $held, $staff] = ledgerHeldPeriod();
    $payment = $held->payment;
    $earlier = $payment->replicate()->forceFill([
        'public_id' => (string) Illuminate\Support\Str::ulid(), 'external_transaction_id' => 'ext-earlier', 'payment_intent_id' => null,
        'status' => 'refunded', 'refunded_at' => now(),
    ]);
    $earlier->save();
    $licence->entries()->create([
        'payment_id' => $earlier->getKey(), 'kind' => 'period', 'part' => 1, 'status' => 'reversed', 'reason' => 'refunded',
        'seats' => 6, 'applied_at' => now()->subYear(), 'starts_at' => now()->subYear(), 'ends_at' => now()->subMonths(6),
    ]);
    $refund = $payment->transactions()->create([
        'provider_id' => $payment->provider_id, 'type' => 'refund', 'idempotency_key' => 'open-1', 'status' => 'pending_manual_review',
        'amount_minor' => $payment->amount_minor, 'payload' => ['gateway' => ['review_reason' => 'provider_not_supported']],
    ]);
    $this->actingAs($staff);

    expect(fn () => app(OrganizationLicenceService::class)->decide($held->fresh(), $staff, true))->toThrow(ValidationException::class);

    app(RefundService::class)->settleManually($refund, 'BACK-1');

    expect($payment->fresh()->status->value)->toBe('refunded')
        ->and($held->fresh()->status)->toBe('reversed');
});

it('refuses to cover a payment that went back, and refuses whoever may not manage licences', function (): void {
    [$owner, $licence, $held, $staff] = ledgerHeldPeriod();
    $grant = ledgerGrant($licence, $staff);
    $licences = app(OrganizationLicenceService::class);

    expect(fn () => $licences->coverByGrant($held, $owner, (int) $grant->getKey()))->toThrow(AuthorizationException::class);

    $held->payment->forceFill(['status' => 'refunded', 'refunded_at' => now()])->save();

    expect(fn () => $licences->coverByGrant($held->fresh(), $staff, (int) $grant->getKey()))->toThrow(SeatConflictException::class)
        ->and($grant->fresh()->payment_id)->toBeNull()
        ->and($held->fresh()->status)->toBe('deferred');
});

it('offers the covering period in the panel and closes the payment with the one chosen', function (): void {
    [, $licence, $held, $staff] = ledgerHeldPeriod();
    $this->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $cover = TestAction::make('coverEntry')->table($held);
    $panel = fn () => Livewire::test(LicenceReviewsRelationManager::class, ['ownerRecord' => $licence->organization, 'pageClass' => ViewOrganization::class]);

    $panel()->assertActionHidden($cover);

    $grant = ledgerGrant($licence, $staff);

    $held->payment->transactions()->create([
        'provider_id' => $held->payment->provider_id, 'type' => 'refund', 'idempotency_key' => 'part-1', 'status' => 'refunded', 'amount_minor' => 10_000_000,
    ]);

    $panel()->assertActionVisible($cover)
        ->mountAction($cover)
        ->assertMountedActionModalSee([
            $held->payment->displayReference(),
            App\Support\Money::format((int) $held->payment->amount_minor, 'UZS'),
            __('admin.organizations.review_cover_partly_returned', ['sum' => App\Support\Money::format(10_000_000, 'UZS')]),
            __('admin.organizations.review_cover_final'),
        ]);
    $panel()->callAction($cover)
        ->assertHasActionErrors(['grant_entry_id']);
    expect($held->fresh()->status)->toBe('deferred');

    $panel()->callAction($cover, data: ['grant_entry_id' => (int) $held->getKey()])
        ->assertHasActionErrors(['grant_entry_id']);
    expect($held->fresh()->status)->toBe('deferred');

    $panel()->callAction($cover, data: ['grant_entry_id' => (int) $grant->getKey()])
        ->assertHasNoActionErrors()
        ->assertNotified(__('admin.organizations.review_covered'));

    expect($held->fresh()->reason)->toBe('covered')
        ->and((int) $grant->fresh()->payment_id)->toBe((int) $held->payment_id);
});

function ledgerReviewPanel(OrganizationSubscription $licence, User $staff): Testable
{
    test()->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return Livewire::test(LicenceReviewsRelationManager::class, ['ownerRecord' => $licence->organization, 'pageClass' => ViewOrganization::class]);
}

it('says that the licence closes, and from which day it opens again, only where that happens', function (): void {
    [$licence] = ledgerRefundedTerm();
    $waiting = $licence->entries()->awaitingDecision()->sole();
    $staff = ledgerStaff();
    $returned = TestAction::make('returnEntry')->table($waiting);
    $next = $licence->entries()->where('starts_at', '>', now())->sole()->starts_at->format('d.m.Y');
    $closing = [
        __('admin.organizations.review_close_heading'),
        __('admin.organizations.review_close_submit'),
        __('admin.organizations.review_close_description'),
    ];

    ledgerReviewPanel($licence, $staff)->mountAction($returned)->assertMountedActionModalSee([
        $licence->organization->name,
        $waiting->payment->displayReference(),
        ...$closing,
        __('admin.organizations.review_close_next', ['date' => $next]),
        __('admin.organizations.review_returned_final'),
    ]);

    ledgerReviewPanel($licence, $staff)->mountAction(TestAction::make('applyEntry')->table($waiting))->assertMountedActionModalSee([
        __('admin.organizations.review_keep_heading'),
        __('admin.organizations.review_keep_submit'),
        __('admin.organizations.review_keep_description', ['date' => $waiting->ends_at->format('d.m.Y')]),
        __('admin.organizations.review_keep_final'),
    ])->assertMountedActionModalDontSee(__('admin.organizations.review_apply_description'));

    $this->travelTo($waiting->ends_at->copy()->addDay());

    ledgerReviewPanel($licence, $staff)->mountAction($returned)
        ->assertMountedActionModalSee(__('admin.organizations.review_returned_over'))
        ->assertMountedActionModalDontSee($closing);

    $this->travelBack();

    ledgerReviewPanel($licence, $staff)->callAction($returned)->assertNotified(__('admin.organizations.review_closed'));

    expect($licence->refresh()->grantsAccess())->toBeFalse()
        ->and($waiting->fresh()->status)->toBe('reversed');
});

it('says nothing of the licence when a payment that was only held went back', function (): void {
    [, $licence, $held, $staff] = ledgerHeldPeriod();

    ledgerReviewPanel($licence, $staff)->mountAction(TestAction::make('returnEntry')->table($held))
        ->assertMountedActionModalSee([
            $licence->organization->name,
            $held->payment->displayReference(),
            __('admin.organizations.review_returned_heading'),
            __('admin.organizations.review_returned_submit'),
            __('admin.organizations.review_returned_description'),
            __('admin.organizations.review_returned_final'),
        ])
        ->assertMountedActionModalDontSee([
            __('admin.organizations.review_close_submit'),
            __('admin.organizations.review_close_description'),
        ]);

    ledgerReviewPanel($licence, $staff)->mountAction(TestAction::make('applyEntry')->table($held))->assertMountedActionModalSee([
        __('admin.organizations.review_apply_heading'),
        __('admin.organizations.review_apply_description'),
        __('admin.organizations.review_apply_final'),
    ]);
});

it('tells whoever comes second that a colleague has already decided', function (): void {
    [, $licence, $held, $staff] = ledgerHeldPeriod();
    $grant = ledgerGrant($licence, $staff);
    $apply = ledgerReviewPanel($licence, $staff)->mountAction(TestAction::make('applyEntry')->table($held))
        ->setActionData(['separate_from_grant' => true]);
    $cover = ledgerReviewPanel($licence, $staff)->mountAction(TestAction::make('coverEntry')->table($held))
        ->assertMountedActionModalSee(__('admin.organizations.review_cover_grant_help'))
        ->setActionData(['grant_entry_id' => (int) $grant->getKey()]);

    expect(app(OrganizationLicenceService::class)->coverByGrant($held, $staff, (int) $grant->getKey()))->toBeTrue();

    $cover->callMountedAction()->assertHasActionErrors(['grant_entry_id']);
    $apply->callMountedAction()->assertNotified(__('admin.organizations.review_already_decided'));
    ledgerReviewPanel($licence, $staff)->assertCanNotSeeTableRecords([$held]);
});

/**
 * A licence our staff gave before licences had rows, after the money that waits came.
 */
function ledgerGrantWithoutRow(OrganizationSubscription $licence, User $staff): void
{
    $licence->entries()->where('status', 'applied')->delete();
    $licence->refresh()->forceFill([
        'granted_by_admin_id' => $staff->getKey(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addYear(),
        'ends_at' => now()->addYear(),
    ])->save();
}

it('names in the window the periods the operator vouches for, and no later one', function (): void {
    [, $licence, $held, $staff] = ledgerHeldPeriod();
    $staff->forceFill(['name' => 'Dilnoza Karimova'])->save();
    $grant = ledgerGrant($licence, $staff);
    $line = fn (OrganizationLicenceEntry $given): string => __('admin.organizations.review_grant_line', [
        'seats' => $given->seats,
        'months' => 12,
        'from' => $given->starts_at->format('d.m.Y'),
        'until' => $given->ends_at->format('d.m.Y'),
        'given' => __('admin.organizations.review_grant_given', ['date' => '29.12.2026', 'admin' => 'Dilnoza Karimova']),
    ]);

    $panel = ledgerReviewPanel($licence, $staff)
        ->mountAction(TestAction::make('applyEntry')->table($held))
        ->assertMountedActionModalSee([__('admin.organizations.review_grants_given'), $line($grant)]);

    $later = ledgerGrant($licence, $staff);

    $panel->callMountedAction()
        ->assertHasFormErrors(['separate_from_grant'])
        ->assertMountedActionModalSee($line($grant))
        ->assertMountedActionModalDontSee($line($later));
});

it('tells the operator which way out fits a period that made up for the payment', function (int $seats, bool $coverable): void {
    [, $licence, $held, $staff] = ledgerHeldPeriod(4);
    $licence->forceFill(['seats_used' => 1])->save();
    ledgerGrant($licence, $staff, $seats);
    $cover = __('admin.organizations.review_grant_overlap_cover', ['action' => __('admin.organizations.review_cover')]);
    $return = __('admin.organizations.review_grant_overlap_return');

    ledgerReviewPanel($licence, $staff)
        ->mountAction(TestAction::make('applyEntry')->table($held))
        ->assertMountedActionModalSee([$held->payment->displayReference(), $coverable ? $cover : $return])
        ->assertMountedActionModalDontSee($coverable ? $return : $cover);
})->with(['as many places' => [4, true], 'fewer places' => [3, false]]);

it('names a period without a row in the window and its written row in the audit', function (): void {
    [, $licence, $held, $staff] = ledgerHeldPeriod();
    ledgerGrantWithoutRow($licence, $staff);

    ledgerReviewPanel($licence, $staff)
        ->mountAction(TestAction::make('applyEntry')->table($held))
        ->assertMountedActionModalSee(__('admin.organizations.review_grant_given_undated', ['admin' => $staff->name]))
        ->fillForm(['separate_from_grant' => true])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified(__('admin.organizations.review_applied'));

    $written = $licence->entries()->where('reason', 'adopted')->sole();

    expect($held->fresh()->status)->toBe('applied')
        ->and(AdminAuditLog::query()->where('action', 'payment.applied_beside_grant')->sole()->after['grant_entry_ids'])->toBe([(int) $written->getKey()]);
});

it('refuses the word when a reviewed period is paid for or written while the window is open', function (string $change): void {
    [, $licence, $held, $staff] = ledgerHeldPeriod();
    $change === 'paid for' ? $grant = ledgerGrant($licence, $staff) : ledgerGrantWithoutRow($licence, $staff);
    $endsAt = $licence->refresh()->current_period_ends_at->copy();
    $panel = ledgerReviewPanel($licence, $staff)
        ->mountAction(TestAction::make('applyEntry')->table($held))
        ->fillForm(['separate_from_grant' => true]);

    $change === 'paid for'
        ? app(OrganizationLicenceService::class)->enterPaymentFor($licence->organization, (int) $grant->getKey(), ReceivedMoney::entered(1000, 'cash', now()->toDateString(), null), $staff)
        : $this->artisan('organizations:record-licence-entries', ['--write' => true])->assertExitCode(0);

    $panel->callMountedAction();

    expect($held->fresh()->status)->toBe('deferred')
        ->and($licence->refresh()->current_period_ends_at->equalTo($endsAt))->toBeTrue();
    $panel->assertNotified(Notification::make()->danger()
        ->title(__('admin.organizations.review_not_applied'))
        ->body(__('admin.organizations.review_grants_changed'))
        ->persistent());

    ledgerReviewPanel($licence, $staff)
        ->callAction(TestAction::make('applyEntry')->table($held), data: $change === 'paid for' ? [] : ['separate_from_grant' => true])
        ->assertHasNoActionErrors();

    expect($held->fresh()->status)->toBe('applied');
})->with(['paid for', 'written']);

it('takes a period without a row for paid when its money was entered by hand', function (): void {
    [, $licence, $held, $staff] = ledgerHeldPeriod();
    ledgerGrantWithoutRow($licence, $staff);
    $held->payment->replicate(['public_id', 'payment_intent_id', 'external_transaction_id'])->forceFill([
        'public_id' => (string) Str::ulid(),
        'external_transaction_id' => 'by-hand-1',
        'note' => Payment::LICENCE_GRANT_NOTE_PREFIX.$licence->getKey(),
        'amount_minor' => 1000,
        'paid_at' => now(),
    ])->save();

    expect(app(OrganizationLicenceService::class)->overlapsGrant($held->fresh()))->toBeFalse();

    ledgerReviewPanel($licence, $staff)
        ->callAction(TestAction::make('applyEntry')->table($held))
        ->assertHasNoActionErrors();

    expect($held->fresh()->status)->toBe('applied')
        ->and($licence->entries()->where('reason', 'adopted')->sole()->payment->isEnteredByHand())->toBeTrue()
        ->and(AdminAuditLog::query()->where('action', 'payment.applied_beside_grant')->count())->toBe(0);
});

it('applies held seats beside a later grant without a word about periods', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $intent = ledgerSeatsOrder($owner, $licence, 1);
    $licence->organization->forceFill(['status' => 'suspended'])->save();
    ledgerPay($intent);
    $licence->organization->forceFill(['status' => 'active'])->save();
    $staff = ledgerStaff();
    $this->travel(1)->hours();
    ledgerGrant($licence, $staff);
    $held = $licence->entries()->awaitingDecision()->sole();

    ledgerReviewPanel($licence->fresh(), $staff)
        ->mountAction(TestAction::make('applyEntry')->table($held))
        ->assertMountedActionModalDontSee(__('admin.organizations.review_grants_given'))
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified(__('admin.organizations.review_applied'));

    expect($held->kind)->toBe('seats')
        ->and($held->fresh()->status)->toBe('applied')
        ->and((int) $licence->fresh()->seats_paid)->toBe(7);
});

it('asks no word about periods when our staff keep a refunded term beside a later grant', function (): void {
    [$owner, $licence] = ledgerSchool(6);
    $running = ledgerPay(ledgerPeriodOrder($owner, $licence, 6));
    $licence->entries()->where('payment_id', $running->payment->getKey())->sole()->forceFill(['reason' => 'refund_waits'])->save();
    $waiting = $licence->entries()->awaitingDecision()->sole();
    $staff = ledgerStaff();
    $this->travel(1)->hours();
    ledgerGrant($licence, $staff);

    ledgerReviewPanel($licence->fresh(), $staff)
        ->mountAction(TestAction::make('applyEntry')->table($waiting))
        ->assertMountedActionModalDontSee(__('admin.organizations.review_grants_given'))
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified(__('admin.organizations.review_applied'));

    expect($waiting->fresh()->reason)->toBe('refund_kept');
});
