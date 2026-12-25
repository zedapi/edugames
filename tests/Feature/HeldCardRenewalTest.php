<?php

use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Mail\Billing\SubscriptionReminderMail;
use App\Models\AdminAuditLog;
use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\SubscriptionReminderService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Billing\RowLockQueryLog;
use Tests\Feature\Billing\SubscriptionQueueTestSupport;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class, SubscriptionQueueTestSupport::class);

beforeEach(function (): void {
    $this->bootQueueScenario();
});

it('resolves a renewal intent left without a charge and lets the next sweep charge', function (Closure $lookup, string $intentStatus, int $chargesAfter): void {
    $this->clickReportsNotFound();
    $this->fakeClick($lookup, $lookup);
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $checkout = app(CheckoutService::class);
    $intent = $this->unsentRenewalIntent($card, $user);

    $this->travel(7)->hours();

    expect($checkout->chargeRenewal($card->fresh()))->toBeFalse()
        ->and(app(BillingInvariantMonitor::class)->snapshot()['renewal_intents_unsent_unresolved'])->toBe(1);

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe($intentStatus);

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($this->cardCharges())->toBe($chargesAfter);
})->with([
    'Click never saw it' => [clickAnswer(errorCode: -5014, errorNote: 'Not found'), 'failed', 1],
    'Click charged it' => [clickAnswer(777, 2), 'paid', 0],
]);

it('settles a renewal Click confirmed but this side failed to record, and never charges it twice', function (Closure $byId, string $status): void {
    config(['edugames.payments.click.not_found_error_codes' => [-5014]]);
    $this->fakeClick($byId);
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $thrown = false;
    Event::listen('eloquent.saving: '.Subscription::class, function (Subscription $row) use (&$thrown, $card): void {
        if (! $thrown && $row->is($card) && $row->isDirty('current_period_ends_at')) {
            $thrown = true;

            throw new RuntimeException('settle failed');
        }
    });

    $this->artisan('billing:charge-renewals')->assertExitCode(0);
    $intent = PaymentIntent::query()->where('metadata->renewal_subscription_id', $card->getKey())->sole();

    expect($this->cardCharges())->toBe(1)
        ->and((string) data_get($intent->metadata, 'click_payment_id'))->toBe('987654');

    $this->travel(40)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);
    $this->travel(1)->day();
    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe($status)
        ->and($this->cardCharges())->toBe(1);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'status_by_mti'));
})->with([
    'Click reports it paid' => [clickAnswer(987654, 2), 'paid'],
    'Click still processing' => [clickAnswer(987654, 1), 'pending'],
]);

it('accepts "not found" only for a configured Click error code and records it', function (array $codes, string $status, int $events): void {
    config(['edugames.payments.click.not_found_error_codes' => $codes]);
    $this->fakeClickPaidById();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);

    $this->travel(40)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe($status)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::CARD_CHARGE_NOT_FOUND)->count())->toBe($events);

    $this->travel(2)->hours();

    expect(app(BillingInvariantMonitor::class)->snapshot()['renewal_intents_unsent_unresolved'])->toBe($status === 'failed' ? 0 : 1);
})->with([
    'no code confirmed' => [[], 'pending', 0],
    'Click not-found code confirmed' => [[-5014], 'failed', 1],
]);

it('answers -9 to a Click Complete for a renewal intent already given up', function (): void {
    config(['edugames.payments.click.not_found_error_codes' => [-5014]]);
    $this->fakeClickPaidById();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $end = $card->fresh()->current_period_ends_at;

    $this->travel(40)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    $this->clickCompletes($intent->fresh(['payment', 'provider']), 40001)->assertOk()->assertJsonPath('error', -9);

    expect($intent->fresh()->status)->toBe('failed')
        ->and($card->fresh()->current_period_ends_at->equalTo($end))->toBeTrue();
});

it('answers -7 to a Click Complete that loses a lock race', function (): void {
    $this->fakeClickPaidById();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->partialMock(CheckoutService::class, fn ($mock) => $mock->shouldReceive('confirmPaid')
        ->andThrow(new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock')));

    $this->clickCompletes($intent->fresh(['payment', 'provider']), 40002)->assertOk()->assertJsonPath('error', -7);
});

it('reads the Click id from the payment row of an intent recorded before the id moved onto it', function (): void {
    config(['edugames.payments.click.not_found_error_codes' => [-5014]]);
    $this->fakeClickPaidById();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $intent->payment->forceFill(['external_transaction_id' => '987654'])->save();

    $this->travel(40)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('paid');
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'status_by_mti'));
});

it('still resolves an unsent renewal intent that billing:expire-pending already expired', function (): void {
    config(['edugames.payments.click.not_found_error_codes' => [-5014]]);
    $this->fakeClickPaidById();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);

    $this->travel(2)->hours();
    $this->artisan('billing:expire-pending')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('expired');

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('failed');
});

it('finds an unsent intent made before midnight under the next day', function (): void {
    $this->travelTo(Carbon::parse('2026-06-30 23:59:00'));
    Http::fake([
        '*card_token/payment' => Http::response(['payment_id' => 1, 'payment_status' => 2, 'error_code' => 0]),
        '*payment/status_by_mti/*/2026-06-30' => clickAnswer(errorCode: -5014, errorNote: 'Not found'),
        '*payment/status_by_mti/*/2026-07-01' => clickAnswer(4242),
        '*payment/status/*' => clickAnswer(4242, 2),
        '*' => Http::response([], 200),
    ]);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $card = $this->cardRow($user, now()->subMonth(), now()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);

    $this->travel(40)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('paid');
});

it('lets an operator with payments.manage resolve a held renewal as paid or failed, audited', function (string $outcome, string $status): void {
    $this->fakeClickPaidById();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);

    if ($outcome === 'paid') {
        $this->clickReportsCharge('987654', 2);
    }
    $end = $card->fresh()->current_period_ends_at;
    $this->travel(40)->minutes();
    $this->actingAs($this->admin, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListPayments::class)
        ->assertActionVisible(TestAction::make('resolve_held_renewal')->table($intent->payment))
        ->callAction(TestAction::make('resolve_held_renewal')->table($intent->payment), ['outcome' => $outcome, 'click_payment_id' => '987654', 'reason' => 'Checked the Click cabinet.'])
        ->assertHasNoActionErrors();

    $card->refresh();

    expect($intent->fresh()->status)->toBe($status)
        ->and(AdminAuditLog::query()->where('action', 'payment.renewal_resolved')->count())->toBe(1)
        ->and($outcome === 'paid' ? $card->current_period_ends_at->greaterThan($end) : $card->renewal_claimed_period === null)->toBeTrue();
})->with([
    'paid' => ['paid', 'paid'],
    'failed' => ['failed', 'failed'],
]);

it('refuses the held-renewal resolution without payments.manage', function (): void {
    $this->fakeClickPaidById();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->travel(40)->minutes();

    expect(fn () => app(CheckoutService::class)->resolveHeldRenewal(User::factory()->create(), $intent->payment, 'failed', 'x'))
        ->toThrow(Illuminate\Auth\Access\AuthorizationException::class)
        ->and($intent->fresh()->status)->toBe('pending');
});

it('tells the subscriber once to pay again when access stops while a renewal is held', function (): void {
    $this->fakeClickPaidById();
    Mail::fake();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $this->unsentRenewalIntent($card, $user);
    $reminders = app(SubscriptionReminderService::class);

    $this->travel(1)->day();
    $reminders->sendDueReminders();

    expect(Notification::query()->where('message_key', 'notifications.billing.subscription_renewal_held_message')->count())->toBe(0);

    $this->travel(3)->days();
    $reminders->sendDueReminders();
    $reminders->sendDueReminders();

    expect(Notification::query()->where('message_key', 'notifications.billing.subscription_renewal_held_message')->pluck('link')->all())->toBe(['/en/pricing']);

    (new App\Jobs\SendSubscriptionReminderEmailJob((int) NotificationDeliveryAttempt::query()->latest('id')->firstOrFail()->getKey()))->handle();

    Mail::assertSent(SubscriptionReminderMail::class, fn (SubscriptionReminderMail $mail): bool => str_contains((string) $mail->content()->with['pricingUrl'], '/en/pricing')
        && $mail->content()->with['ctaText'] === __('billing.reminders.held_cta', [], 'en')
        && $mail->content()->with['badge'] === __('billing.reminders.held_badge', [], 'en'));
});

