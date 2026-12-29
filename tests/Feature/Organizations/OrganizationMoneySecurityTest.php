<?php

use App\Enums\OrganizationRole;
use App\Exceptions\Organizations\SeatConflictException;
use App\Filament\Resources\Organizations\Pages\EditOrganization;
use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Filament\Resources\Organizations\RelationManagers\LicenceReviewsRelationManager;
use App\Filament\Resources\Organizations\RelationManagers\MembersRelationManager;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Jobs\SendLicenceReviewAlertJob;
use App\Models\AdminAuditLog;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\OrganizationLicenceEntry;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\RefundRules;
use App\Services\Billing\RefundService;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\ReceivedMoney;
use App\Services\Organizations\SeatCapacityService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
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

function securityStaff(): User
{
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    test()->actingAs($staff->fresh(), 'admin');

    return $staff->fresh();
}

function securityOrder(?Organization $school = null, int $seats = 6): PaymentIntent
{
    $school ??= OrganizationTestSupport::organization();
    $licence = $school->latestLicence() ?? OrganizationTestSupport::licence($school, 6);
    $plan = OrganizationTestSupport::teamPlan();

    return app(CheckoutService::class)->createOrganizationIntent($school->owner, $licence, $plan, app(OrganizationQuoteService::class)->quote($plan, $seats), 'click')['intent'];
}

function securityHeld(): OrganizationLicenceEntry
{
    $intent = securityOrder(seats: 4);
    $licence = $intent->payment->organizationSubscription;
    $licence->forceFill(['seats_used' => 5])->save();
    app(CheckoutService::class)->confirmPaid($intent, 'ext-held', []);

    return $licence->entries()->awaitingDecision()->sole();
}

function securityPaid(?Organization $school = null): Payment
{
    $intent = securityOrder($school);
    app(CheckoutService::class)->confirmPaid($intent, 'ext-'.$intent->getKey(), []);

    return $intent->payment->fresh();
}

function securityAddedSeat(Organization $school): Payment
{
    $licence = $school->latestLicence();
    $plan = OrganizationTestSupport::teamPlan();
    $intent = app(CheckoutService::class)->createOrganizationIntent($school->owner, $licence, $plan, app(OrganizationLicenceService::class)->seatsQuote($licence, $plan, 1), 'click')['intent'];
    app(CheckoutService::class)->confirmPaid($intent, 'ext-'.$intent->getKey(), []);
    expect($intent->payment->licenceEntries()->whereNotNull('applied_at')->exists())->toBeTrue();

    return $intent->payment->fresh();
}

function securityRefund(Payment $payment): Payment
{
    $refunds = app(RefundService::class);
    $refunds->settleManually($refunds->refund($payment, 'The school asked for it'), 'BACK-'.$payment->getKey());

    return $payment->fresh();
}

function securityPersonal(User $payer): Payment
{
    return Payment::query()->create([
        'public_id' => 'PAY-20261229-'.Str::upper(Str::random(8)), 'user_id' => $payer->getKey(), 'amount_minor' => 100_000, 'currency' => 'UZS', 'status' => 'paid', 'paid_at' => now(),
        'provider_id' => PaymentProvider::query()->where('code', 'click')->value('id'),
    ]);
}

function securityReviews(OrganizationLicenceEntry $entry)
{
    return Livewire::test(LicenceReviewsRelationManager::class, [
        'ownerRecord' => $entry->licence->organization,
        'pageClass' => ViewOrganization::class,
    ]);
}

it('does not end a wait as returned while the money is still ours', function (): void {
    $entry = securityHeld();
    $staff = securityStaff();

    expect(fn () => app(OrganizationLicenceService::class)->decide($entry, $staff, false))
        ->toThrow(SeatConflictException::class, SeatConflictException::PAYMENT_NOT_RETURNED);

    securityReviews($entry)->callAction(TestAction::make('returnEntry')->table($entry))
        ->assertNotified(__('admin.organizations.review_not_closed'));

    expect($entry->fresh()->status)->toBe(OrganizationLicenceEntry::STATUS_DEFERRED)
        ->and($entry->payment->fresh()->status->value)->toBe('paid');
});

