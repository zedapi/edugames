<?php

use App\Enums\SeatStatus;
use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Models\Notification;
use App\Models\PaymentEvent;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Billing\RefundRules;
use App\Services\Billing\SubscriptionReminderService;
use App\Services\Materials\MaterialUsageService;
use App\Services\Organizations\SeatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Billing\SubscriptionQueueTestSupport;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class, SubscriptionQueueTestSupport::class);

beforeEach(function (): void {
    $this->bootQueueScenario();
});

it('starts an admin grant at once over a live free window and stands the free grant down', function (): void {
    $user = User::factory()->create();
    $free = app(FreeSubscriptionService::class)->ensure($user);

    $grant = $this->grantPlan($user, 'premium');

    expect($grant->current_period_starts_at->equalTo($this->now))->toBeTrue()
        ->and($this->activePlanCode($user))->toBe('premium')
        ->and($free->fresh()->cancellation_reason)->toBe(FreeSubscriptionService::PURCHASE_PAUSED_REASON);
});

it('keeps the paid plan until its last second and the stacked plan from its end', function (): void {
    $user = User::factory()->create();
    $paid = $this->grantPaidPlan($user, 'premium');
    $stacked = $this->grantPlan($user, 'plus');
    $usage = app(MaterialUsageService::class);

    $this->travelTo($paid->current_period_ends_at->copy()->subSecond());

    expect($user->fresh()->activeSubscription?->getKey())->toBe($paid->getKey())
        ->and($usage->snapshot($user->fresh(), 'worksheet')['limit'])->toBe(200);

    $this->travelTo($paid->current_period_ends_at);

    expect($user->fresh()->activeSubscription?->getKey())->toBe($stacked->getKey())
        ->and($usage->snapshot($user->fresh(), 'worksheet')['limit'])->toBe(100);
});

it('quotes the paid plan the user sees as a renewal while a smaller plan is stacked', function (): void {
    $user = User::factory()->create();
    $this->grantPaidPlan($user, 'premium');
    $this->grantPlan($user, 'plus');
    $checkout = app(CheckoutService::class);

    expect($checkout->quote(Plan::query()->where('code', 'premium')->firstOrFail(), $user, null, 'paynet')['change_type'])->toBe('renewal')
        ->and(app(CheckoutService::class)->quote(Plan::query()->where('code', 'plus')->firstOrFail(), $user, null, 'paynet')['change_type'])->toBe('downgrade');
});

it('pulls the whole stacked chain forward in order when a refund ends the covering row', function (): void {
    $user = User::factory()->create();
    $paid = $this->grantPaidPlan($user, 'premium');
    $first = $this->grantPlan($user, 'plus');
    $second = $this->grantPlan($user, 'plus');

    $this->travelTo($this->now->copy()->addDays(5));
    $refundedAt = Carbon::now();

    DB::transaction(fn () => RefundRules::returnSubscriptionToFree($paid->fresh(), RefundRules::freePlan(), 'refund'));

    $first->refresh();
    $second->refresh();

    expect($first->current_period_starts_at->equalTo($refundedAt))->toBeTrue()
        ->and($first->starts_at->equalTo($refundedAt))->toBeTrue()
        ->and($second->starts_at->equalTo($first->current_period_ends_at))->toBeTrue()
        ->and($first->current_period_ends_at->equalTo($refundedAt->copy()->addDays(30)))->toBeTrue()
        ->and($second->current_period_starts_at->equalTo($first->current_period_ends_at))->toBeTrue()
        ->and($second->current_period_ends_at->equalTo($refundedAt->copy()->addDays(60)))->toBeTrue()
        ->and($user->fresh()->activeSubscription?->getKey())->toBe($first->getKey());
});

it('gives the free plan back when a refund leaves nothing stacked', function (): void {
    $user = User::factory()->create();
    $free = app(FreeSubscriptionService::class)->ensure($user);
    $paid = $this->grantPaidPlan($user, 'premium');

    DB::transaction(fn () => RefundRules::returnSubscriptionToFree($paid->fresh(), RefundRules::freePlan(), 'refund'));
    app(FreeSubscriptionService::class)->restore($user->fresh());

    expect($user->fresh()->activeSubscription?->getKey())->toBe($free->getKey());
});