it('lets an expired renewal intent settle on a late Complete instead of answering -9', function (): void {
    $this->fakeClickPaidById();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->travel(2)->hours();
    $this->artisan('billing:expire-pending')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('expired');

    $this->clickCompletes($intent->fresh(['payment', 'provider']), 50001)->assertOk()->assertJsonPath('error', 0);

    expect($intent->fresh()->status)->toBe('paid');
});

it('records charge_not_found only when the intent is really failed', function (): void {
    config(['edugames.payments.click.not_found_error_codes' => [-5014]]);
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $this->fakeClickPaidById();
    $intent = $this->unsentRenewalIntent($card, $user);
    Http::fake([
        '*payment/status_by_mti/*' => function (Illuminate\Http\Client\Request $request) use ($intent) {
            PaymentIntent::query()->whereKey($intent->getKey())->update(['status' => 'paid']);

            return clickAnswer(errorCode: -5014, errorNote: 'Not found')($request);
        },
        '*' => Http::response([], 200),
    ]);
    $this->travel(40)->minutes();

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect(PaymentEvent::query()->where('event', PaymentEvent::CARD_CHARGE_NOT_FOUND)->count())->toBe(0);
});

it('does not offer a renewal charge Click is still processing', function (): void {
    $this->fakeClick(clickAnswer(987654, 1), chargeStatus: 1);
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    [, $intent] = $this->processingRenewal($user);
    $this->travel(40)->minutes();
    $this->openAdminPanel();

    Livewire::test(ListPayments::class)->assertActionHidden($this->resolveHeldAction($intent));

    expect(fn () => $this->resolveHeld($intent, 'failed'))->toThrow(ValidationException::class, __('admin.payments.resolve_held_renewal_not_held'))
        ->and($intent->fresh()->status)->toBe('pending')
        ->and((bool) data_get($intent->fresh()->metadata, 'charge_pending'))->toBeTrue();
});

it('offers a processing charge once it is past the stale window, and fails it when Click gives no definite answer', function (array|Closure $answer): void {
    $this->fakeClick(clickAnswer(987654, 1), chargeStatus: 1);
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    [$card, $intent] = $this->processingRenewal($user);
    $this->travel(49)->hours();
    $this->fakeClick($answer);
    $this->openAdminPanel();

    Livewire::test(ListPayments::class)
        ->assertActionVisible($this->resolveHeldAction($intent))
        ->callAction($this->resolveHeldAction($intent), ['outcome' => 'failed', 'reason' => 'Checked the Click cabinet.'])
        ->assertHasNoActionErrors();

    expect($intent->fresh()->status)->toBe('failed')
        ->and($card->fresh()->renewal_claimed_period)->toBeNull()
        ->and($this->clickLookups('payment/status/12345/987654'))->toBe(1);
})->with([
    'not found' => [fn () => clickAnswer(errorCode: -5014, errorNote: 'Not found')],
    'an error that echoes the charge' => [['error_code' => -1, 'payment_id' => 987654, 'payment_status' => 1]],
    'an id without a status' => [['error_code' => 0, 'payment_id' => 987654]],
    'a status without an id' => [['error_code' => 0, 'payment_status' => 1]],
]);

it('refuses Paid when Click reports the charge failed, and says so', function (): void {
    $this->clickReportsCharge(777001, -1);
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $end = $card->fresh()->current_period_ends_at;
    $this->travel(40)->minutes();
    $this->openAdminPanel();

    Livewire::test(ListPayments::class)
        ->callAction($this->resolveHeldAction($intent), ['outcome' => 'paid', 'click_payment_id' => 'TYPED-1', 'reason' => 'Checked the Click cabinet.'])
        ->assertNotified(__('admin.payments.resolve_held_renewal_click_failed'));

    expect($intent->fresh()->status)->toBe('pending')
        ->and($card->fresh()->current_period_ends_at->equalTo($end))->toBeTrue()
        ->and(AdminAuditLog::query()->where('action', 'payment.renewal_resolved')->count())->toBe(0)
        ->and($this->clickLookups('payment/status_by_mti/12345/'.$intent->public_id))->toBe(1);
});

it('refuses Failed when Click, asked by the stored id, reports the charge paid', function (): void {
    $this->fakeClick(clickAnswer(987654, 1), chargeStatus: 1);
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    [, $intent] = $this->processingRenewal($user);
    $this->travel(49)->hours();
    $this->fakeClick(clickAnswer(987654, 2));

    expect(fn () => $this->resolveHeld($intent, 'failed'))->toThrow(ValidationException::class, __('admin.payments.resolve_held_renewal_click_paid'))
        ->and($intent->fresh()->status)->toBe('pending')
        ->and($this->clickLookups('payment/status/12345/987654'))->toBe(1);
});

it('settles Paid under the id Click returns, not the typed one', function (): void {
    $this->clickReportsCharge(777002, 2);
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->travel(40)->minutes();

    expect(fn () => $this->resolveHeld($intent, 'paid', 'TYPED-2'))->not->toThrow(ValidationException::class)
        ->and($intent->fresh()->status)->toBe('paid')
        ->and($intent->payment()->firstOrFail()->external_transaction_id)->toBe('777002');
});

it('refuses a Click id that already belongs to another payment before settling', function (string $holder): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->clickReportsCharge('DUP-1', 2);
    $other = Payment::query()->create([
        'public_id' => (string) Illuminate\Support\Str::ulid(),
        'user_id' => User::factory()->create()->getKey(),
        'plan_id' => $intent->plan_id,
        'provider_id' => $intent->provider_id,
        'amount_minor' => $intent->amount_minor,
        'currency' => $intent->currency,
        'status' => 'paid',
        'external_transaction_id' => $holder === 'payment' ? 'DUP-1' : 'OTHER-1',
    ]);

    if ($holder === 'transaction') {
        PaymentTransaction::query()->create([
            'payment_id' => $other->getKey(),
            'provider_id' => $intent->provider_id,
            'external_id' => 'DUP-1',
            'type' => 'charge',
            'status' => 'completed',
            'amount_minor' => $intent->amount_minor,
        ]);
    }

    $this->travel(40)->minutes();

    expect(fn () => $this->resolveHeld($intent, 'paid', 'DUP-1'))->toThrow(ValidationException::class, __('admin.payments.resolve_held_renewal_duplicate_id'))
        ->and($intent->fresh()->status)->toBe('pending')
        ->and(PaymentEvent::query()->where('event', PaymentEvent::CARD_CHARGE_UNCONFIRMED)->count())->toBe(0);
})->with(['payment' => ['payment'], 'transaction' => ['transaction']]);

it('audits a resolution attempt that throws, as outcome error', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->clickReportsCharge('TYPED-3', 2);
    $this->travel(40)->minutes();
    $thrown = false;
    DB::listen(function (QueryExecuted $query) use (&$thrown): void {
        if (! $thrown && str_starts_with($query->sql, 'update "payment_intents" set "status"')) {
            $thrown = true;

            throw new RuntimeException('settle interrupted');
        }
    });

    expect(fn () => $this->resolveHeld($intent, 'paid', 'TYPED-3'))->toThrow(RuntimeException::class, 'settle interrupted')
        ->and(AdminAuditLog::query()->where('action', 'payment.renewal_resolved')->get()->map(fn (AdminAuditLog $row) => data_get($row->context, 'outcome'))->all())->toBe(['error']);
});