it('brings a refund of a held payment to its end on every rail, and closes the row', function (string $rail): void {
    $entry = securityHeld();
    securityStaff();
    $provider = PaymentProvider::query()->firstOrCreate(['code' => $rail], ['name' => $rail, 'is_active' => false]);
    $payment = $entry->payment;
    $payment->forceFill(['provider_id' => $provider->getKey()])->save();

    Livewire::test(ListPayments::class)
        ->assertTableActionEnabled('refund', $payment)
        ->callTableAction('refund', $payment, data: ['reason' => 'The school asked for its money back'])
        ->assertHasNoTableActionErrors();
    expect($entry->fresh()->status)->toBe(OrganizationLicenceEntry::STATUS_DEFERRED);

    Livewire::test(ListPayments::class)
        ->callTableAction('settle_licence_refund', $payment->fresh(), data: ['reference' => 'BACK-1'])
        ->assertHasNoTableActionErrors();

    expect($payment->fresh()->status->value)->toBe('refunded')
        ->and($entry->fresh()->status)->toBe(OrganizationLicenceEntry::STATUS_REVERSED)
        ->and($entry->licence->entries()->awaitingDecision()->count())->toBe(0);
})->with(['click', 'click_card', 'lemon_squeezy', 'bank_transfer', 'paynet']);

it('keeps a personal Paynet payment on the way of a refund request', function (): void {
    securityStaff();
    $payment = Payment::query()->create([
        'public_id' => 'PAY-20261229-PERSONAL', 'user_id' => User::factory()->create()->getKey(), 'amount_minor' => 100_000, 'currency' => 'UZS', 'status' => 'paid',
        'provider_id' => PaymentProvider::query()->firstOrCreate(['code' => 'paynet'], ['name' => 'Paynet'])->getKey(),
    ]);

    Livewire::test(ListPayments::class)
        ->assertTableActionDisabled('refund', $payment)
        ->assertTableActionHidden('settle_licence_refund', $payment);
    expect(fn () => app(RefundService::class)->refund($payment, 'refund'))->toThrow(ValidationException::class);
});

it('leaves a row to decide on when the settlement breaks whole', function (int $failures): void {
    $intent = securityOrder();
    $licence = $intent->payment->organizationSubscription;
    $left = $failures;
    OrganizationLicenceEntry::creating(function () use (&$left): void {
        if ($left-- > 0) {
            throw new RuntimeException('broken row');
        }
    });
    app(CheckoutService::class)->confirmPaid($intent, 'ext-broken', []);
    $licences = app(OrganizationLicenceService::class);
    $written = $failures < 9;

    expect($intent->payment->fresh()->status->value)->toBe('paid')
        ->and($licence->entries()->awaitingDecision()->count())->toBe($written ? 1 : 0)
        ->and($licences->awaitsReview($licence->fresh(), OrganizationLicenceEntry::KIND_PERIOD))->toBeTrue()
        ->and($licences->orderRefusal(securityOrder($licence->organization))?->reason)->toBe(SeatConflictException::PAYMENT_UNDER_REVIEW);

    if ($written) {
        $entry = $licence->entries()->awaitingDecision()->sole();
        expect($entry->reason)->toBe(SeatConflictException::PROCESSING_FAILED)
            ->and($licences->decide($entry, securityStaff(), true))->toBeTrue()
            ->and($licences->awaitsReview($licence->fresh()))->toBeFalse()
            ->and($licence->fresh()->current_period_ends_at->toDateString())->toBe('2028-12-29');
    }
})->with(['the held row at the second try' => 2, 'never' => 9]);

it('says what was already returned before a held payment is applied, and keeps it in the log', function (): void {
    $entry = securityHeld();
    $staff = securityStaff();
    $entry->payment->transactions()->create(['provider_id' => $entry->payment->provider_id, 'type' => 'refund', 'idempotency_key' => 'part', 'status' => 'refunded', 'amount_minor' => 10_000_000]);

    securityReviews($entry)
        ->mountAction(TestAction::make('applyEntry')->table($entry))
        ->assertMountedActionModalSee(__('admin.organizations.review_partly_returned', ['sum' => App\Support\Money::format(10_000_000, 'UZS')]))
        ->callMountedAction();
    $log = AdminAuditLog::query()->where('action', 'payment.applied_after_partial_refund')->sole();

    expect($entry->fresh()->status)->toBe(OrganizationLicenceEntry::STATUS_APPLIED)
        ->and($log->actor_user_id)->toBe($staff->getKey())
        ->and($log->after)->toMatchArray(['refunded_amount_minor' => 10_000_000, 'payment_amount_minor' => 4 * 19_900_000]);
});