it('keeps a lapsed free user on free until a future-dated grant starts', function (): void {
    $user = User::factory()->create();
    $free = app(FreeSubscriptionService::class)->ensure($user);
    $this->travelTo($this->now->copy()->addMonths(2));
    $startsAt = Carbon::now()->addDays(10);

    $grant = $this->grantPlan($user, 'plus', ['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addDays(30)]);
    $this->artisan('subscriptions:ensure-free', ['--apply' => true])->assertExitCode(0);

    expect($this->activePlanCode($user))->toBe('free')
        ->and($free->fresh()->statusValue())->toBe(SubscriptionStatus::Active->value);

    $this->travelTo($startsAt);

    expect($user->fresh()->activeSubscription?->getKey())->toBe($grant->getKey());
});

it('pulls the chain forward when an admin revokes the granting row, and refuses a middle one', function (): void {
    $user = User::factory()->create();
    $covering = $this->grantPlan($user, 'premium');
    $first = $this->grantPlan($user, 'plus');
    $second = $this->grantPlan($user, 'plus');
    $service = app(AdminSubscriptionManagementService::class);

    expect(fn () => $service->revokeAdminGrant($first, 'Wrong middle grant.'))
        ->toThrow(Illuminate\Validation\ValidationException::class);

    $this->travelTo($this->now->copy()->addDays(5));
    $service->revokeAdminGrant($covering, 'Granted the wrong plan.');

    $first->refresh();
    $second->refresh();

    expect($first->current_period_starts_at->equalTo(Carbon::now()))->toBeTrue()
        ->and($first->current_period_ends_at->equalTo(Carbon::now()->addDays(30)))->toBeTrue()
        ->and($second->current_period_starts_at->equalTo($first->current_period_ends_at))->toBeTrue()
        ->and($this->activePlanCode($user))->toBe('plus');
});

it('moves the stacked row with the covering row when an admin shortens it', function (): void {
    $user = User::factory()->create();
    $covering = $this->grantPlan($user, 'premium');
    $stacked = $this->grantPlan($user, 'plus');
    $newEnd = $covering->current_period_ends_at->copy()->subDays(10);

    app(AdminSubscriptionManagementService::class)->update($covering, [
        'plan_id' => $covering->plan_id,
        'status' => 'active',
        'starts_at' => $covering->current_period_starts_at,
        'ends_at' => $newEnd,
    ]);

    $stacked->refresh();

    expect($covering->fresh()->current_period_ends_at->equalTo($newEnd))->toBeTrue()
        ->and($stacked->current_period_starts_at->equalTo($newEnd))->toBeTrue()
        ->and($stacked->current_period_ends_at->equalTo($newEnd->copy()->addDays(30)))->toBeTrue();
});

it('stands every live personal row down when a seat is taken over them', function (): void {
    $user = User::factory()->create();
    $paid = $this->grantPaidPlan($user, 'premium');
    $stacked = $this->grantPlan($user, 'plus');

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 2);
    $member = app(SeatService::class)->activate(OrganizationTestSupport::member($organization, $user), forfeitPersonal: true);

    expect(SeatStatus::normalize($member->seat_status))->toBe(SeatStatus::Active)
        ->and($paid->fresh()->statusValue())->toBe(SubscriptionStatus::Expired->value)
        ->and($stacked->fresh()->statusValue())->toBe(SubscriptionStatus::Expired->value)
        ->and(app(BillingInvariantMonitor::class)->snapshot()['seated_users_with_personal_subscription'])->toBe(0);
});

it('counts the plan a user holds now in the admin subscription KPI', function (): void {
    $user = User::factory()->create();
    $this->grantPaidPlan($user, 'premium');
    $this->grantPlan($user, 'plus');

    $plans = app(AdminDashboardAnalyticsService::class)->subscriptions($this->admin)['plans'];

    expect($plans['premium'] ?? 0)->toBe(1)
        ->and($plans['plus'] ?? 0)->toBe(0);
});

it('shows the queued period on the dashboard and in the admin overview', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $paid = $this->grantPaidPlan($user, 'premium');
    $stacked = $this->grantPlan($user, 'plus');
    $start = $stacked->current_period_starts_at->format('d.m.Y');
    $end = $stacked->current_period_ends_at->format('d.m.Y');

    $card = $this->actingAs($user->fresh())->get('/en/dashboard')->assertOk()->viewData('dashboardSubscriptionCard');

    expect($card['periodEndText'])->toBe($paid->current_period_ends_at->format('d.m.Y'))
        ->and($card['nextPeriodText'])->toBe(__('dashboard.next_period', ['plan' => $stacked->plan->name, 'start' => $start, 'end' => $end], 'en'));

    $this->actingAs($this->admin, 'admin');
    $this->actingAs($this->admin);
    $overview = Livewire::test(ViewUser::class, ['record' => $user->getKey()])->instance()->record->admin_overview;

    expect($overview['active_subscription_plan'])->toContain($stacked->plan->name)
        ->and($overview['active_subscription_plan'])->toContain($start);
});