it('refuses Failed when a settle commits during the action, leaving access and the payment paid', function (): void {
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $this->fakeClick();
    $intent = $this->unsentRenewalIntent($card, $user);
    $end = $card->fresh()->current_period_ends_at;
    $this->fakeClick(byMti: function (Illuminate\Http\Client\Request $request) use ($intent) {
        app(CheckoutService::class)->confirmPaid($intent->fresh(), '777003', ['provider' => 'click_card']);

        return clickAnswer(errorCode: -5014, errorNote: 'Not found')($request);
    });
    $this->travel(40)->minutes();

    expect(fn () => $this->resolveHeld($intent, 'failed'))->toThrow(ValidationException::class, __('admin.payments.resolve_held_renewal_settled'))
        ->and($intent->fresh()->status)->toBe('paid')
        ->and($intent->payment()->firstOrFail()->status->value)->toBe('paid')
        ->and($card->fresh()->current_period_ends_at->greaterThan($end))->toBeTrue()
        ->and(Notification::query()->where('message_key', 'notifications.billing.payment_failed_message')->count())->toBe(0)
        ->and(AdminAuditLog::query()->where('action', 'payment.renewal_resolved')->get()->map(fn (AdminAuditLog $row) => data_get($row->context, 'outcome'))->all())->toBe(['error']);
});

it('never writes failed over a paid payment', function (): void {
    $this->clickReportsCharge(777008, -1);
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $payment = $intent->payment()->firstOrFail();
    Payment::query()->whereKey($payment->getKey())->update(['status' => 'paid']);
    $this->travel(40)->minutes();

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($payment->fresh()->status->value)->toBe('paid')
        ->and(Notification::query()->where('message_key', 'notifications.billing.payment_failed_message')->count())->toBe(0);
});

it('fails a card charge only from pending or expired, under a lock on the intent', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->travel(40)->minutes();

    $statements = array_values(RowLockQueryLog::capture(fn () => $this->resolveHeld($intent, 'failed')));
    $lock = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "payment_intents"') && str_contains($sql, RowLockQueryLog::MARKER));
    $fail = collect($statements)->search(fn (string $sql): bool => str_starts_with($sql, 'update "payment_intents" set "status"'));

    expect($lock)->toBeInt()
        ->and($fail)->toBeInt()
        ->and($lock)->toBeLessThan($fail)
        ->and($statements[$fail])->toContain('"status" in (?, ?)');
});

it('counts a renewal another path failed meanwhile as neither paid nor failed in the reconcile', function (): void {
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $this->fakeClick();
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->fakeClick(clickAnswer(777005, -1), function (Illuminate\Http\Client\Request $request) use ($intent) {
        PaymentIntent::query()->whereKey($intent->getKey())->update(['status' => 'failed']);

        return clickAnswer(777005)($request);
    });
    $this->travel(40)->minutes();

    expect(app(CheckoutService::class)->reconcilePendingCardCharges())->toBe(['paid' => 0, 'failed' => 0, 'pending' => 0]);
});

it('locks the payment before the intent when a renewal settles outside Complete', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->clickReportsCharge('TYPED-4', 2);
    $this->travel(40)->minutes();

    $statements = RowLockQueryLog::capture(fn () => $this->resolveHeld($intent, 'paid', 'TYPED-4'));
    $tables = collect(RowLockQueryLog::locked($statements))
        ->map(fn (string $sql): string => preg_match('/from "([a-z_]+)"/', $sql, $match) === 1 ? $match[1] : $sql)
        ->filter(fn (string $table): bool => in_array($table, ['payments', 'payment_intents'], true))
        ->unique()
        ->values()
        ->all();

    expect($tables)->toBe(['payments', 'payment_intents']);
});

it('sends no held notice while another row still grants paid access', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $this->unsentRenewalIntent($card, $user);
    $this->travel(4)->days();
    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'admin',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(10),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addDays(10),
    ]);

    app(SubscriptionReminderService::class)->sendDueReminders();

    expect(Notification::query()->where('message_key', 'notifications.billing.subscription_renewal_held_message')->count())->toBe(0);
});

it('sends no held notice for a charge Click is still processing', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->travel(4)->days();
    $intent->forceFill(['metadata' => array_merge($intent->fresh()->metadata, [
        'charge_pending' => true,
        'charge_attempted_at' => now()->subHour()->toIso8601String(),
        'click_payment_id' => '987654',
    ])])->save();

    app(SubscriptionReminderService::class)->sendDueReminders();

    expect(Notification::query()->where('message_key', 'notifications.billing.subscription_renewal_held_message')->count())->toBe(0);
});

it('adds a held charge that settles late after the plan bought meanwhile', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->travel(4)->days();
    $bought = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
    ]);
    $this->clickReportsCharge(777004, 2);

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);
    $card->refresh();

    expect($intent->fresh()->status)->toBe('paid')
        ->and($card->current_period_starts_at->equalTo($bought->current_period_ends_at))->toBeTrue()
        ->and($card->current_period_ends_at->equalTo($bought->current_period_ends_at->copy()->addMonths((int) $card->plan->duration_months)))->toBeTrue();
});

it('requires the Click id for Paid only when none is stored, with its own message', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $unsent = $this->unsentRenewalIntent($card, $user);
    $this->travel(40)->minutes();
    $this->openAdminPanel();

    Livewire::test(ListPayments::class)
        ->callAction($this->resolveHeldAction($unsent), ['outcome' => 'paid', 'click_payment_id' => '', 'reason' => 'Checked.'])
        ->assertHasActionErrors(['click_payment_id' => __('admin.payments.resolve_held_renewal_missing_id')]);

    Livewire::test(ListPayments::class)
        ->callAction($this->resolveHeldAction($unsent), ['outcome' => 'failed', 'click_payment_id' => '', 'reason' => 'Checked.'])
        ->assertHasNoActionErrors();

    expect($unsent->fresh()->status)->toBe('failed');
});

it('lets Paid use the stored Click id when the field is left empty', function (): void {
    $this->fakeClick(clickAnswer(987654, 1), chargeStatus: 1);
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    [, $intent] = $this->processingRenewal($user);
    $this->travel(49)->hours();
    $this->fakeClick();
    $this->openAdminPanel();

    Livewire::test(ListPayments::class)
        ->callAction($this->resolveHeldAction($intent), ['outcome' => 'paid', 'click_payment_id' => '', 'reason' => 'Checked.'])
        ->assertHasNoActionErrors();

    expect($intent->fresh()->status)->toBe('paid')
        ->and($intent->payment()->firstOrFail()->external_transaction_id)->toBe('987654');
});

it('refuses Paid with no Click id from anywhere under the id field', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->travel(40)->minutes();

    try {
        $this->resolveHeld($intent, 'paid');
        $errors = [];
    } catch (ValidationException $exception) {
        $errors = $exception->errors();
    }

    expect($errors)->toBe(['click_payment_id' => [__('admin.payments.resolve_held_renewal_missing_id')]])
        ->and($intent->fresh()->status)->toBe('pending');
});

it('names the modal fields with nouns in validation errors', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->travel(40)->minutes();
    $this->openAdminPanel();

    Livewire::test(ListPayments::class)
        ->callAction($this->resolveHeldAction($intent), ['outcome' => null, 'reason' => ''])
        ->assertHasActionErrors([
            'outcome' => __('validation.required', ['attribute' => __('admin.payments.resolve_held_renewal_outcome_attribute')]),
            'reason' => __('validation.required', ['attribute' => __('admin.payments.resolve_held_renewal_reason_attribute')]),
        ]);
});

