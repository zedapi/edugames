<?php

use App\Enums\OrganizationRole;
use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\SeatStatus;
use App\Models\FeatureUsage;
use App\Models\OrganizationAuditLog;
use App\Models\OrganizationInvite;
use App\Models\OrganizationInvoice;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\PlanSeatPrice;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\CheckoutService;
use App\Services\Materials\MaterialUsageService;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\OrganizationUsageService;
use App\Services\Organizations\SeatService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
    activeLocalPaymentProviders();
    config()->set('organizations.enabled', true);
    OrganizationTestSupport::openInvoices();
});

function licenceIntegrityIntent(User $owner, int $licenceId, int $seats, int $amountMinor, array $metadata = []): PaymentIntent
{
    $plan = OrganizationTestSupport::teamPlan();
    $provider = PaymentProvider::query()->firstOrCreate(['code' => 'paynet'], ['name' => 'Paynet', 'is_active' => true]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $owner->getKey(),
        'plan_id' => $plan->getKey(),
        'organization_subscription_id' => $licenceId,
        'seats' => $seats,
        'provider_id' => $provider->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => array_merge(['unit_price_minor' => intdiv($amountMinor, max(1, $seats))], $metadata),
    ]);

    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $owner->getKey(),
        'plan_id' => $plan->getKey(),
        'organization_subscription_id' => $licenceId,
        'seats' => $seats,
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => 'UZS',
        'status' => 'pending',
    ]);

    return $intent;
}

// A prorated top-up must add seats, never renew the licence for another period.
it('confirms a mid-period seat top-up as added seats instead of a full renewal', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 10);
    $plan = OrganizationTestSupport::teamPlan();

    $quote = app(OrganizationQuoteService::class)->addSeatsQuote(
        $plan,
        10,
        2,
        $licence->current_period_starts_at,
        $licence->current_period_ends_at,
    );

    $result = app(CheckoutService::class)->createOrganizationIntent($owner, $licence, $plan, $quote, 'click');
    $intent = $result['intent'];

    $periodEndsBefore = $licence->refresh()->current_period_ends_at?->toIso8601String();
    $totalBefore = (int) $licence->total_price_minor;

    app(CheckoutService::class)->confirmPaid($intent, 'ext-topup-1', []);

    $licence->refresh();

    expect(data_get($intent->refresh()->metadata, 'licence_action'))->toBe(CheckoutService::LICENCE_ACTION_ADD_SEATS)
        ->and((int) data_get($intent->metadata, 'added_seats'))->toBe(2)
        ->and($licence->seats_paid)->toBe(12)
        ->and($licence->current_period_ends_at?->toIso8601String())->toBe($periodEndsBefore)
        ->and($licence->total_price_minor)->toBe($totalBefore + (int) $quote['total_gross_minor']);
});

// The provider has already captured the money: a seat conflict must not roll the
// confirmation back and leave the payment unrecorded.
it('records a captured team payment even when the licence cannot be activated', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 3);

    app(SeatService::class)->activate(OrganizationTestSupport::member($organization));
    app(SeatService::class)->activate(OrganizationTestSupport::member($organization));

    expect($licence->refresh()->seats_used)->toBe(2);

    $licence->forceFill(['seats_used' => 5])->save();

    $intent = licenceIntegrityIntent($owner, (int) $licence->getKey(), 1, 19_900_000);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-conflict-1', []);

    $intent->refresh();

    expect($intent->status)->toBe('paid')
        ->and($intent->payment->refresh()->status->value)->toBe('paid')
        ->and((string) data_get($intent->metadata, 'licence_activation_error'))->toBe('seats_below_used')
        ->and($licence->refresh()->seats_paid)->toBe(3);
});

it('counts a paid team payment whose licence never started a period as an invariant violation', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $plan = OrganizationTestSupport::teamPlan();
    $quote = app(OrganizationQuoteService::class)->quote($plan, 3);
    $licence = app(OrganizationLicenceService::class)->createPending($organization, $plan, $quote, 'card');

    licenceIntegrityIntent($owner, (int) $licence->getKey(), 3, (int) $quote['total_gross_minor']);
    Payment::query()->where('organization_subscription_id', $licence->getKey())->update(['status' => 'paid']);

    expect(app(BillingInvariantMonitor::class)->snapshot()['organization_paid_without_active_licence'])->toBe(1);
});