it('charges a saved card at the end of the stacked coverage and renews from there', function (): void {
    publishLegalArchive();
    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_user_id' => 'muid',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
        'edugames.payments.click.recurring_max_failures' => 3,
        'edugames.payments.click.recurring_renew_before_days' => 1,
    ]);
    Http::fake([
        '*card_token/payment' => Http::response(['payment_id' => 987654, 'payment_status' => 2, 'error_code' => 0, 'error_note' => 'Success']),
        '*' => Http::response([], 200),
    ]);

    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $card = PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-STACKED',
        'card_number_masked' => '**** **** **** 1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => $this->now,
    ]);
    $renewing = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plus->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $this->now->copy()->subDays(20),
        'ends_at' => $this->now->copy()->addDays(10),
        'current_period_starts_at' => $this->now->copy()->subDays(20),
        'current_period_ends_at' => $this->now->copy()->addDays(10),
        'auto_renew' => true,
        'payment_method_id' => $card->getKey(),
        'renewal_amount_minor' => (int) $plus->price_minor,
    ]);
    $gift = $this->grantPlan($user, 'premium');
    $checkout = app(CheckoutService::class);
    $charged = fn (): int => Http::recorded(fn ($request) => str_contains($request->url(), 'card_token/payment'))->count();

    expect($gift->current_period_starts_at->equalTo($renewing->current_period_ends_at))->toBeTrue();

    $this->travelTo($renewing->current_period_ends_at->copy()->subHours(12));
    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($checkout->subscriptionsDueForRenewal())->toHaveCount(0)
        ->and($checkout->chargeRenewal($renewing->fresh()))->toBeFalse()
        ->and($charged())->toBe(0);

    $this->travelTo($gift->current_period_ends_at->copy()->subDays(3)->subHour());

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1)
        ->and(Notification::query()->where('message_key', 'notifications.billing.subscription_plan_change_charge_message')->count())->toBe(1)
        ->and($user->fresh()->activeSubscription?->getKey())->toBe($gift->getKey());

    $this->travelTo($gift->current_period_ends_at->copy()->subHours(12));

    expect($checkout->subscriptionsDueForRenewal()->pluck('id')->all())->toBe([$renewing->getKey()]);

    $this->artisan('billing:charge-renewals')->assertExitCode(0);
    $renewing->refresh();

    expect($charged())->toBe(1)
        ->and($renewing->current_period_starts_at->equalTo($gift->current_period_ends_at))->toBeTrue()
        ->and($renewing->current_period_ends_at->equalTo($gift->current_period_ends_at->copy()->addMonth()))->toBeTrue()
        ->and($user->fresh()->activeSubscription?->getKey())->toBe($gift->getKey());

    $this->travelTo($gift->current_period_ends_at);

    expect($user->fresh()->activeSubscription?->getKey())->toBe($renewing->getKey());
});

it('starts the stacked row at once when the provider ends the covering row early', function (): void {
    Tests\Feature\Billing\LemonSqueezyTestSupport::configure();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $covering = Tests\Feature\Billing\LemonSqueezyTestSupport::linkProviderSubscription(Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => $this->now->copy()->subMonth(),
        'ends_at' => $this->now->copy()->addMonth(),
        'current_period_starts_at' => $this->now->copy()->subMonth(),
        'current_period_ends_at' => $this->now->copy()->addMonth(),
        'auto_renew' => true,
    ]));
    $covering->forceFill(['cancel_at_period_end' => true])->save();
    $stacked = $this->grantPlan($user, 'plus');
    $covering->forceFill(['cancel_at_period_end' => false])->save();

    $this->travelTo($this->now->copy()->addDays(3));

    Tests\Feature\Billing\LemonSqueezyTestSupport::post($this, Tests\Feature\Billing\LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        (string) $covering->provider_subscription_id,
        ['status' => 'paused', 'pause' => ['mode' => 'void']],
    ))->assertOk();

    $stacked->refresh();

    expect($covering->fresh()->statusValue())->toBe(SubscriptionStatus::Expired->value)
        ->and($stacked->current_period_starts_at->equalTo(Carbon::now()))->toBeTrue()
        ->and($stacked->current_period_ends_at->equalTo(Carbon::now()->addDays(30)))->toBeTrue()
        ->and($user->fresh()->activeSubscription?->getKey())->toBe($stacked->getKey());
});

it('extends the granting row on a purchase and moves the queued row behind it', function (): void {
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $paid = $this->grantPaidPlan($user, 'premium');
    $stacked = $this->grantPlan($user, 'plus');
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = App\Models\PaymentProvider::query()->firstOrCreate(['code' => 'paynet'], ['name' => 'Paynet', 'is_active' => true]);
    $intent = App\Models\PaymentIntent::query()->create([
        'public_id' => (string) Illuminate\Support\Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $premium->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => (int) $premium->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => ['change_type' => 'renewal'],
        'expires_at' => $this->now->copy()->addHour(),
    ]);
    $newEnd = $paid->current_period_ends_at->copy()->addMonths(max(1, (int) $premium->duration_months));

    app(CheckoutService::class)->confirmPaid($intent, 'ext-stacked-renewal', []);

    $stacked->refresh();

    expect($paid->fresh()->current_period_ends_at->equalTo($newEnd))->toBeTrue()
        ->and($stacked->plan->code)->toBe('plus')
        ->and($stacked->current_period_starts_at->equalTo($newEnd))->toBeTrue();
});