it('drops the past charge date in the sidebar and names a held renewal', function (bool $held): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));

    if ($held) {
        $this->unsentRenewalIntent($card, $user);
    }

    $this->travel(1)->day();

    $this->actingAs($user->fresh())->get('/en/dashboard')->assertOk()
        ->assertDontSee(e(__('billing.subscription.renews_on', ['date' => $card->current_period_ends_at->format('d.m.Y')], 'en')), false)
        ->assertSee(e(__($held ? 'billing.statuses.payment_unconfirmed' : 'billing.statuses.past_due', [], 'en')), false)
        ->assertSee(e(__($held ? 'billing.subscription.payment_unconfirmed' : 'billing.subscription.past_due', [], 'en')), false);
})->with(['held renewal' => [true], 'failed charge' => [false]]);

it('does not offer a stale charge that is no longer pending or a purchase with no noted attempt', function (array $change): void {
    $this->fakeClick(clickAnswer(987654, 1), chargeStatus: 1);
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    [, $intent] = $this->processingRenewal($user);
    $this->travel(49)->hours();
    $intent->forceFill(['status' => $change['status'] ?? $intent->status, 'metadata' => array_merge($intent->fresh()->metadata, $change['metadata'] ?? [])])->save();
    $this->openAdminPanel();

    Livewire::test(ListPayments::class)->assertActionHidden($this->resolveHeldAction($intent));
})->with([
    'failed with charge_pending left set' => [['status' => 'failed']],
    'purchase without a noted attempt' => [['metadata' => ['renewal_origin' => false, 'charge_attempted_at' => null]]],
]);

it('does not count the payment\'s own transaction as a duplicate Click id', function (): void {
    $this->fakeClick(clickAnswer(987654, 1), chargeStatus: 1);
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    [, $intent] = $this->processingRenewal($user);
    PaymentTransaction::query()->create([
        'payment_id' => $intent->payment->getKey(),
        'provider_id' => $intent->provider_id,
        'external_id' => '987654',
        'type' => 'charge',
        'status' => 'pending',
        'amount_minor' => $intent->amount_minor,
    ]);
    $this->travel(49)->hours();
    $this->fakeClick();

    expect(fn () => $this->resolveHeld($intent, 'paid'))->not->toThrow(ValidationException::class)
        ->and($intent->fresh()->status)->toBe('paid');
});

it('stacks a renewal on its own end while the row still runs, beside another paid row', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $end = $card->fresh()->current_period_ends_at;
    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now(),
        'ends_at' => now()->addDays(10),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addDays(10),
    ]);
    $this->clickReportsCharge(777006, 2);
    $this->travel(40)->minutes();

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('paid')
        ->and($card->fresh()->current_period_ends_at->equalTo($end->copy()->addMonths((int) $card->plan->duration_months)))->toBeTrue();
});

it('starts a late renewal now when only its own row is still in retry grace', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->travel(1)->day();
    $this->clickReportsCharge(777007, 2);

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('paid')
        ->and($card->fresh()->current_period_ends_at->equalTo(now()->addMonths((int) $card->plan->duration_months)))->toBeTrue();
});

it('refuses either outcome while Click reports the charge still processing', function (string $outcome): void {
    $this->fakeClick(clickAnswer(987654, 1), chargeStatus: 1);
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    [, $intent] = $this->processingRenewal($user);
    $this->travel(49)->hours();

    expect(fn () => $this->resolveHeld($intent, $outcome, 'TYPED-5'))->toThrow(ValidationException::class, __('admin.payments.resolve_held_renewal_click_processing'))
        ->and($intent->fresh()->status)->toBe('pending')
        ->and((bool) data_get($intent->fresh()->metadata, 'charge_pending'))->toBeTrue();
})->with(['paid' => ['paid'], 'failed' => ['failed']]);

it('settles Paid on the payment Click lists for this renewal on any lookup day, and on a typed id only when Click ties it', function (array $byDay, int $paymentStatus, ?string $settledUnder, array $refusal, ?string $statusNames = null): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->fakeClick(
        fn (Illuminate\Http\Client\Request $request) => clickAnswer($statusNames ?? Illuminate\Support\Str::afterLast($request->url(), '/'), $paymentStatus)($request),
        fn (Illuminate\Http\Client\Request $request) => match ($answer = $byDay[substr($request->url(), -10)] ?? null) {
            null => clickAnswer(errorCode: -5014, errorNote: 'Not found')($request),
            500 => Http::response([], 500),
            default => clickAnswer($answer)($request),
        },
    );
    $this->travelTo($this->now->copy()->addDays(2)->addMinutes(40));

    try {
        $this->resolveHeld($intent, 'paid', 'TYPED-6');
        $errors = [];
    } catch (ValidationException $exception) {
        $errors = $exception->errors();
    }

    expect($errors)->toBe(array_map(fn (string $key): array => [__($key)], $refusal))
        ->and($intent->fresh()->status)->toBe($settledUnder === null ? 'pending' : 'paid')
        ->and($intent->payment()->firstOrFail()->external_transaction_id)->toBe($settledUnder);
})->with([
    'listed the day after the attempt and paid' => [['2026-07-01' => 'TYPED-6'], 2, 'TYPED-6', []],
    'another payment listed the day after, paid' => [['2026-07-01' => 'OTHER-9'], 2, 'OTHER-9', []],
    'listed but still processing' => [['2026-07-01' => 'TYPED-6'], 1, null, ['outcome' => 'admin.payments.resolve_held_renewal_click_processing']],
    'listed but declined' => [['2026-07-01' => 'TYPED-6'], -1, null, ['outcome' => 'admin.payments.resolve_held_renewal_click_failed']],
    'no answer on the attempt day, the typed id tied the day after' => [['2026-06-30' => 500, '2026-07-01' => 'TYPED-6'], 2, 'TYPED-6', []],
    'no answer on the attempt day, listed the day after, its status naming another payment past 48 h' => [['2026-06-30' => 500, '2026-07-01' => 'TYPED-6'], 2, 'TYPED-6', [], 'OTHER-9'],
    'no answer on the attempt day, another payment the day after' => [['2026-06-30' => 500, '2026-07-01' => 'OTHER-9'], 2, 'OTHER-9', []],
    'unknown to Click on every day' => [[], 2, null, ['click_payment_id' => 'admin.payments.resolve_held_renewal_typed_id_unconfirmed']],
]);

it('looks an unsent renewal up on the day after its attempt too, so Failed is refused and nothing is charged twice', function (): void {
    $this->clickReportsNotFound();
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->fakeClick(clickAnswer(777030, 2), fn (Illuminate\Http\Client\Request $request) => (str_ends_with($request->url(), '/2026-07-01')
        ? clickAnswer(777030)
        : clickAnswer(errorCode: -5014, errorNote: 'Not found'))($request));
    $this->travelTo($this->now->copy()->addDays(2)->addMinutes(40));

    expect(fn () => $this->resolveHeld($intent, 'failed'))->toThrow(ValidationException::class, __('admin.payments.resolve_held_renewal_click_paid'))
        ->and($intent->fresh()->status)->toBe('pending');

    $this->artisan('billing:charge-renewals')->assertExitCode(0);
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('paid')
        ->and($intent->payment()->firstOrFail()->external_transaction_id)->toBe('777030')
        ->and($this->cardCharges())->toBe(0);
});

it('reads an unsent renewal as not found only when every lookup day says so', function (array $byDay, string $status): void {
    $this->clickReportsNotFound();
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->fakeClick(byMti: fn (Illuminate\Http\Client\Request $request) => ($byDay[substr($request->url(), -10)] ?? false)
        ? throw new Illuminate\Http\Client\ConnectionException('timed out')
        : clickAnswer(errorCode: -5014, errorNote: 'Not found')($request));
    $this->travelTo($this->now->copy()->addDays(2)->addMinutes(40));

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe($status);
})->with([
    'not found on all three days' => [[], 'failed'],
    'the attempt day unanswered' => [['2026-06-30' => true], 'pending'],
    'the day after unanswered' => [['2026-07-01' => true], 'pending'],
]);