it('keeps no whole address in the notice about withdrawn invitations', function (): void {
    $school = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($school, 6);
    app(InviteService::class)->issue($school, ['feruza.karimova@school.test'], OrganizationRole::Teacher, $school->owner);
    $licence->forceFill(['seats_paid' => 0])->save();
    app(SeatCapacityService::class)->withdrawBeyondCapacity($licence);

    $notice = Notification::query()->where('message_key', 'organization.notifications.invites_withdrawn')->sole();
    expect(json_encode($notice->getAttributes()))->toContain('@school.test')->not->toContain('feruza')->not->toContain('karimova');
});

it('counts the refused posts of a seat holder against that person alone', function (): void {
    $school = OrganizationTestSupport::organization();
    $holder = User::factory()->create();
    OrganizationTestSupport::member($school, $holder, ['role' => OrganizationRole::Teacher->value, 'seat_status' => 'active']);
    $key = function (User $user): string {
        $request = Request::create('/organizations/invites', 'POST');
        $request->setUserResolver(fn (): User => $user);

        return (string) (RateLimiter::limiter('org.invites'))($request)->key;
    };

    expect($key($holder))->toBe('org.invites|u'.$holder->getKey())
        ->and($key($school->owner))->toBe('org.invites|o'.$school->getKey());
});

it('takes no order for a suspended or closed school and holds the money that came', function (string $status, string $reason, bool $seats): void {
    $school = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($school, 6);
    $licences = app(OrganizationLicenceService::class);
    $plan = OrganizationTestSupport::teamPlan();
    $intent = $seats
        ? app(CheckoutService::class)->createOrganizationIntent($school->owner, $licence, $plan, $licences->seatsQuote($licence, $plan, 1), 'click')['intent']
        : securityOrder($school);
    $school->forceFill(['status' => $status])->save();
    $endsAt = $licence->fresh()->current_period_ends_at->toDateString();

    expect($licences->orderRefusal($intent)?->reason)->toBe($reason)
        ->and(app(CheckoutService::class)->refusesLicenceOrder($intent))->toBeTrue();

    app(CheckoutService::class)->confirmPaid($intent, 'ext-late', []);
    $entry = $licence->entries()->awaitingDecision()->sole();
    $staff = securityStaff();

    expect($entry->reason)->toBe($reason)
        ->and((int) $licence->fresh()->seats_paid)->toBe(6)
        ->and($licence->fresh()->current_period_ends_at->toDateString())->toBe($endsAt);
    securityReviews($entry)->assertSee(__('organization.errors.'.$reason));

    if ($status === 'suspended') {
        expect($licences->decide($entry, $staff, true))->toBeTrue();
    } else {
        expect(fn () => $licences->decide($entry, $staff, true))->toThrow(SeatConflictException::class)
            ->and($entry->fresh()->status)->toBe(OrganizationLicenceEntry::STATUS_DEFERRED);
    }
})->with([
    'suspended, a year' => ['suspended', 'organization_suspended', false],
    'suspended, a seat' => ['suspended', 'organization_suspended', true],
    'closed, a year' => ['closed', 'organization_closed', false],
    'closed, a seat' => ['closed', 'organization_closed', true],
]);

it('gives no licence to a closed school', function (): void {
    $staff = securityStaff();
    $school = OrganizationTestSupport::organization();
    $list = fn () => Livewire::test(ListOrganizations::class);
    $list()->assertActionVisible(TestAction::make('grantLicence')->table($school));
    $school->forceFill(['status' => Organization::STATUS_CLOSED])->save();

    $list()->assertActionHidden(TestAction::make('grantLicence')->table($school));
    expect(fn () => app(OrganizationLicenceService::class)->grantByAdmin($school, OrganizationTestSupport::teamPlan(), 6, 12, $staff))
        ->toThrow(SeatConflictException::class, SeatConflictException::SCHOOL_CLOSED)
        ->and($school->latestLicence())->toBeNull();
});