it('lists a user with only a queued grant as not active in the admin users table', function (): void {
    $holder = User::factory()->create();
    $this->grantPlan($holder, 'plus');
    $queuedOnly = User::factory()->create();
    $startsAt = $this->now->copy()->addDays(10);
    $this->grantPlan($queuedOnly, 'plus', ['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addDays(30)]);

    $this->actingAs($this->admin, 'admin');

    Livewire::test(App\Filament\Resources\Users\Pages\ListUsers::class)
        ->filterTable('subscription_state', 'active')
        ->assertCanSeeTableRecords([$holder])
        ->assertCanNotSeeTableRecords([$queuedOnly]);
});

it('tells Paynet the period of the plan the user holds now', function (): void {
    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);
    $user = User::factory()->create(['email_verified_at' => $this->now, 'username' => 'queued_buyer']);
    $paid = $this->grantPaidPlan($user, 'premium');
    $this->grantPlan($user, 'plus');

    $this->postJson('/payments/paynet/webhook', [
        'jsonrpc' => '2.0',
        'id' => 71,
        'method' => 'GetInformation',
        'params' => ['serviceId' => 'paynet-service', 'fields' => ['username' => 'queued_buyer']],
    ], ['Authorization' => 'Basic '.base64_encode('paynet-user:paynet-pass')])
        ->assertOk()
        ->assertJsonPath('result.fields.subscription_end', $paid->current_period_ends_at->format('Y-m-d'));
});

it('reserves a seat behind a queued paid row instead of forfeiting it', function (): void {
    $user = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($user);
    $startsAt = $this->now->copy()->addDays(10);
    $queued = $this->grantPlan($user, 'plus', ['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addDays(30)]);

    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 2);
    $member = app(SeatService::class)->activate(OrganizationTestSupport::member($organization, $user));

    expect(SeatStatus::normalize($member->seat_status))->toBe(SeatStatus::PendingPersonalExpiry)
        ->and($queued->fresh()->statusValue())->toBe(SubscriptionStatus::Active->value);
});

it('charges a card once while its renewal is pending, whatever moves the queue', function (Closure $change): void {
    $this->fakeClick(chargeStatus: 1);
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subDays(20), $this->now->copy()->addDays(10));
    $gift = $this->grantPaidPlan($user, 'plus');
    $checkout = app(CheckoutService::class);

    $this->travelTo($gift->current_period_ends_at->copy()->subHours(12));
    $checkout->chargeRenewal($card->fresh());

    expect($this->cardCharges())->toBe(1);

    $this->travel(30)->minutes();
    $change($user, $gift->fresh());
    $this->travel(30)->minutes();
    $checkout->chargeRenewal($card->fresh());
    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($this->cardCharges())->toBe(1);
})->with([
    'admin revokes the gift' => [fn (User $user, Subscription $gift) => app(AdminSubscriptionManagementService::class)->revokeAdminGrant($gift, 'Wrong gift.')],
    'admin shortens the gift' => [fn (User $user, Subscription $gift) => app(AdminSubscriptionManagementService::class)->update($gift, [
        'plan_id' => $gift->plan_id,
        'status' => 'active',
        'starts_at' => $gift->current_period_starts_at,
        'ends_at' => $gift->current_period_ends_at->copy()->subHours(6),
    ])],
    'admin adds a grant' => [fn (User $user, Subscription $gift) => app(AdminSubscriptionManagementService::class)->createForUser($user, [
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'active',
        'source' => 'admin',
    ])],
    'the gift is refunded' => [fn (User $user, Subscription $gift) => DB::transaction(fn () => RefundRules::returnSubscriptionToFree($gift, RefundRules::freePlan(), 'refund'))],
]);

it('waits for the paid period to end before moving a card row onto a short gift', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subDays(20), $this->now->copy()->addDays(10));
    $end = $card->current_period_ends_at->copy();
    $gift = $this->grantPlan($user, 'plus', ['starts_at' => $this->now, 'ends_at' => $this->now->copy()->addHours(12)]);
    $checkout = app(CheckoutService::class);

    $this->travelTo($end->copy()->subHours(6));

    expect($checkout->chargeRenewal($card->fresh()))->toBeFalse()
        ->and($card->fresh()->current_period_ends_at->equalTo($end))->toBeTrue()
        ->and($this->cardCharges())->toBe(0);

    $this->travelTo($end->copy()->addHour());
    $checkout->chargeRenewal($card->fresh());

    expect($this->cardCharges())->toBe(1)
        ->and($card->fresh()->current_period_starts_at->equalTo($gift->current_period_ends_at))->toBeTrue()
        ->and(PaymentEvent::query()->where('event', PaymentEvent::RENEWAL_PERIOD_REANCHORED)->count())->toBe(1);
});

it('queues a gift behind a card row in its retry grace and moves the charge after it', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->subHours(6), failures: 1);
    $gift = $this->grantPlan($user, 'premium');
    $checkout = app(CheckoutService::class);

    expect($gift->current_period_starts_at->equalTo($this->now))->toBeTrue()
        ->and($card->fresh()->current_period_ends_at->equalTo($this->now))->toBeTrue();

    $this->travel(2)->hours();
    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($this->cardCharges())->toBe(0)
        ->and($user->fresh()->activeSubscription?->getKey())->toBe($gift->getKey());

    $this->travelTo($gift->current_period_ends_at->copy()->subHours(12));
    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($this->cardCharges())->toBe(1)
        ->and($card->fresh()->current_period_starts_at->equalTo($gift->current_period_ends_at))->toBeTrue();
});

it('drops a due-set row past its retry grace unless a queued row continues it', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $this->cardRow($user, $this->now->copy()->subMonths(2), $this->now->copy()->subDays(10));

    expect(app(CheckoutService::class)->subscriptionsDueForRenewal())->toHaveCount(0);
});