// An unpaid invoice request must never move the seat figures of a live licence.
it('keeps the paid seat count of a live licence when a bank transfer invoice is requested', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 25);
    $licence->forceFill(['seats_used' => 22])->save();

    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();

    $this->actingAs($owner)->post('/uz/checkout/team/invoice', [
        'seats' => 3,
        'name' => 'Test School',
        'type' => 'school',
        'contact_phone' => '+998901234567',
        'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor',
        'legal_name' => 'Test School LLC',
        'tin' => '123456789',
        'bank_name' => 'Test Bank',
        'bank_mfo' => '00123',
        'bank_account' => '20208000900000000001',
        'legal_address' => 'Toshkent, Chilonzor 1',
        'director_name' => 'Direktor',
        'billing_email' => 'buh@example.test',
        'billing_phone' => '+998901234567',
    ])->assertRedirect();

    expect($licence->refresh()->seats_paid)->toBe(25)
        ->and($licence->seatsAvailable())->toBe(3);
});

it('re-quotes a licence that no longer grants access instead of reusing its old seat count', function (): void {
    $organization = OrganizationTestSupport::organization();
    $plan = OrganizationTestSupport::teamPlan();
    $licence = OrganizationTestSupport::licence($organization, 5, [
        'status' => OrganizationSubscriptionStatus::Cancelled->value,
        'active_organization_id' => null,
    ]);

    $quote = app(OrganizationQuoteService::class)->quote($plan, 40);
    $pending = app(OrganizationLicenceService::class)->createPending($organization, $plan, $quote, 'card');

    expect((int) $pending->getKey())->toBe((int) $licence->getKey())
        ->and($pending->seats_paid)->toBe(40)
        ->and($pending->unit_price_minor)->toBe((int) $quote['unit_price_minor'])
        ->and($pending->status->value)->toBe('pending');
});

// Promotion to admin is owner-only; an invite must not be a second path to it.
it('refuses an administrator invite from an admin who does not own the organization', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    $admin = User::factory()->create();
    OrganizationTestSupport::member($organization, $admin, ['role' => OrganizationRole::Admin->value]);

    $this->actingAs($admin)
        ->post('/uz/dashboard/organization/invites', [
            'emails' => ['accomplice@example.test'],
            'role' => OrganizationRole::Admin->value,
        ])
        ->assertSessionHasErrors('role');

    expect(OrganizationInvite::query()->count())->toBe(0);

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/invites', [
            'emails' => ['deputy@example.test'],
            'role' => OrganizationRole::Admin->value,
        ])
        ->assertSessionHasNoErrors();

    expect(OrganizationInvite::query()->where('role', OrganizationRole::Admin->value)->count())->toBe(1);
});

it('resolves the highest matching seat band when the ladder overlaps', function (): void {
    $plan = OrganizationTestSupport::teamPlan();

    // An open-ended low band, which the seeded ladder never produces but the admin
    // editor can: from 50 seats it matches alongside the top band.
    PlanSeatPrice::query()->create([
        'plan_id' => $plan->getKey(),
        'min_seats' => 4,
        'max_seats' => null,
        'unit_price_minor' => 19_900_000,
    ]);

    $band = app(OrganizationQuoteService::class)->resolveBand($plan->refresh(), 50);

    expect((int) $band?->min_seats)->toBe(30)
        ->and(app(OrganizationQuoteService::class)->quote($plan, 50)['unit_price_minor'])->toBe(15_920_000);
});

// The legacy (subscription_id, days, period_key) key collided on the sentinel 0, so
// only the first school per expiry date was ever reminded.
it('reminds every school whose licence expires on the same day', function (): void {
    $ends = now()->addDays(30);

    OrganizationTestSupport::licence(OrganizationTestSupport::organization(), 3, [
        'current_period_ends_at' => $ends,
        'ends_at' => $ends,
    ]);
    OrganizationTestSupport::licence(OrganizationTestSupport::organization(), 3, [
        'current_period_ends_at' => $ends,
        'ends_at' => $ends,
    ]);

    $this->artisan('organizations:maintain')->assertSuccessful();

    expect(DB::table('subscription_reminder_sends')->whereNotNull('organization_subscription_id')->count())->toBe(2);
});