it('asks the later lookup days past a day Click did not answer, and refuses either outcome within 48 h while a day stays unanswered', function (Closure $silent, string $outcome): void {
    $this->clickReportsNotFound();
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->fakeClick(byMti: fn (Illuminate\Http\Client\Request $request) => str_ends_with($request->url(), '/2026-06-30') ? $silent() : clickAnswer(errorCode: -5014, errorNote: 'Not found')($request));
    $this->travelTo($this->now->copy()->addDay()->addHours(2));

    expect(fn () => $this->resolveHeld($intent, $outcome))->toThrow(ValidationException::class, __('admin.payments.resolve_held_renewal_click_no_answer', ['time' => $this->now->copy()->addHours(48)->format('d.m.Y H:i')]))
        ->and($this->clickLookups('payment/status_by_mti/12345/'.$intent->public_id.'/2026-07-01'))->toBe(1)
        ->and(AdminAuditLog::query()->where('action', 'payment.renewal_resolved')->count())->toBe(0);

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('pending');

    $this->fakeClick(clickAnswer(777050, 2), fn (Illuminate\Http\Client\Request $request) => str_ends_with($request->url(), '/2026-07-01') ? clickAnswer(777050)($request) : $silent());

    expect(fn () => $this->resolveHeld($intent, 'failed'))->toThrow(ValidationException::class, __('admin.payments.resolve_held_renewal_click_paid'));

    $this->artisan('billing:charge-renewals')->assertExitCode(0);
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('paid')
        ->and($intent->payment()->firstOrFail()->external_transaction_id)->toBe('777050')
        ->and($this->cardCharges())->toBe(0);
})->with([
    'an HTTP 500' => [fn () => Http::response([], 500)],
    'a timeout' => [fn () => throw new Illuminate\Http\Client\ConnectionException('timed out')],
])->with(['paid' => ['paid'], 'failed' => ['failed']]);

it('lets the operator decide past 48 h while a lookup day stays unanswered, warns naming that day and audits every day asked', function (Closure $silent, int $silentCode): void {
    $this->clickReportsNotFound();
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->fakeClick(byMti: fn (Illuminate\Http\Client\Request $request) => str_ends_with($request->url(), '/2026-06-30') ? $silent() : clickAnswer(errorCode: -5014, errorNote: 'Not found')($request));
    $this->travelTo($this->now->copy()->addDays(2)->addMinutes(40));
    $this->openAdminPanel();

    Livewire::test(ListPayments::class)
        ->callAction($this->resolveHeldAction($intent), ['outcome' => 'failed', 'reason' => 'Checked the Click cabinet.'])
        ->assertHasNoActionErrors()
        ->assertNotified(__('admin.payments.resolve_held_renewal_unanswered_days', ['days' => '30.06.2026']));

    $audit = AdminAuditLog::query()->where('action', 'payment.renewal_resolved')->sole();

    expect($intent->fresh()->status)->toBe('failed')
        ->and(data_get($audit->context, 'outcome'))->toBe('failed')
        ->and(data_get($audit->context, 'click_lookup_days'))->toBe([
            ['day' => '2026-06-30', 'state' => 'pending', 'error_code' => $silentCode],
            ['day' => '2026-07-01', 'state' => 'not_found', 'error_code' => -5014],
            ['day' => '2026-07-02', 'state' => 'not_found', 'error_code' => -5014],
        ]);
})->with([
    'an HTTP 500' => [fn () => Http::response([], 500), 0],
    'a timeout' => [fn () => throw new Illuminate\Http\Client\ConnectionException('timed out'), -1000],
]);

it('settles an unsent renewal Click knows only by merchant-trans-id once the payment id reports paid', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->clickReportsCharge('777013', 2);
    $this->travel(40)->minutes();

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('paid')
        ->and($intent->payment()->firstOrFail()->external_transaction_id)->toBe('777013');
});

it('holds a renewal Click lists by merchant-trans-id while its payment status gives no answer', function (Closure $byId, bool $codeLogged, string $outcome): void {
    $this->clickReportsNotFound();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $this->fakeClick();
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->fakeClick($byId, clickAnswer(777020));
    $this->travel(40)->minutes();
    $refused = __('admin.payments.resolve_held_renewal_click_unanswered');

    expect(fn () => $this->resolveHeld($intent, $outcome, 'TYPED-9'))->toThrow(ValidationException::class, $refused)
        ->and((string) data_get($intent->fresh()->metadata, 'click_payment_id'))->toBe('777020');

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);
    $this->artisan('billing:charge-renewals')->assertExitCode(0);
    $this->travel(5)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect(fn () => $this->resolveHeld($intent, $outcome, 'TYPED-9'))->toThrow(ValidationException::class, $refused)
        ->and($intent->fresh()->status)->toBe('pending')
        ->and($this->cardCharges())->toBe(0)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::CARD_CHARGE_NOT_FOUND)->count())->toBe(0)
        ->and(AdminAuditLog::query()->where('action', 'payment.renewal_resolved')->count())->toBe(0)
        ->and($this->clickLookups('payment/status_by_mti/'))->toBe(1)
        ->and((bool) data_get($intent->fresh()->metadata, 'status_unknown_logged'))->toBe($codeLogged);

    $this->clickReportsCharge('777020', 2);
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('paid')
        ->and($intent->payment()->firstOrFail()->external_transaction_id)->toBe('777020');
})->with([
    'a timeout' => [fn () => throw new Illuminate\Http\Client\ConnectionException('timed out'), true],
    'an error code' => [clickAnswer(errorCode: -16, errorNote: 'Unknown'), true],
    'an error code beside the asked id and a status' => [clickAnswer(777020, 2, errorCode: -1, errorNote: 'Error'), true],
    'an HTTP 500' => [fn () => Http::response([], 500), false],
    'another payment id' => [clickAnswer(777099, 2), false],
])->with(['paid' => ['paid'], 'failed' => ['failed']]);

it('never follows a merchant-trans-id answer that carries an error code, even beside a payment id', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->fakeClick(clickAnswer(777040, 2), fn () => Http::response(['error_code' => -1, 'error_note' => 'Error', 'payment_id' => 777040, 'merchant_trans_id' => $intent->public_id]));
    $this->travel(40)->minutes();

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('pending')
        ->and(data_get($intent->fresh()->metadata, 'click_payment_id'))->toBeNull()
        ->and($this->clickLookups('payment/status/12345/777040'))->toBe(0);
});

it('accepts Paid on an id Click names beside an error code only once its payment status answers paid, at any age', function (Closure $byId, string $outcome, ?string $refusal, string $status): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->fakeClick($byId, clickAnswer(777040, errorCode: -1, errorNote: 'Error'));
    $this->travel(49)->hours();

    try {
        $this->resolveHeld($intent, $outcome);
        $errors = [];
    } catch (ValidationException $exception) {
        $errors = $exception->errors();
    }

    expect($errors)->toBe($refusal === null ? [] : ['outcome' => [__($refusal)]])
        ->and($intent->fresh()->status)->toBe($status)
        ->and($this->clickLookups('payment/status/12345/777040'))->toBe(1)
        ->and(data_get($intent->fresh()->metadata, 'click_payment_id'))->toBeNull()
        ->and($intent->payment()->firstOrFail()->external_transaction_id)->toBe($status === 'paid' ? '777040' : null);
})->with([
    'paid by its id, Paid' => [clickAnswer(777040, 2), 'paid', null, 'paid'],
    'paid by its id, Failed' => [clickAnswer(777040, 2), 'failed', 'admin.payments.resolve_held_renewal_click_paid', 'pending'],
    'an HTTP 500 by its id, Paid' => [fn () => Http::response([], 500), 'paid', 'admin.payments.resolve_held_renewal_click_unconfirmed_paid', 'pending'],
    'another id by its id, Paid' => [clickAnswer(777099, 2), 'paid', 'admin.payments.resolve_held_renewal_click_unconfirmed_paid', 'pending'],
    'an HTTP 500 by its id, Failed' => [fn () => Http::response([], 500), 'failed', null, 'failed'],
]);