it('lets a grant that starts behind a live free window win once it starts', function (): void {
    $user = User::factory()->create();
    $free = app(FreeSubscriptionService::class)->ensure($user);
    $startsAt = $this->now->copy()->addDays(5);
    $grant = $this->grantPlan($user, 'plus', ['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addDays(7)]);

    $this->travelTo($startsAt->copy()->addHour());

    expect($user->fresh()->activeSubscription?->getKey())->toBe($grant->getKey());

    $this->travelTo($startsAt->copy()->addDays(7)->addHour());

    expect($user->fresh()->activeSubscription?->getKey())->toBe($free->getKey());
});

it('counts the sidebar and the time-left card to the coverage end in the last days of a covered period', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $paid = $this->grantPaidPlan($user, 'premium');
    $stacked = $this->grantPlan($user, 'premium');
    $this->travelTo($paid->current_period_ends_at->copy()->subDays(3)->subHour());

    $response = $this->actingAs($user->fresh())->get('/en/dashboard')->assertOk();
    $daysLeft = collect($response->viewData('dashboardOverviewCards'))->firstWhere('icon', 'calendar');

    expect($daysLeft['value'])->toBe(__('dashboard.days_count', ['count' => 93], 'en'))
        ->and($daysLeft['label'])->toBe(__('dashboard.access_left', [], 'en'));
    $response->assertSee('<span class="min-w-0">'.__('billing.active_until', ['date' => $stacked->current_period_ends_at->format('d.m.Y')], 'en'), false)
        ->assertDontSee('bg-warning-700 hover:bg-warning-800', false);
});

it('keeps the sidebar on the current plan end and names the next plan when it differs', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $paid = $this->grantPaidPlan($user, 'premium');
    $stacked = $this->grantPlan($user, 'plus');
    $this->travelTo($paid->current_period_ends_at->copy()->subHours(5));

    $response = $this->actingAs($user->fresh())->get('/en/dashboard')->assertOk();
    $card = $response->viewData('dashboardSubscriptionCard');

    $response->assertSee('<span class="min-w-0">'.__('billing.active_until', ['date' => $paid->current_period_ends_at->format('d.m.Y')], 'en'), false)
        ->assertSee(__('billing.then_until', ['plan' => $stacked->plan->name, 'date' => $stacked->current_period_ends_at->format('d.m.Y')], 'en'))
        ->assertDontSee('bg-warning-700 hover:bg-warning-800', false);
    expect($card['periodEndText'])->toBe($paid->current_period_ends_at->format('d.m.Y'));
});

it('names the coverage end when more than one period is queued', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $this->grantPaidPlan($user, 'premium');
    $first = $this->grantPlan($user, 'plus');
    $last = $this->grantPlan($user, 'vip');

    $card = $this->actingAs($user->fresh())->get('/en/dashboard')->assertOk()->viewData('dashboardSubscriptionCard');

    expect($card['nextPeriodText'])->toBe(__('dashboard.next_period_chain', [
        'plan' => $first->plan->name,
        'start' => $first->current_period_starts_at->format('d.m.Y'),
        'end' => $first->current_period_ends_at->format('d.m.Y'),
        'until' => $last->current_period_ends_at->format('d.m.Y'),
    ], 'en'));
});

it('lists only users whose coverage ends within a week as ending soon', function (): void {
    $covered = User::factory()->create();
    $coveredRow = $this->grantPlan($covered, 'premium', ['starts_at' => $this->now->copy()->subDays(80), 'ends_at' => $this->now->copy()->addDays(3)]);
    $this->grantPlan($covered, 'plus');
    $ending = User::factory()->create();
    $this->grantPlan($ending, 'premium', ['starts_at' => $this->now->copy()->subDays(80), 'ends_at' => $this->now->copy()->addDays(3)]);

    expect($coveredRow->current_period_ends_at->equalTo($this->now->copy()->addDays(3)))->toBeTrue();

    $this->actingAs($this->admin, 'admin');

    Livewire::test(App\Filament\Resources\Users\Pages\ListUsers::class)
        ->filterTable('subscription_state', 'ending_soon')
        ->assertCanSeeTableRecords([$ending])
        ->assertCanNotSeeTableRecords([$covered]);
});

it('leaves a provider row starting at the covering end where it is', function (): void {
    LemonSqueezyTestSupport::configure();
    $user = User::factory()->create();
    $covering = $this->grantPlan($user, 'premium');
    $provider = LemonSqueezyTestSupport::linkProviderSubscription(Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $covering->current_period_ends_at,
        'ends_at' => $covering->current_period_ends_at->copy()->addMonth(),
        'current_period_starts_at' => $covering->current_period_ends_at,
        'current_period_ends_at' => $covering->current_period_ends_at->copy()->addMonth(),
        'auto_renew' => true,
    ]));

    $this->travel(1)->day();
    app(AdminSubscriptionManagementService::class)->revokeAdminGrant($covering, 'Wrong plan.');

    expect($provider->fresh()->current_period_starts_at->equalTo($covering->current_period_ends_at))->toBeTrue();
});