it('repairs a drifted seats_used counter back to the real member count', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);

    app(SeatService::class)->activate(OrganizationTestSupport::member($organization));

    expect($licence->refresh()->seats_used)->toBe(1);

    $licence->forceFill(['seats_used' => 5])->save();

    $this->artisan('organizations:maintain')->assertSuccessful();

    expect($licence->refresh()->seats_used)->toBe(1);
});

it('counts only the current period usage in the organization console', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(SeatService::class)->activate($member);
    app(MaterialUsageService::class)->consume($teacher, 'crossword');

    $mirror = Subscription::query()->findOrFail($member->refresh()->subscription_id);

    FeatureUsage::query()->create([
        'user_id' => $teacher->getKey(),
        'subscription_id' => $mirror->getKey(),
        'feature_key' => 'crossword',
        'period_starts_at' => $mirror->current_period_starts_at->copy()->subYear(),
        'period_ends_at' => $mirror->current_period_starts_at,
    ])->forceFill(['used_count' => 15])->save();

    $summary = app(OrganizationUsageService::class)->summary($organization);

    expect($summary['rows'])->toHaveCount(1)
        ->and($summary['rows'][0]['usage']['crossword'])->toBe(1);
});

it('counts the monthly game-set bucket after the first month of a yearly licence', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(SeatService::class)->activate($member);
    $this->travel(40)->days();
    $teacher->unsetRelation('activeSubscription');
    app(MaterialUsageService::class)->consume($teacher, 'game_set');

    $mirror = Subscription::query()->findOrFail($member->refresh()->subscription_id);
    $bucket = FeatureUsage::query()->where('subscription_id', $mirror->getKey())->where('feature_key', 'game_set')->sole();

    $summary = app(OrganizationUsageService::class)->summary($organization);

    expect($bucket->period_starts_at->equalTo($mirror->current_period_starts_at))->toBeFalse()
        ->and($summary['limits']['game_set'])->toBe(100)
        ->and($summary['rows'][0]['usage']['game_set'])->toBe(1);
});

// A restore after a lapsed licence must find the same mirror row, and that row must
// land on the renewed period rather than on the bucket it spent before the lapse.
it('restores the same mirror row with the new period bucket after a late renewal', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);

    app(SeatService::class)->activate($member);
    app(MaterialUsageService::class)->consume($teacher, 'crossword');

    $mirrorId = (int) $member->refresh()->subscription_id;

    // The paid year runs out and the school renews a fortnight late.
    $this->travel(380)->days();

    app(OrganizationLicenceService::class)->expire($licence->refresh());
    app(OrganizationLicenceService::class)->renew($licence->refresh(), ['seats' => 3]);

    $teacher->refresh()->unsetRelation('activeSubscription');
    $snapshot = app(MaterialUsageService::class)->snapshot($teacher->fresh(), 'crossword');

    // The lapse between expiry and renewal drops the teacher to the free grant, so a
    // second row exists; the seat still restores the same mirror on the new period.
    expect($member->refresh()->seat_status)->toBe(SeatStatus::Active)
        ->and((int) $member->subscription_id)->toBe($mirrorId)
        ->and(Subscription::query()->where('user_id', $teacher->getKey())->count())->toBe(2)
        ->and($snapshot['used'])->toBe(0);
});

it('gives a renewal its own number of seats from the day the running year ends', function (int $seats): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 10, ['seats_next' => 5]);
    $endsAt = $licence->current_period_ends_at->copy();

    $renewed = app(OrganizationLicenceService::class)->renew($licence, [
        'seats' => $seats,
        'unit_price_minor' => 19_900_000,
        'total_gross_minor' => $seats * 19_900_000,
    ]);

    expect((int) $renewed->seats_paid)->toBe(10)
        ->and($renewed->seats_next)->toBeNull();

    $this->travelTo($endsAt);
    app(OrganizationLicenceService::class)->advancePeriods();

    expect((int) $renewed->refresh()->seats_paid)->toBe($seats)
        ->and($renewed->current_period_starts_at->equalTo($endsAt))->toBeTrue()
        ->and($renewed->isUsable())->toBeTrue();
})->with(['the planned number' => 5, 'a smaller number' => 4, 'a larger number' => 12]);