it('writes who suspended and who activated a school', function (string $way): void {
    $staff = securityStaff();
    $school = OrganizationTestSupport::organization();
    $change = fn (string $to) => $way === 'button'
        ? Livewire::test(ListOrganizations::class)->callAction(TestAction::make('toggleSuspension')->table($school->fresh()))
        : Livewire::test(EditOrganization::class, ['record' => $school->getRouteKey()])->fillForm(['status' => $to])->call('save')->assertHasNoFormErrors();
    $change('suspended');
    $change('active');

    $logs = AdminAuditLog::query()->where('action', 'organization.status_changed')->orderBy('id')->get();
    expect($logs->pluck('actor_user_id')->unique()->all())->toBe([$staff->getKey()])
        ->and($logs->map(fn (AdminAuditLog $log): array => [$log->before['organization_status'], $log->after['organization_status'], $log->after['organization_id']])->all())
        ->toBe([['active', 'suspended', $school->getKey()], ['suspended', 'active', $school->getKey()]])
        ->and($school->fresh()->status)->toBe('active');
})->with(['button', 'form']);

it('returns the money of a school once, whoever pays', function (string $second): void {
    securityStaff();
    $school = OrganizationTestSupport::organization();
    $first = securityPaid($school);
    $head = User::factory()->create();

    $later = match ($second) {
        'the same head' => securityAddedSeat($school),
        'another head' => (function () use ($school, $head): Payment {
            $school->forceFill(['owner_user_id' => $head->getKey()])->save();
            OrganizationTestSupport::member($school, $head, ['role' => OrganizationRole::Owner->value]);

            return securityAddedSeat($school->fresh());
        })(),
        'entered by hand' => (function () use ($school): Payment {
            app(OrganizationLicenceService::class)->grantByAdmin($school, OrganizationTestSupport::teamPlan(), 6, 12, securityStaff(), 'hand', ReceivedMoney::entered(1000, 'cash', now()->toDateString(), null));

            return Payment::query()->latest('id')->firstOrFail();
        })(),
    };

    expect(securityRefund($first)->status->value)->toBe('refunded')
        ->and($later->organization_subscription_id)->not->toBeNull()
        ->and(fn () => app(RefundService::class)->refund($later, 'once more'))
        ->toThrow(ValidationException::class, __('admin.payments.errors.refund_allowance_spent_school'));

    expect($later->fresh()->status->value)->toBe('paid')
        ->and($later->transactions()->where('type', 'refund')->count())->toBe(0);
})->with(['the same head', 'another head', 'entered by hand']);

it('leaves another school of the same head its own refund', function (): void {
    securityStaff();
    $school = OrganizationTestSupport::organization();
    $other = OrganizationTestSupport::organization($school->owner);

    securityRefund(securityPaid($school));

    expect(securityRefund(securityPaid($other))->status->value)->toBe('refunded');
});

it('keeps the refund of a school and the personal one of its head apart', function (bool $schoolFirst): void {
    securityStaff();
    $school = OrganizationTestSupport::organization();
    $payments = [securityPersonal($school->owner), securityPaid($school)];

    foreach ($schoolFirst ? array_reverse($payments) : $payments as $payment) {
        expect(securityRefund($payment)->status->value)->toBe('refunded');
    }

    expect(RefundRules::allowanceIsSpent(securityPersonal($school->owner)))->toBeTrue()
        ->and(RefundRules::allowanceIsSpent(securityPaid($school)))->toBeTrue();
})->with(['the school first' => true, 'the head first' => false]);

it('settles the refund of a school while its head has a personal request open', function (): void {
    securityStaff();
    $school = OrganizationTestSupport::organization();
    $payment = securityPaid($school);
    RefundRequest::query()->create([
        'payment_id' => securityPersonal($school->owner)->getKey(), 'user_id' => $school->owner->getKey(), 'status' => RefundRequest::STATUS_PENDING,
        'reason' => 'my own plan', 'requested_at' => now(),
    ]);

    expect(securityRefund($payment)->status->value)->toBe('refunded');
});

it('returns money that gave the school nothing at any time, and spends nothing by it', function (string $case): void {
    securityStaff();
    $school = OrganizationTestSupport::organization();
    $spent = $case !== 'held, before the one refund';
    $first = securityPaid($school);
    $spent && securityRefund($first);

    $intent = securityOrder($school);
    $broken = $case === 'no row written';
    OrganizationLicenceEntry::creating(function () use (&$broken): void {
        $broken && throw new RuntimeException('broken row');
    });
    $broken || $school->forceFill(['status' => 'suspended'])->save();
    app(CheckoutService::class)->confirmPaid($intent, 'ext-nothing', []);
    $broken = false;
    $nothing = $intent->payment->fresh();

    expect($nothing->licenceEntries()->count())->toBe($case === 'no row written' ? 0 : 1)
        ->and(securityRefund($nothing)->status->value)->toBe('refunded');

    $school->forceFill(['status' => 'active'])->save();
    $spent || expect(securityRefund($first)->status->value)->toBe('refunded');
})->with(['held, after the one refund', 'held, before the one refund', 'no row written']);