it('prefers a later day naming an id beside an error code over an earlier unlisted error, so Failed is refused and nothing is charged twice', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->fakeClick(clickAnswer(777060, 2), fn (Illuminate\Http\Client\Request $request) => (str_ends_with($request->url(), '/2026-07-01')
        ? clickAnswer(777060, errorCode: -5, errorNote: 'Error')
        : clickAnswer(errorCode: -16, errorNote: 'Unknown'))($request));
    $this->travel(49)->hours();

    expect(fn () => $this->resolveHeld($intent, 'failed'))->toThrow(ValidationException::class, __('admin.payments.resolve_held_renewal_click_paid'))
        ->and($intent->fresh()->status)->toBe('pending');

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($this->cardCharges())->toBe(0);
});

it('asks payment/status for an id Click names beside an error code past 48 h even when another lookup day stays unanswered', function (string $outcome, ?string $refusal, string $status): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->fakeClick(clickAnswer(777060, 2), fn (Illuminate\Http\Client\Request $request) => match (substr($request->url(), -10)) {
        '2026-06-30' => Http::response([], 500),
        '2026-07-01' => clickAnswer(777060, errorCode: -5, errorNote: 'Error')($request),
        default => clickAnswer(errorCode: -5014, errorNote: 'Not found')($request),
    });
    $this->travel(49)->hours();

    try {
        $this->resolveHeld($intent, $outcome);
        $errors = [];
    } catch (ValidationException $exception) {
        $errors = $exception->errors();
    }

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($errors)->toBe($refusal === null ? [] : ['outcome' => [__($refusal)]])
        ->and($intent->fresh()->status)->toBe($status)
        ->and($this->clickLookups('payment/status/12345/777060'))->toBe(1)
        ->and($intent->payment()->firstOrFail()->external_transaction_id)->toBe($status === 'paid' ? '777060' : null)
        ->and($this->cardCharges())->toBe(0);
})->with([
    'Failed' => ['failed', 'admin.payments.resolve_held_renewal_click_paid', 'pending'],
    'Paid' => ['paid', null, 'paid'],
]);

it('refuses Paid on a renewal another path already settled and audits it as an error', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->fakeClick(clickAnswer('777014', 2), function (Illuminate\Http\Client\Request $request) use ($intent) {
        app(CheckoutService::class)->confirmPaid($intent->fresh(), '777014', ['provider' => 'click_card']);

        return clickAnswer('777014')($request);
    });
    $this->travel(40)->minutes();

    expect(fn () => $this->resolveHeld($intent, 'paid'))->toThrow(ValidationException::class, __('admin.payments.resolve_held_renewal_settled'))
        ->and($intent->fresh()->status)->toBe('paid')
        ->and(AdminAuditLog::query()->where('action', 'payment.renewal_resolved')->get()->map(fn (AdminAuditLog $row) => data_get($row->context, 'outcome'))->all())->toBe(['error']);
});

it('refuses a typed Click id that a Click checkout payment already carries', function (): void {
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $this->fakeClick();
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->clickReportsCharge('CHECKOUT-1', 2);
    Payment::query()->create([
        'public_id' => (string) Illuminate\Support\Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $intent->plan_id,
        'provider_id' => app(CheckoutService::class)->resolveProviderRow('click')->getKey(),
        'amount_minor' => $intent->amount_minor,
        'currency' => $intent->currency,
        'status' => 'paid',
        'external_transaction_id' => 'CHECKOUT-1',
    ]);
    $this->travel(40)->minutes();

    expect(fn () => $this->resolveHeld($intent, 'paid', 'CHECKOUT-1'))->toThrow(ValidationException::class, __('admin.payments.resolve_held_renewal_duplicate_id'))
        ->and($intent->fresh()->status)->toBe('pending');
});

it('refuses Paid when another path failed the renewal during the Click lookup', function (): void {
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $this->fakeClick();
    $intent = $this->unsentRenewalIntent($card, $user);
    $end = $card->fresh()->current_period_ends_at;
    $this->fakeClick(clickAnswer('TYPED-7', 2), function (Illuminate\Http\Client\Request $request) use ($intent) {
        PaymentIntent::query()->whereKey($intent->getKey())->update(['status' => 'failed']);

        return clickAnswer('TYPED-7')($request);
    });
    $this->travel(40)->minutes();

    expect(fn () => $this->resolveHeld($intent, 'paid', 'TYPED-7'))->toThrow(ValidationException::class, __('admin.payments.resolve_held_renewal_settled'))
        ->and($intent->fresh()->status)->toBe('failed')
        ->and($card->fresh()->current_period_ends_at->equalTo($end))->toBeTrue()
        ->and(AdminAuditLog::query()->where('action', 'payment.renewal_resolved')->get()->map(fn (AdminAuditLog $row) => data_get($row->context, 'outcome'))->all())->toBe(['error']);
});

it('keeps the resolve modal open with the typed values when Click contradicts the outcome', function (): void {
    $this->clickReportsCharge(777009, -1);
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->travel(40)->minutes();
    $this->openAdminPanel();

    Livewire::test(ListPayments::class)
        ->mountAction($this->resolveHeldAction($intent))
        ->fillForm(['outcome' => 'paid', 'click_payment_id' => 'TYPED-8', 'reason' => 'Checked the Click cabinet.'])
        ->callMountedAction()
        ->assertNotified(__('admin.payments.resolve_held_renewal_click_failed'))
        ->assertActionHalted($this->resolveHeldAction($intent))
        ->assertSchemaStateSet(['click_payment_id' => 'TYPED-8', 'reason' => 'Checked the Click cabinet.'], 'mountedActionSchema0');
});

it('starts a held charge that settles late now when the other row grants only through retry grace or renews with the provider', function (array $other): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->travel(4)->days();
    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'current_period_starts_at' => now()->subMonth(),
        ...array_map(fn ($value) => $value === 'card' ? $card->payment_method_id : $value, $other),
    ]);
    $this->clickReportsCharge(777010, 2);

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('paid')
        ->and($card->fresh()->current_period_ends_at->equalTo(now()->addMonths((int) $card->plan->duration_months)))->toBeTrue();
})->with([
    'card row in retry grace' => [['ends_at' => Carbon::parse('2026-07-03 10:00:00'), 'current_period_ends_at' => Carbon::parse('2026-07-03 10:00:00'), 'auto_renew' => true, 'auto_renew_failures' => 1, 'payment_method_id' => 'card', 'renewal_amount_minor' => 1]],
    'provider renewing row' => [['ends_at' => Carbon::parse('2026-07-20 10:00:00'), 'current_period_ends_at' => Carbon::parse('2026-07-20 10:00:00'), 'auto_renew' => true, 'provider_subscription_id' => 'lemon-1']],
]);

it('reads the covering row and its chain under a lock when a late charge stacks', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->travel(4)->days();
    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
    ]);
    $this->clickReportsCharge(777011, 2);

    $statements = RowLockQueryLog::capture(fn () => $this->artisan('billing:reconcile-card-charges')->assertExitCode(0));

    expect($intent->fresh()->status)->toBe('paid')
        ->and(collect(RowLockQueryLog::locked($statements))->contains(fn (string $sql): bool => str_contains($sql, 'from "subscriptions"')
            && str_contains($sql, '"user_id" = ?')
            && str_contains($sql, '"provider_subscription_id"')
            && ! str_contains($sql, 'limit 1')))->toBeTrue();
});