it('reads an unreadable seat status as the least privileged state', function (): void {
    expect(SeatStatus::normalize(null))->toBe(SeatStatus::Removed)
        ->and(SeatStatus::normalize(''))->toBe(SeatStatus::Removed)
        ->and(SeatStatus::normalize('active'))->toBe(SeatStatus::Active)
        ->and(SeatStatus::normalize('suspended'))->toBe(SeatStatus::Suspended);
});

it('applies the seats that were paid for whatever number is planned in between', function (?int $planned): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 10, ['seats_next' => 5]);
    $plan = OrganizationTestSupport::teamPlan();
    $endsBefore = $licence->current_period_ends_at->copy();

    $quote = app(OrganizationQuoteService::class)->quote($plan, 5, OrganizationQuoteService::CHANNEL_CARD);
    $intent = app(CheckoutService::class)->createOrganizationIntent($owner, $licence, $plan, $quote, 'click')['intent'];

    app(OrganizationLicenceService::class)->setSeatsNext($licence->fresh(), $planned);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-seats-next-moved', []);

    $licence->refresh();

    expect($intent->payment->refresh()->status->value)->toBe('paid')
        ->and(data_get($intent->refresh()->metadata, 'licence_activation_error'))->toBeNull()
        ->and((int) $licence->seats_paid)->toBe(10)
        ->and($licence->current_period_ends_at->equalTo($endsBefore->copy()->addYearNoOverflow()))->toBeTrue()
        ->and((int) $licence->entries()->where('payment_id', $intent->payment->getKey())->sole()->seats)->toBe(5)
        ->and(app(BillingInvariantMonitor::class)->snapshot()['organization_paid_without_active_licence'])->toBe(0);
})->with(['moved up' => 6, 'cleared' => null, 'unchanged' => 5]);

it('holds a renewal invoice when more seats are used than it paid for', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 10);
    $endsBefore = $licence->current_period_ends_at?->toIso8601String();

    $quote = app(OrganizationQuoteService::class)->quote(
        OrganizationTestSupport::teamPlan(),
        5,
        OrganizationQuoteService::CHANNEL_INVOICE,
    );
    $invoice = app(OrganizationInvoiceService::class)->issue($organization, $licence, $quote, OrganizationInvoice::KIND_RENEWAL);

    $licence->forceFill(['seats_used' => 6])->save();

    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    app(OrganizationInvoiceService::class)->markPaid($invoice, $staff->fresh(), 'MT-940-SEATS');

    $licence->refresh();

    expect($licence->current_period_ends_at?->toIso8601String())->toBe($endsBefore)
        ->and((int) $licence->seats_paid)->toBe(10)
        ->and($licence->entries()->awaitingDecision()->sole()->organization_invoice_id)->toBe((int) $invoice->getKey())
        ->and(OrganizationAuditLog::query()
            ->where('action', 'invoice.licence_activation_deferred')
            ->where('context->reason', 'seats_below_used')
            ->count())->toBe(1)
        ->and(app(BillingInvariantMonitor::class)->snapshot()['organization_paid_without_active_licence'])->toBe(1);
});

it('counts a captured payment deferred on a licence that already started a period', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 3);
    $licence->forceFill(['seats_used' => 5])->save();

    $intent = licenceIntegrityIntent($owner, (int) $licence->getKey(), 1, 19_900_000);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-deferred-started', []);

    expect($licence->refresh()->current_period_starts_at)->not->toBeNull()
        ->and((string) data_get($intent->refresh()->metadata, 'licence_activation_error'))->toBe('seats_below_used')
        ->and(app(BillingInvariantMonitor::class)->snapshot()['organization_paid_without_active_licence'])->toBe(1);
});