it('counts a held payment as a purchase once our staff have applied it', function (): void {
    $staff = securityStaff();
    $entry = securityHeld();
    $entry->licence->forceFill(['seats_used' => 0])->save();
    app(OrganizationLicenceService::class)->decide($entry, $staff, true);
    $school = $entry->licence->organization;
    $second = securityAddedSeat($school);

    securityRefund($second);

    expect(fn () => securityRefund($entry->payment->fresh()))->toThrow(ValidationException::class, __('admin.payments.errors.refund_allowance_spent_school'));
});

it('settles only the earlier of two refunds a school has open, and tells the later one why', function (): void {
    securityStaff();
    $school = OrganizationTestSupport::organization();
    [$early, $late] = array_map(fn (Payment $payment) => $payment->transactions()->create([
        'provider_id' => $payment->provider_id, 'type' => 'refund', 'idempotency_key' => 'open-'.$payment->getKey(), 'status' => 'pending_manual_review',
        'amount_minor' => $payment->amount_minor, 'payload' => ['gateway' => ['review_reason' => 'provider_not_supported']],
    ]), [securityPaid($school), securityAddedSeat($school)]);
    $refunds = app(RefundService::class);

    foreach (['retryPending' => [$late], 'settleManually' => [$late, 'BACK-2']] as $way => $arguments) {
        expect(fn () => $refunds->{$way}(...$arguments))->toThrow(ValidationException::class, __('admin.payments.errors.refund_allowance_spent_school'));
    }

    expect($refunds->settleManually($early, 'BACK-1')->status)->toBe('refunded')
        ->and($late->fresh()->status)->toBe('pending_manual_review');
});

it('records what the provider returned although the one refund is spent', function (): void {
    securityStaff();
    $school = OrganizationTestSupport::organization();
    [$first, $second] = [securityPaid($school), securityAddedSeat($school)];
    securityRefund($first);

    app(RefundService::class)->recordProviderInitiatedRefund($second, (int) $second->amount_minor, 'away-1', 'refund', 'away-1');

    expect($second->fresh()->status->value)->toBe('refunded')
        ->and($second->licenceEntries()->pluck('status')->unique()->all())->toBe([OrganizationLicenceEntry::STATUS_REVERSED]);
});

it('reads nothing before the school is locked, so a claim committed meanwhile is seen', function (string $way): void {
    securityStaff();
    $payment = securityPaid();
    $refunds = app(RefundService::class);
    $refund = $way === 'refund' ? null : $refunds->refund($payment, 'refund')->fresh();
    $statements = [];
    $before = null;
    Event::listen(TransactionBeginning::class, function () use (&$statements): void {
        $statements = [];
    });
    DB::listen(function ($query) use (&$statements, &$before): void {
        if ($before === null && str_starts_with($query->sql, 'select * from "organizations"')) {
            $before = $statements;
        }
        $statements[] = preg_replace('/^.*? from "(\w+)".*$/s', '$1', $query->sql);
    });

    match ($way) {
        'refund' => $refunds->refund($payment->fresh(), 'refund'),
        'try again' => $refunds->retryPending($refund),
        'by hand' => $refunds->settleManually($refund, 'BACK-1'),
    };

    expect($before)->toBe(['payments', 'payment_transactions']);
})->with(['refund', 'try again', 'by hand']);

it('calls an empty list of a school by its own words', function (string $locale, string $payments, string $members): void {
    securityStaff();
    app()->setLocale($locale);
    $school = OrganizationTestSupport::organization();
    $school->members()->delete();

    foreach ([LicenceReviewsRelationManager::class => $payments, MembersRelationManager::class => $members] as $list => $heading) {
        Livewire::test($list, ['ownerRecord' => $school, 'pageClass' => ViewOrganization::class])
            ->assertSee($heading)
            ->assertDontSee(['licence entry', 'licence entries', 'organization member']);
    }
})->with([['uz', "Tekshiruvda to'lov yo'q", "A'zo topilmadi"], ['en', 'No payment under check', 'No members found']]);