it('records a payment event when a Lemon row resumes renewing over a queued grant', function (): void {
    LemonSqueezyTestSupport::configure();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $lemon = LemonSqueezyTestSupport::linkProviderSubscription(Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $this->now->copy()->subMonth(),
        'ends_at' => $this->now->copy()->addMonth(),
        'current_period_starts_at' => $this->now->copy()->subMonth(),
        'current_period_ends_at' => $this->now->copy()->addMonth(),
    ]));
    $lemon->forceFill(['auto_renew' => false, 'cancel_at_period_end' => true])->save();
    $this->grantPlan($user, 'plus');
    $this->travel(1)->hour();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_resumed',
        (string) $lemon->provider_subscription_id,
        ['status' => 'active', 'cancelled' => false],
    ))->assertOk();

    expect($lemon->fresh()->renewsWithProvider())->toBeTrue()
        ->and(PaymentEvent::query()->where('event', PaymentEvent::PROVIDER_RENEWS_OVER_QUEUED_GRANT)->count())->toBe(1);
});

it('counts a reservation the sweep re-reserves as not promoted', function (): void {
    $user = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($user);
    $startsAt = $this->now->copy()->addDays(10);
    $this->grantPlan($user, 'plus', ['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addDays(30)]);
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 2);
    $member = app(SeatService::class)->activate(OrganizationTestSupport::member($organization, $user));

    expect(SeatStatus::normalize($member->seat_status))->toBe(SeatStatus::PendingPersonalExpiry)
        ->and(app(SeatService::class)->promoteExpiredReservations())->toBe(0);
});

it('reserves a resumed seat behind a queued paid row and starts a stood-down queued row now', function (): void {
    $user = User::factory()->create();
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 2);
    $member = app(SeatService::class)->activate(OrganizationTestSupport::member($organization, $user));
    app(SeatService::class)->suspend($member->refresh());
    $startsAt = $this->now->copy()->addDays(10);
    $queued = $this->grantPlan($user, 'plus', ['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addDays(30)]);

    $resumed = app(SeatService::class)->resume($member->refresh());

    expect(SeatStatus::normalize($resumed->seat_status))->toBe(SeatStatus::PendingPersonalExpiry)
        ->and($queued->fresh()->statusValue())->toBe(SubscriptionStatus::Active->value);

    $other = User::factory()->create();
    $this->grantPaidPlan($other, 'premium');
    $stacked = $this->grantPlan($other, 'plus');
    app(SeatService::class)->activate(OrganizationTestSupport::member($organization, $other), forfeitPersonal: true);
    $stacked->refresh();

    expect($stacked->current_period_starts_at->equalTo($this->now))->toBeTrue()
        ->and($stacked->starts_at->equalTo($this->now))->toBeTrue()
        ->and($stacked->current_period_ends_at->equalTo($this->now))->toBeTrue();
});

it('records the moved rows of a reflow and keeps starts_at with the period', function (): void {
    $user = User::factory()->create();
    $covering = $this->grantPlan($user, 'premium');
    $stacked = $this->grantPlan($user, 'plus');
    $this->travel(5)->days();

    app(AdminSubscriptionManagementService::class)->revokeAdminGrant($covering, 'Wrong plan.');
    $stacked->refresh();
    $event = PaymentEvent::query()->where('event', PaymentEvent::SUBSCRIPTION_QUEUE_REFLOWED)->sole();
    $audit = App\Models\AdminAuditLog::query()->where('action', 'subscription.revoked')->sole();

    expect($stacked->starts_at->equalTo(Carbon::now()))->toBeTrue()
        ->and(data_get($event->context, 'moved.0.subscription_id'))->toBe($stacked->getKey())
        ->and(data_get($audit->context, 'queue_moved.0.subscription_id'))->toBe($stacked->getKey());
});

it('moves the queue behind a legacy row by its ends_at when a purchase extends it', function (): void {
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();
    $legacy = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $premium->getKey(),
        'status' => 'active',
        'source' => 'import',
        'starts_at' => $this->now->copy()->subDays(10),
        'ends_at' => $this->now->copy()->addDays(20),
    ]);
    $stacked = $this->grantPlan($user, 'plus');
    $provider = App\Models\PaymentProvider::query()->firstOrCreate(['code' => 'paynet'], ['name' => 'Paynet', 'is_active' => true]);
    $intent = App\Models\PaymentIntent::query()->create([
        'public_id' => (string) Illuminate\Support\Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $premium->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => (int) $premium->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => ['change_type' => 'renewal'],
        'expires_at' => $this->now->copy()->addHour(),
    ]);

    expect($stacked->current_period_starts_at->equalTo($legacy->ends_at))->toBeTrue();

    app(CheckoutService::class)->confirmPaid($intent, 'ext-legacy-renewal', []);

    expect($stacked->fresh()->current_period_starts_at->equalTo($legacy->fresh()->effectivePeriodEndsAt()))->toBeTrue();
});