it('tells the school owner that a deferred licence payment activated nothing', function (string $case): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 3);
    $licence->forceFill(['seats_used' => 5])->save();
    $intent = licenceIntegrityIntent($owner, (int) $licence->getKey(), 1, 19_900_000);
    $this->travel(5)->minutes();
    app(CheckoutService::class)->confirmPaid($intent, 'ext-deferred-page', []);
    $intent->refresh();
    expect(data_get($intent->metadata, 'licence_activation_error'))->not->toBeNull();

    if ($case !== 'deferred') {
        $licence->forceFill(['seats_used' => 1])->save();
        app(OrganizationLicenceService::class)->renew($licence->refresh(), ['seats' => 3]);
    }

    if ($case === 'applied by our staff') {
        $this->seed(RolesAndPermissionsSeeder::class);
        $staff = User::factory()->create();
        $staff->assignRole(config('admin.roles.superadmin'));
        app(OrganizationLicenceService::class)->decide($licence->entries()->awaitingDecision()->sole(), $staff->fresh(), true);
    }

    $state = $case === 'applied by our staff' ? 'paid' : 'licence_deferred';

    $this->actingAs($owner)
        ->get(route('payments.return', ['locale' => 'uz', 'provider' => 'paynet', 'intent' => $intent->public_id]))
        ->assertOk()
        ->assertViewHas('state', $state)
        ->assertSee(__('billing.result.'.$state.'.title', [], 'uz'))
        ->assertSee(__('billing.receipt.download', [], 'uz'));
})->with(['deferred', 'renewed by a grant since', 'applied by our staff']);

it('announces a team payment as active only when the licence was activated', function (bool $deferred): void {
    Illuminate\Support\Facades\Bus::fake([App\Jobs\SendPaymentReceiptEmailJob::class]);
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 3);

    if ($deferred) {
        $licence->forceFill(['seats_used' => 5])->save();
    }

    $intent = licenceIntegrityIntent($owner, (int) $licence->getKey(), 3, 19_900_000);
    $this->travel(5)->minutes();

    app(CheckoutService::class)->confirmPaid($intent, 'ext-announce', []);
    app(CheckoutService::class)->confirmPaid($intent->fresh(), 'ext-announce', []);

    $notices = App\Models\Notification::query()
        ->whereIn('id', App\Models\NotificationRecipient::query()->where('user_id', $owner->getKey())->select('notification_id'))
        ->where('message_key', 'like', 'notifications.billing.payment_%')
        ->get();

    expect($notices)->toHaveCount(1)
        ->and($notices[0]->type)->toBe($deferred ? 'warning' : 'success')
        ->and(str_starts_with($notices[0]->message_key, 'notifications.billing.payment_success'))->toBe(! $deferred);

    if ($deferred) {
        expect($notices[0]->message_key)->toBe('notifications.billing.payment_licence_deferred_message');
        Illuminate\Support\Facades\Bus::assertNotDispatched(App\Jobs\SendPaymentReceiptEmailJob::class);
    } else {
        Illuminate\Support\Facades\Bus::assertDispatched(App\Jobs\SendPaymentReceiptEmailJob::class);
    }

    $document = app(App\Services\Billing\PaymentReceiptService::class)->data($intent->payment->fresh(), 'en');
    $notice = __('billing.receipt.licence_deferred', [], 'en');

    if ($deferred) {
        expect($document['documentSubtitle'])->toBe($notice)
            ->and($document['security']['points'][0])->toBe($notice)
            ->and($document['security']['points'])->not->toContain(__('billing.receipt.note', [], 'en'))
            ->and($document['receipt']['end_date'])->toBe('')
            ->and($document['receipt']['duration'])->toBe('');
    } else {
        expect($document['documentSubtitle'])->toBe(App\Support\Billing\SchoolPurchase::fromPayment($intent->payment->fresh())->message('en'))
            ->and($document['security']['points'])->toContain(__('billing.result.school.received', [], 'en'))
            ->not->toContain(__('billing.receipt.note', [], 'en'));
    }
})->with(['deferred' => true, 'activated' => false]);

it('marks only the unapplied licence payment in the payment history', function (bool $deferred): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 3);

    if ($deferred) {
        $licence->forceFill(['seats_used' => 5])->save();
    }

    $intent = licenceIntegrityIntent($owner, (int) $licence->getKey(), 3, 19_900_000);
    $this->travel(5)->minutes();
    app(CheckoutService::class)->confirmPaid($intent, 'ext-history', []);
    $see = $deferred ? 'assertSee' : 'assertDontSee';

    $this->actingAs($owner)
        ->get('/uz/payments')
        ->assertOk()
        ->{$see}('data-licence-deferred', false)
        ->{$see}(__('billing.result.licence_deferred.message', [], 'uz'));
})->with(['deferred' => true, 'activated' => false]);