it('reminds a user whose renewal is held that the plan ends, as it will not renew by itself', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $this->unsentRenewalIntent($card, $user);
    $this->travel(1)->day();
    app(CheckoutService::class)->chargeWithToken($user->fresh(), 'plus', PaymentMethod::query()->findOrFail($card->payment_method_id), null, true, null, 'checkout_checkbox');
    $end = $card->fresh()->current_period_ends_at;

    expect($end->greaterThan(now()->addDays(20)))->toBeTrue();

    $this->travelTo($end->copy()->subDays(3)->setTime(9, 0));
    app(SubscriptionReminderService::class)->sendDueReminders();

    expect(Notification::query()->where('params->subscription_id', $card->getKey())->where('message_key', 'not like', '%held%')->count())->toBe(1);
});

it('shows a row with an earlier open renewal as ending with Renew, as the same day\'s notice says, after the user paid again', function (string $locale): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => $locale]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $this->travel(1)->day();
    app(CheckoutService::class)->chargeWithToken($user->fresh(), 'plus', PaymentMethod::query()->findOrFail($card->payment_method_id), null, true, null, 'checkout_checkbox');
    $end = $card->fresh()->current_period_ends_at;
    $reminders = app(SubscriptionReminderService::class);
    $sidebar = function () use ($user, $locale): string {
        $html = $this->actingAs($user->fresh())->get('/'.$locale.'/dashboard')->assertOk()->getContent();
        $start = (int) strpos($html, 'data-sidebar-subscription');

        return substr($html, $start, (int) strpos($html, '</aside>', $start) - $start);
    };
    $saysRenew = function (string $html) use ($locale): void {
        expect($html)->toContain('href="'.App\Support\Localization::path('/pricing', $locale).'"')
            ->toContain(e(__('billing.renew_subscription', [], $locale)))
            ->not->toContain(e(__('billing.view_payments', [], $locale)))
            ->not->toContain(e(__('billing.subscription.payment_unconfirmed', [], $locale)))
            ->not->toContain(e(__('billing.subscription.past_due', [], $locale)))
            ->not->toContain(e(__('billing.fix_payment', [], $locale)));
    };

    foreach ([1, 0] as $daysLeft) {
        $this->travelTo($end->copy()->subDays($daysLeft)->startOfDay()->setTime(9, 0));
        $reminders->sendDueReminders();
        $notice = Notification::query()->where('params->subscription_id', $card->getKey())->latest('id')->firstOrFail();

        expect($notice->created_at->isSameDay(now()))->toBeTrue()
            ->and($notice->message_key)->not->toContain('held');

        $this->travelTo(now()->setTime(min(12, max(0, $end->hour - 1)), 0));
        $saysRenew($sidebar());
    }

    $graceDays = max(0, (int) config('edugames.payments.click.recurring_max_failures') - 1);

    expect($intent->fresh()->status)->toBe('pending')
        ->and($reminders->currentRenewalIntent($card->fresh()))->toBeNull()
        ->and($reminders->renewsLocally($card->fresh()))->toBeFalse()
        ->and($graceDays)->toBeGreaterThanOrEqual(2);

    foreach (range(1, $graceDays) as $day) {
        $this->travelTo($end->copy()->addDays($day)->subHour());
        $saysRenew($sidebar());
    }

    $this->travelTo($end->copy()->addDays(3));

    expect(Subscription::query()->whereKey($card->getKey())->grantingAt(now())->exists())->toBeFalse()
        ->and(app(CheckoutService::class)->isHeldRenewal($intent->fresh()))->toBeTrue()
        ->and($reminders->heldRenewalIntent($card->fresh()))->toBeNull();
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('shows a lapsed row that no charge will renew as ending, with Renew to pricing, in its retry grace', function (string $locale): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => $locale]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    PaymentMethod::query()->whereKey($card->payment_method_id)->update(['status' => PaymentMethod::STATUS_FAILED]);
    $this->travel(1)->day();

    expect(Subscription::query()->whereKey($card->getKey())->grantingAt(now())->exists())->toBeTrue();

    $this->actingAs($user->fresh())->get('/'.$locale.'/dashboard')->assertOk()
        ->assertSee('href="'.App\Support\Localization::path('/pricing', $locale).'"', false)
        ->assertSee(e(__('billing.renew_subscription', [], $locale)), false)
        ->assertDontSee(e(__('billing.subscription.past_due', [], $locale)), false)
        ->assertDontSee(e(__('billing.subscription.payment_unconfirmed', [], $locale)), false)
        ->assertDontSee(e(__('billing.fix_payment', [], $locale)), false)
        ->assertDontSee(e(__('billing.active_until', ['date' => $card->current_period_ends_at->format('d.m.Y')], $locale)), false);
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('keeps the auto-renew line out of the sidebar and offers Renew only once auto-renew is off', function (bool $autoRenew, string $locale): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => $locale]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $card->forceFill(['auto_renew' => $autoRenew])->save();
    $html = $this->actingAs($user->fresh())->get('/'.$locale.'/dashboard')->assertOk()->getContent();
    $start = (int) strpos($html, 'data-sidebar-subscription');
    $sidebar = substr($html, $start, (int) strpos($html, '</aside>', $start) - $start);

    expect($sidebar)->not->toContain(e(__('billing.cards.auto_renew_active', [], $locale)))
        ->and(str_contains($sidebar, e(__('billing.renew_subscription', [], $locale))))->toBe(! $autoRenew);
})->with(['on' => [true], 'off' => [false]])->with(['en', 'uz', 'ru', 'de', 'es']);

it('names a charge in flight as held only once the row is past its end, so a row that stopped renewing keeps Renew before it', function (): void {
    $this->fakeClick(clickAnswer(987654, 1), chargeStatus: 1);
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    [$card, $intent] = $this->processingRenewal($user);
    PaymentMethod::query()->whereKey($card->payment_method_id)->update(['status' => PaymentMethod::STATUS_FAILED]);
    $this->travel(1)->hour();
    $html = $this->actingAs($user->fresh())->get('/en/dashboard')->assertOk()->getContent();
    $start = (int) strpos($html, 'data-sidebar-subscription');
    $sidebar = substr($html, $start, (int) strpos($html, '</aside>', $start) - $start);

    expect(app(SubscriptionReminderService::class)->currentRenewalIntent($card->fresh())?->getKey())->toBe($intent->getKey())
        ->and($sidebar)->toContain('href="'.App\Support\Localization::path('/pricing', 'en').'"')
        ->toContain(e(__('billing.renew_subscription', [], 'en')))
        ->not->toContain(e(__('billing.view_payments', [], 'en')));
});

it('keeps sending held notices after one fails, and skips intents past the age cap', function (): void {
    $this->fakeClick();
    $first = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $second = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $this->unsentRenewalIntent($this->cardRow($first, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6)), $first);
    $this->unsentRenewalIntent($this->cardRow($second, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6)), $second);
    $old = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $oldCard = $this->cardRow($old, $this->now->copy()->subMonths(2), $this->now->copy()->subDays(31));
    $oldIntent = $this->unsentRenewalIntent($oldCard, $old);
    PaymentIntent::query()->whereKey($oldIntent->getKey())->update(['created_at' => $this->now->copy()->subDays(27)]);
    $this->travel(4)->days();
    $calls = 0;
    Notification::creating(function () use (&$calls): void {
        if ($calls++ === 0) {
            throw new RuntimeException('notice store unavailable');
        }
    });

    expect(fn () => app(SubscriptionReminderService::class)->sendDueReminders())->not->toThrow(RuntimeException::class)
        ->and(Notification::query()->where('message_key', 'notifications.billing.subscription_renewal_held_message')->pluck('params')->map(fn ($params) => (int) data_get($params, 'subscription_id'))->all())
        ->toBe([(int) Subscription::query()->where('user_id', $second->getKey())->value('id')]);
});