it('re-arms the card row when the gift behind it ends early, so the next sweep charges it', function (Closure $end): void {
    $this->clickReportsNotFound();
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subDays(20), $this->now->copy()->addDays(10));
    $gift = $this->grantPaidPlan($user, 'premium');

    $this->travelTo($card->current_period_ends_at->copy()->addDays(15));
    $end($gift->fresh());

    expect($card->fresh()->current_period_ends_at->equalTo(Carbon::now()))->toBeTrue()
        ->and($user->fresh()->activeSubscription?->getKey())->toBe($card->getKey())
        ->and(PaymentEvent::query()->where('event', PaymentEvent::RENEWAL_PERIOD_REANCHORED)->where('subscription_id', $card->getKey())->count())->toBe(1);

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($this->cardCharges())->toBe(1);
})->with([
    'admin revokes the gift' => [fn (Subscription $gift) => app(AdminSubscriptionManagementService::class)->revokeAdminGrant($gift, 'Wrong gift.')],
    'the gift is refunded' => [fn (Subscription $gift) => DB::transaction(fn () => RefundRules::returnSubscriptionToFree($gift, RefundRules::freePlan(), 'refund'))],
]);

it('re-arms a card row whose retry grace a gift took over when that gift is revoked', function (): void {
    $this->clickReportsNotFound();
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->subHours(6), failures: 2);
    $gift = $this->grantPlan($user, 'premium');

    expect($card->fresh()->auto_renew_failures)->toBe(0);

    $this->travel(10)->days();
    app(AdminSubscriptionManagementService::class)->revokeAdminGrant($gift, 'Wrong gift.');
    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($this->cardCharges())->toBe(1);
});

it('keeps the chain contiguous when the middle of card, gift, gift is cut', function (): void {
    $this->clickReportsNotFound();
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subDays(20), $this->now->copy()->addDays(10));
    $first = $this->grantPlan($user, 'plus');
    $second = $this->grantPlan($user, 'plus');

    $this->travelTo($card->current_period_ends_at->copy()->addDays(10));
    app(AdminSubscriptionManagementService::class)->revokeAdminGrant($first, 'Wrong gift.');
    $second->refresh();

    expect($second->current_period_starts_at->equalTo(Carbon::now()))->toBeTrue()
        ->and($card->fresh()->current_period_ends_at->equalTo($second->current_period_starts_at))->toBeTrue()
        ->and(app(CheckoutService::class)->subscriptionsDueForRenewal())->toHaveCount(0);

    $this->travelTo($second->current_period_ends_at->copy()->subHours(12));

    expect(app(CheckoutService::class)->subscriptionsDueForRenewal()->pluck('id')->all())->toBe([$card->getKey()]);
});

it('refuses any claim inside six hours of the last one, whatever its period', function (): void {
    $this->clickReportsNotFound();
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $card->forceFill(['renewal_claimed_period' => '2026-01-01 00:00:00', 'renewal_claimed_at' => $this->now->copy()->subHour()])->save();

    expect(app(CheckoutService::class)->chargeRenewal($card->fresh()))->toBeFalse()
        ->and($this->cardCharges())->toBe(0);
});

it('adds at most one query to the dashboard for a queued period', function (): void {
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $count = function (User $user) use (&$queries): int {
        $this->actingAs($user->fresh())->get('/en/dashboard')->assertOk();
        $queries = 0;
        $this->actingAs($user->fresh())->get('/en/dashboard')->assertOk();

        return $queries;
    };
    $plain = User::factory()->create(['locale' => 'en']);
    $this->grantPaidPlan($plain, 'premium');
    $queued = User::factory()->create(['locale' => 'en']);
    $this->grantPaidPlan($queued, 'premium');
    $this->grantPlan($queued, 'plus');

    expect($count($queued))->toBeLessThanOrEqual($count($plain) + 1);

    App\Services\Billing\SubscriptionQueue::displayRows((int) $queued->getKey());
    $queries = 0;
    App\Services\Billing\SubscriptionQueue::displayRows((int) $queued->getKey());

    expect($queries)->toBe(0);
});

it('never lists a free window as ending soon', function (): void {
    $freeUser = User::factory()->create();
    $free = app(FreeSubscriptionService::class)->ensure($freeUser);
    $free->forceFill(['current_period_ends_at' => $this->now->copy()->addDays(3), 'ends_at' => $this->now->copy()->addDays(3)])->save();
    $paidUser = User::factory()->create();
    $this->grantPlan($paidUser, 'premium', ['starts_at' => $this->now->copy()->subDays(80), 'ends_at' => $this->now->copy()->addDays(3)]);

    $this->actingAs($this->admin, 'admin');

    Livewire::test(App\Filament\Resources\Users\Pages\ListUsers::class)
        ->filterTable('subscription_state', 'ending_soon')
        ->assertCanSeeTableRecords([$paidUser])
        ->assertCanNotSeeTableRecords([$freeUser]);
});

it('raises the Lemon resume alert once, not on every later update', function (): void {
    LemonSqueezyTestSupport::configure();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $lemon = LemonSqueezyTestSupport::linkProviderSubscription(Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $this->now->copy()->subMonth(),
        'ends_at' => $this->now->copy()->addMonth(),
        'current_period_starts_at' => $this->now->copy()->subMonth(),
        'current_period_ends_at' => $this->now->copy()->addMonth(),
    ]));
    $lemon->forceFill(['auto_renew' => false, 'cancel_at_period_end' => true])->save();
    $this->grantPlan($user, 'plus');

    foreach ([1, 2] as $hour) {
        $this->travel(1)->hour();
        LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
            'subscription_updated',
            (string) $lemon->provider_subscription_id,
            ['status' => 'active', 'cancelled' => false, 'updated_at' => now()->toIso8601String()],
        ))->assertOk();
    }

    expect(PaymentEvent::query()->where('event', PaymentEvent::PROVIDER_RENEWS_OVER_QUEUED_GRANT)->count())->toBe(1);
});