it('records a licence payment whose seated owner closed the account before confirmation', function (bool $deferred): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 3);

    app(SeatService::class)->activate(App\Models\OrganizationMember::query()->where('organization_id', $organization->getKey())->where('user_id', $owner->getKey())->sole());

    if ($deferred) {
        $licence->refresh()->forceFill(['seats_used' => 5])->save();
    }

    $intent = licenceIntegrityIntent($owner, (int) $licence->getKey(), 3, 19_900_000);
    $owner->delete();

    app(CheckoutService::class)->confirmPaid($intent, 'ext-closed-owner', []);

    expect($intent->fresh()->status)->toBe('paid')
        ->and($intent->payment->fresh()->status->value)->toBe('paid')
        ->and(App\Models\NotificationRecipient::query()->where('user_id', $owner->getKey())->whereHas('notification', fn ($notice) => $notice->where('message_key', 'like', 'notifications.billing.payment_%'))->count())->toBe(0);
})->with(['deferred' => true, 'activated' => false]);

function deferredLicencePayment(User $owner): PaymentIntent
{
    $organization = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($organization, 3);
    $licence->forceFill(['seats_used' => 5])->save();
    $intent = licenceIntegrityIntent($owner, (int) $licence->getKey(), 3, 19_900_000);
    test()->travel(5)->minutes();
    app(CheckoutService::class)->confirmPaid($intent, 'ext-deferred-words', []);

    return $intent->fresh(['payment']);
}

it('words the deferred licence notices in the owner\'s language', function (string $locale, string $pageTitle, string $pageMessage, string $noticeTitle, string $before, string $after): void {
    $owner = User::factory()->create(['locale' => $locale]);
    $intent = deferredLicencePayment($owner);

    $notice = App\Models\Notification::query()->where('message_key', 'notifications.billing.payment_licence_deferred_message')->sole();

    expect($notice->title)->toBe($noticeTitle)
        ->and($notice->message)->toBe($before.App\Support\Money::fromMinor(19_900_000, 'UZS').$after.$intent->payment->displayReference().'</code>.');

    $this->actingAs($owner)
        ->get(route('payments.return', ['locale' => $locale, 'provider' => 'paynet', 'intent' => $intent->public_id]))
        ->assertOk()
        ->assertSee($pageTitle)
        ->assertSee($pageMessage);
})->with([
    'uz' => [
        'uz',
        "To'lov maktab litsenziyasiga hali qo'llanmadi",
        "To'lov qabul qilindi, lekin u maktab litsenziyasiga hali qo'llanmadi. Yordam markaziga murojaat qiling.",
        "To'lov qabul qilindi, maktab litsenziyasiga hali qo'llanmadi",
        "To'lovingiz (",
        " so'm) qabul qilindi, lekin u maktab litsenziyasiga hali qo'llanmadi. Yordam markaziga murojaat qiling. To'lov ID: <code>",
    ],
    'ru' => [
        'ru',
        'Платёж ещё не применён к школьной лицензии',
        'Платёж получен, но он ещё не применён к школьной лицензии. Обратитесь в поддержку.',
        'Платёж получен, но ещё не применён к школьной лицензии',
        'Ваш платёж ',
        ' сум получен, но он ещё не применён к школьной лицензии. Обратитесь в поддержку. ID платежа: <code>',
    ],
]);

it('queues the paid analytics goal once for a deferred licence payment', function (): void {
    $owner = User::factory()->create();
    $intent = deferredLicencePayment($owner);
    $url = route('payments.return', ['locale' => 'uz', 'provider' => 'paynet', 'intent' => $intent->public_id]);
    $goals = function () use ($url, $owner): array {
        $html = $this->actingAs($owner)->get($url)->assertOk()->assertViewHas('state', 'licence_deferred')->getContent();
        preg_match('/\bgoals:\s*(\[[^\]]*\])/', $html, $matches);

        return $matches === [] ? [] : json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    };

    expect($goals())->toBe([App\Support\AnalyticsGoals::CHECKOUT_PAID])
        ->and($goals())->toBe([]);
});