it('stops asking Click about an unsent renewal after its attempt cap and keeps the alert', function (int $attempts, int $lookups, int $after): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $intent->forceFill(['metadata' => array_merge($intent->fresh()->metadata, ['reconcile_attempts' => $attempts])])->save();
    $this->travel(40)->minutes();

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($this->clickLookups('payment/status_by_mti/'))->toBe($lookups)
        ->and((int) data_get($intent->fresh()->metadata, 'reconcile_attempts'))->toBe($after)
        ->and(app(BillingInvariantMonitor::class)->snapshot()['renewal_intents_unsent_unresolved'])->toBe(1);
})->with([
    'below the cap' => [287, 1, 288],
    'at the cap' => [288, 0, 288],
]);

it('counts unsent card renewals after 30 minutes and only on the card rail', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $other = $intent->replicate(['public_id']);
    $other->forceFill(['public_id' => (string) Illuminate\Support\Str::ulid(), 'provider_id' => app(CheckoutService::class)->resolveProviderRow('click')->getKey()])->save();
    $this->travel(40)->minutes();

    expect(app(BillingInvariantMonitor::class)->snapshot()['renewal_intents_unsent_unresolved'])->toBe(1);
});

it('shows a processing renewal charge as still being checked in the sidebar', function (): void {
    $this->fakeClick(clickAnswer(987654, 1), chargeStatus: 1);
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    [$card] = $this->processingRenewal($user);
    $this->travelTo($card->current_period_ends_at->copy()->addDay());

    $this->actingAs($user->fresh())->get('/en/dashboard')->assertOk()
        ->assertSee(e(__('billing.statuses.payment_unconfirmed', [], 'en')), false)
        ->assertSee(e(__('billing.subscription.payment_unconfirmed', [], 'en')), false)
        ->assertDontSee(e(__('billing.subscription.past_due', [], 'en')), false);
});

it('points a held card at the payment history, where the charge reads as being checked', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $this->unsentRenewalIntent($card, $user);
    $this->travel(1)->day();

    $this->actingAs($user->fresh())->get('/en/dashboard')->assertOk()
        ->assertSee('href="'.App\Support\Localization::path('/payments', 'en').'"', false)
        ->assertSee(e(__('billing.view_payments', [], 'en')), false)
        ->assertDontSee('href="'.App\Support\Localization::path('/payments', 'en').'#auto"', false)
        ->assertDontSee(e(__('billing.fix_payment', [], 'en')), false);

    $this->get('/en/payments')->assertOk()
        ->assertSee(e(__('billing.statuses.being_checked', [], 'en')), false)
        ->assertDontSee('>'.e(__('billing.statuses.expired', [], 'en')).'<', false);
});

it('hides an ordinary unpaid checkout from the payment history', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(6));
    $intent = $this->unsentRenewalIntent($card, $user);
    $intent->forceFill(['metadata' => array_merge($intent->fresh()->metadata, ['renewal_origin' => false]), 'expires_at' => now()->subMinute()])->save();

    expect($intent->fresh('payment')->payment)->not->toBeNull();

    $this->actingAs($user->fresh())->get('/en/payments')->assertOk()
        ->assertDontSee($intent->fresh('payment')->payment->displayReference())
        ->assertDontSee('>'.e(__('billing.statuses.expired', [], 'en')).'<', false)
        ->assertDontSee(e(__('billing.statuses.being_checked', [], 'en')), false)
        ->assertSee(e(__('billing.history_empty_title', [], 'en')), false);
});

it('sends no renew-now reminder while this period\'s charge is still in flight', function (string $state): void {
    $this->fakeClick(clickAnswer(987654, 1), chargeStatus: 1);
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $card = $this->cardRow($user, $this->now->copy()->subDays(29), Carbon::parse('2026-07-01 16:00:00'));
    $this->travelTo(Carbon::parse('2026-07-01 08:00:00'));

    if ($state === 'processing') {
        $this->artisan('billing:charge-renewals')->assertExitCode(0);
    } else {
        $this->unsentRenewalIntent($card, $user);
    }

    expect(PaymentIntent::query()->unresolvedRenewal()->where('user_id', $user->getKey())->count())->toBe(1);

    $this->travelTo(Carbon::parse('2026-07-01 09:00:00'));
    app(SubscriptionReminderService::class)->sendDueReminders();

    expect(Notification::query()->where('params->subscription_id', $card->getKey())->count())->toBe(0);
})->with(['processing' => ['processing'], 'unsent' => ['unsent']]);

it('shows no ending-soon Renew in the sidebar while the row renews by itself, this period\'s charge in flight included', function (string $state, string $endsAt, string $viewAt): void {
    $this->fakeClick(clickAnswer(987654, 1), chargeStatus: 1);
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $card = $this->cardRow($user, Carbon::parse($endsAt)->subMonth(), Carbon::parse($endsAt));
    $this->travelTo(Carbon::parse($viewAt)->setTime(8, 0));

    match ($state) {
        'processing' => $this->artisan('billing:charge-renewals')->assertExitCode(0),
        'unsent' => $this->unsentRenewalIntent($card, $user),
        'auto-renew off' => $card->forceFill(['auto_renew' => false])->save(),
    };

    $this->travelTo(Carbon::parse($viewAt));
    $sidebar = function () use ($user): string {
        $html = $this->actingAs($user->fresh())->get('/en/dashboard')->assertOk()->getContent();
        $start = (int) strpos($html, 'data-sidebar-subscription');

        return substr($html, $start, (int) strpos($html, '</aside>', $start) - $start);
    };
    $card->refresh();

    expect(PaymentIntent::query()->unresolvedRenewal()->where('user_id', $user->getKey())->count())->toBe($state === 'auto-renew off' ? 0 : 1)
        ->and(str_contains($sidebar(), e(__('billing.renew_subscription', [], 'en'))))->toBe($state === 'auto-renew off')
        ->and(str_contains($sidebar(), 'bg-warning-700'))->toBe($state === 'auto-renew off');

    if ($state !== 'auto-renew off') {
        $this->travelTo($card->current_period_ends_at->copy()->addHour());

        expect($sidebar())->toContain(e(__('billing.subscription.payment_unconfirmed', [], 'en')))
            ->toContain(e(__('billing.view_payments', [], 'en')));
    }
})->with(['processing', 'unsent', 'auto-renew off'])->with([
    'day 0, 16:00 end, at 12:00' => ['2026-07-01 16:00:00', '2026-07-01 12:00:00'],
    'day 1, 07:00 end, at 18:00' => ['2026-07-01 07:00:00', '2026-06-30 18:00:00'],
]);

it('keeps a lapsed card row due only when a row of the same account is queued exactly at its end', function (Closure $queued, bool $due): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subDays(40), $this->now->copy()->subDays(10));
    $attributes = [
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'admin',
        'starts_at' => $card->current_period_ends_at,
        'ends_at' => $this->now->copy()->subHour(),
        'current_period_starts_at' => $card->current_period_ends_at,
        'current_period_ends_at' => $this->now->copy()->subHour(),
    ];
    $override = $queued($card);

    if ($override !== null) {
        Subscription::query()->create(array_merge($attributes, $override));
    }

    expect(app(CheckoutService::class)->subscriptionsDueForRenewal()->modelKeys())->toBe($due ? [$card->getKey()] : []);

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($this->cardCharges())->toBe($due ? 1 : 0);
})->with([
    'queued at the end' => [fn () => [], true],
    'nothing queued' => [fn () => null, false],
    'queued a second after the end' => [fn (Subscription $card) => ['current_period_starts_at' => $card->current_period_ends_at->copy()->addSecond()], false],
    'queued for another account' => [fn () => ['user_id' => User::factory()->create()->getKey()], false],
    'queued team seat' => [fn () => ['organization_subscription_id' => OrganizationTestSupport::licence(OrganizationTestSupport::organization())->getKey()], false],
    'queued row that grants nothing' => [fn () => ['status' => 'cancelled'], false],
]);