it('keeps a card row due when a Lemon row follows it', function (): void {
    $this->clickReportsNotFound();
    $this->fakeClick();
    LemonSqueezyTestSupport::configure();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    LemonSqueezyTestSupport::linkProviderSubscription(Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $card->current_period_ends_at,
        'ends_at' => $card->current_period_ends_at->copy()->addMonth(),
        'current_period_starts_at' => $card->current_period_ends_at,
        'current_period_ends_at' => $card->current_period_ends_at->copy()->addMonth(),
        'auto_renew' => true,
    ]));

    expect(app(CheckoutService::class)->subscriptionsDueForRenewal()->pluck('id')->all())->toBe([$card->getKey()]);
});

it('leaves the card row alone when the ended row had already run out', function (): void {
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $start = $this->now->copy()->subDays(40);
    $card = $this->cardRow($user, $start->copy()->subMonth(), $start);
    $gift = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'admin',
        'starts_at' => $start,
        'ends_at' => $start->copy()->addDays(30),
        'current_period_starts_at' => $start,
        'current_period_ends_at' => $start->copy()->addDays(30),
    ]);

    DB::transaction(fn () => RefundRules::returnSubscriptionToFree($gift, RefundRules::freePlan(), 'refund'));

    expect($card->fresh()->current_period_ends_at->equalTo($start))->toBeTrue()
        ->and(PaymentEvent::query()->where('event', PaymentEvent::RENEWAL_PERIOD_REANCHORED)->count())->toBe(0);
});

it('never cuts a running card row when the queued gift behind it is revoked', function (): void {
    $this->fakeClickPaidById();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subDays(20), $this->now->copy()->addDays(10));
    $gift = $this->grantPlan($user, 'premium');

    expect($gift->current_period_starts_at->equalTo($card->current_period_ends_at))->toBeTrue();

    $this->travel(2)->days();
    app(AdminSubscriptionManagementService::class)->revokeAdminGrant($gift->fresh(), 'Wrong.');

    expect($card->fresh()->current_period_ends_at->equalTo($this->now->copy()->addDays(10)))->toBeTrue();
});

it('dates the sidebar to the current plan run and names the next run', function (array $plans, int $currentRun, int $nextRun, ?int $accessUntil): void {
    $user = User::factory()->create(['locale' => 'en']);
    $rows = [$this->grantPaidPlan($user, $plans[0])];

    foreach (array_slice($plans, 1) as $code) {
        $rows[] = $this->grantPlan($user, $code);
    }

    $html = $this->actingAs($user->fresh())->get('/en/dashboard')->assertOk()->getContent();
    $date = fn (int $i): string => $rows[$i]->fresh()->current_period_ends_at->format('d.m.Y');
    $then = $accessUntil === null
        ? __('billing.then_until', ['plan' => $rows[$nextRun]->plan->name, 'date' => $date($nextRun)], 'en')
        : __('billing.then_until_access', ['plan' => $rows[$nextRun]->plan->name, 'date' => $date($nextRun), 'until' => $date($accessUntil)], 'en');

    expect($html)->toContain('<span class="min-w-0">'.__('billing.active_until', ['date' => $date($currentRun)], 'en'))
        ->and($html)->toContain(e($then));
})->with([
    'PREMIUM, PLUS, VIP' => [['premium', 'plus', 'vip'], 0, 1, 2],
    'PREMIUM, PREMIUM, PLUS' => [['premium', 'premium', 'plus'], 1, 2, null],
]);

it('warns in the sidebar about a short tail that ends inside the reminder window', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $paid = $this->grantPaidPlan($user, 'premium');
    $this->grantPlan($user, 'premium', ['starts_at' => $this->now, 'ends_at' => $this->now->copy()->addDays(2)]);
    $this->travelTo($paid->current_period_ends_at->copy()->subDay()->subHour());

    $this->actingAs($user->fresh())->get('/en/dashboard')->assertOk()->assertSee('bg-warning-700 hover:bg-warning-800', false);
});

it('reserves a seat behind a queued paid plan once, however often the sweep runs', function (): void {
    $user = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($user);
    $startsAt = $this->now->copy()->addDays(10);
    $this->grantPlan($user, 'plus', ['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addDays(30)]);
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 2);
    $member = app(SeatService::class)->activate(OrganizationTestSupport::member($organization, $user));

    foreach (range(1, 3) as $hour) {
        $this->travel(1)->hours();
        app(SeatService::class)->promoteExpiredReservations();
    }

    app(SeatService::class)->activate($member->fresh());

    expect(App\Models\OrganizationAuditLog::query()->where('action', 'seat.reserved')->count())->toBe(1)
        ->and($licence->fresh()->seats_used)->toBe(1)
        ->and(SeatStatus::normalize($member->fresh()->seat_status))->toBe(SeatStatus::PendingPersonalExpiry);
});
