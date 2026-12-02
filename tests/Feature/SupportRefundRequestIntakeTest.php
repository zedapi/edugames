<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Billing\RefundRules;
use App\Services\Billing\Refunds\RefundEligibility;
use App\Services\Billing\SupportRefundRequestService;
use App\Services\Support\SupportTicketService;
use Carbon\CarbonImmutable;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Billing\RefundRequestTestSupport;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    config()->set('broadcasting.default', 'null');
});

it('creates one refund request and one linked refund ticket, and refuses a second request for the same payment', function (): void {
    ['user' => $user, 'payment' => $payment] = RefundRequestTestSupport::scenario();

    $response = $this->actingAs($user)
        ->postJson('/uz/support/refunds', [
            'payment_id' => $payment->public_id,
            'reason' => 'Ikki marta yechildi, qaytarishni soraman.',
        ])
        ->assertCreated();

    $request = RefundRequest::query()->sole();
    $ticket = SupportTicket::query()->sole();

    expect(RefundRequest::query()->count())->toBe(1)
        ->and(SupportTicket::query()->count())->toBe(1)
        ->and((int) $request->payment_id)->toBe((int) $payment->getKey())
        ->and((int) $request->user_id)->toBe((int) $user->getKey())
        ->and($request->status)->toBe(RefundRequest::STATUS_PENDING)
        ->and($request->reason)->toBe('Ikki marta yechildi, qaytarishni soraman.')
        ->and($request->requested_at)->not->toBeNull()
        ->and((int) $request->support_ticket_id)->toBe((int) $ticket->getKey())
        ->and($ticket->category)->toBe(SupportTicket::CATEGORY_REFUND)
        ->and((int) $ticket->user_id)->toBe((int) $user->getKey())
        ->and($response->json('data.id'))->toBe($request->public_id)
        ->and($response->json('data.ticket_id'))->toBe($ticket->public_id);

    $this->actingAs($user)
        ->postJson('/uz/support/refunds', [
            'payment_id' => $payment->public_id,
            'reason' => 'Yana bir bor soraman.',
        ])
        ->assertStatus(422)
        ->assertJsonPath(
            'errors.refund.0.message',
            (string) __('billing.refund_request.errors.'.RefundEligibility::CODE_ALREADY_REQUESTED),
        );

    expect(RefundRequest::query()->count())->toBe(1)
        ->and(SupportTicket::query()->count())->toBe(1);
});

it('refuses an ineligible intake with the reason the eligibility helper reports', function (Closure $build, string $intakeCode, string $eligibilityCode): void {
    /** @var array{0: User, 1: Payment} $fixture */
    $fixture = $build();
    [$user, $payment] = $fixture;

    $requestsBefore = RefundRequest::query()->count();
    $ticketsBefore = SupportTicket::query()->count();

    $this->actingAs($user)
        ->postJson('/uz/support/refunds', [
            'payment_id' => $payment->public_id,
            'reason' => 'Pulni qaytarishni soraman.',
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.refund.0.message', (string) __('billing.refund_request.errors.'.$intakeCode));

    $verdict = app(SupportRefundRequestService::class)->eligibility($user, $payment->fresh());

    expect($verdict->allowed)->toBeFalse()
        ->and($verdict->code)->toBe($eligibilityCode)
        ->and(RefundRequest::query()->count())->toBe($requestsBefore)
        ->and(SupportTicket::query()->count())->toBe($ticketsBefore)
        ->and(RefundRequest::query()->where('payment_id', $payment->getKey())->exists())->toBeFalse();
})->with([
    // Intake must not confirm that another account's payment exists, so it answers the
    // generic refusal while the helper still reports the real reason.
    'a payment that belongs to another account' => [
        function (): array {
            ['payment' => $payment] = RefundRequestTestSupport::scenario();

            return [User::factory()->create(), $payment];
        },
        RefundEligibility::CODE_NOT_PAID,
        RefundEligibility::CODE_NOT_OWNER,
    ],
    'a payment that was never confirmed' => [
        function (): array {
            ['user' => $user, 'payment' => $payment] = RefundRequestTestSupport::scenario(
                status: PaymentStatus::Pending->value,
                paidAt: null,
            );

            return [$user, $payment];
        },
        RefundEligibility::CODE_NOT_PAID,
        RefundEligibility::CODE_NOT_PAID,
    ],
    // ARCH-63: eligibility follows the payment method, so what is refused here is a
    // provider outside the personal checkout rails, not a rail other than Paynet.
    'a payment taken outside the personal checkout rails' => [
        function (): array {
            ['user' => $user, 'payment' => $payment] = RefundRequestTestSupport::scenario(providerCode: 'admin_grant');

            return [$user, $payment];
        },
        RefundEligibility::CODE_UNSUPPORTED_METHOD,
        RefundEligibility::CODE_UNSUPPORTED_METHOD,
    ],
    'an organization licence payment' => [
        function (): array {
            $user = User::factory()->create();
            $licence = OrganizationTestSupport::licence(OrganizationTestSupport::organization($user));
            ['payment' => $payment] = RefundRequestTestSupport::scenario(
                user: $user,
                paymentOverrides: ['organization_subscription_id' => $licence->getKey()],
            );

            return [$user, $payment];
        },
        RefundEligibility::CODE_ORGANIZATION,
        RefundEligibility::CODE_ORGANIZATION,
    ],
    // A fully discounted checkout is confirmed paid at zero while keeping its provider, and
    // approving one strands the request with no transaction the operator can settle.
    'a paid payment with nothing left to return' => [
        function (): array {
            ['user' => $user, 'payment' => $payment] = RefundRequestTestSupport::scenario(
                paymentOverrides: ['amount_minor' => 0],
            );

            return [$user, $payment];
        },
        RefundEligibility::CODE_ZERO_AMOUNT,
        RefundEligibility::CODE_ZERO_AMOUNT,
    ],
    // A legacy row the backfill could not date: the window cannot be checked, so it fails closed.
    'a paid payment with no confirmed payment date' => [
        function (): array {
            ['user' => $user, 'payment' => $payment] = RefundRequestTestSupport::scenario();
            DB::table('payments')->where('id', $payment->getKey())->update(['paid_at' => null]);

            return [$user, $payment->fresh()];
        },
        RefundEligibility::CODE_PAID_AT_MISSING,
        RefundEligibility::CODE_PAID_AT_MISSING,
    ],
    'a payment past the seven-day window' => [
        function (): array {
            ['user' => $user, 'payment' => $payment] = RefundRequestTestSupport::scenario(
                paidAt: now()->subDays(8),
            );

            return [$user, $payment];
        },
        RefundEligibility::CODE_WINDOW_EXPIRED,
        RefundEligibility::CODE_WINDOW_EXPIRED,
    ],
    'an account that already has an open request on another payment' => [
        function (): array {
            ['user' => $user, 'payment' => $open] = RefundRequestTestSupport::scenario();
            RefundRequest::query()->create([
                'payment_id' => $open->getKey(),
                'user_id' => $user->getKey(),
                'status' => RefundRequest::STATUS_PENDING,
                'reason' => 'Birinchi sorov.',
                'requested_at' => now(),
            ]);
            ['payment' => $second] = RefundRequestTestSupport::scenario(user: $user);

            return [$user, $second];
        },
        RefundEligibility::CODE_ALREADY_REQUESTED,
        RefundEligibility::CODE_ALREADY_REQUESTED,
    ],
    'an account that already spent its lifetime refund' => [
        function (): array {
            ['user' => $user] = RefundRequestTestSupport::scenario(
                status: PaymentStatus::Refunded->value,
                paidAt: now()->subMonth(),
            );
            ['payment' => $payment] = RefundRequestTestSupport::scenario(user: $user);

            return [$user, $payment];
        },
        RefundEligibility::CODE_ALLOWANCE_SPENT,
        RefundEligibility::CODE_ALLOWANCE_SPENT,
    ],
]);

/**
 * ARCH-63: refund §1 publishes eligibility "whichever payment method was used", so the
 * intake reads the closed set of personal checkout rails — `CheckoutService::PROVIDERS` —
 * instead of naming one provider. A provider code outside that set has no checkout rail
 * behind it and stays refused, and the refusal names no provider.
 */
it('admits a paid payment on every personal checkout rail and refuses one taken outside them', function (string $providerCode, bool $allowed): void {
    ['user' => $user, 'payment' => $payment] = RefundRequestTestSupport::scenario(providerCode: $providerCode);

    $verdict = app(SupportRefundRequestService::class)->eligibility($user, $payment);

    $response = $this->actingAs($user)->postJson('/uz/support/refunds', [
        'payment_id' => $payment->public_id,
        'reason' => 'Pulni qaytarishni soraman.',
    ]);

    if ($allowed) {
        $response->assertCreated();

        expect($verdict->allowed)->toBeTrue()
            ->and($verdict->code)->toBeNull()
            ->and(RefundRequest::query()->where('payment_id', $payment->getKey())->sole()->status)
            ->toBe(RefundRequest::STATUS_PENDING);

        return;
    }

    $response->assertStatus(422)->assertJsonPath(
        'errors.refund.0.message',
        (string) __('billing.refund_request.errors.'.RefundEligibility::CODE_UNSUPPORTED_METHOD),
    );

    expect($verdict->allowed)->toBeFalse()
        ->and($verdict->code)->toBe(RefundEligibility::CODE_UNSUPPORTED_METHOD)
        ->and(RefundRequest::query()->count())->toBe(0);
})->with([
    'paynet' => ['paynet', true],
    'click' => ['click', true],
    'click_card' => ['click_card', true],
    'lemon_squeezy' => ['lemon_squeezy', true],
    'an administrative grant' => ['admin_grant', false],
    'an organization bank transfer' => ['bank_transfer', false],
    'a legacy imported record' => ['import_payme', false],
    // Absence is not a rail: a payment whose provider row cannot be read fails closed.
    'an unknown provider code' => ['not_a_rail', false],
]);

/**
 * ARCH-67: the renewal cap and the lifetime allowance are separate rules with separate
 * limits, so the buyer who reached the two-per-rolling-12-months cap is not told they
 * spent a one-per-lifetime refund they never had.
 */
it('refuses a capped automatic renewal in its own words, not the lifetime-allowance message', function (): void {
    ['user' => $user] = RefundRequestTestSupport::renewalScenario(
        status: PaymentStatus::Refunded->value,
        paidAt: now()->subMonths(2),
        paymentOverrides: ['refunded_at' => now()->subMonths(2)],
    );
    RefundRequestTestSupport::renewalScenario(
        user: $user,
        status: PaymentStatus::Refunded->value,
        paidAt: now()->subMonth(),
        paymentOverrides: ['refunded_at' => now()->subMonth()],
    );
    ['payment' => $capped] = RefundRequestTestSupport::renewalScenario(user: $user);

    $verdict = app(SupportRefundRequestService::class)->eligibility($user, $capped->fresh());

    $this->actingAs($user)
        ->postJson('/uz/support/refunds', [
            'payment_id' => $capped->public_id,
            'reason' => 'Uchinchi yangilanish uchun pulni qaytaring.',
        ])
        ->assertStatus(422)
        ->assertJsonPath(
            'errors.refund.0.message',
            (string) __('billing.refund_request.errors.'.RefundEligibility::CODE_RENEWAL_ALLOWANCE_SPENT),
        );

    expect(RefundRules::isAutomaticRenewal($capped->fresh()))->toBeTrue()
        ->and($verdict->allowed)->toBeFalse()
        ->and($verdict->code)->toBe(RefundEligibility::CODE_RENEWAL_ALLOWANCE_SPENT)
        ->and($verdict->message())->not->toBe((string) __('billing.refund_request.errors.'.RefundEligibility::CODE_ALLOWANCE_SPENT))
        ->and(RefundRequest::query()->count())->toBe(0);
});

it('closes the seven-day window at the end of the seventh calendar day in Tashkent', function (string $requestedAt, bool $allowed): void {
    $paidAt = CarbonImmutable::parse('2026-03-01 23:30:00', 'Asia/Tashkent');
    $deadline = $paidAt->addDays(7)->endOfDay();

    $this->travelTo(CarbonImmutable::parse($requestedAt, 'Asia/Tashkent'));

    ['user' => $user, 'payment' => $payment] = RefundRequestTestSupport::scenario(paidAt: $paidAt);

    $verdict = app(SupportRefundRequestService::class)->eligibility($user, $payment);

    $response = $this->actingAs($user)->postJson('/uz/support/refunds', [
        'payment_id' => $payment->public_id,
        'reason' => 'Muddat chegarasidagi sorov.',
    ]);

    expect($verdict->deadlineAt?->getTimezone()->getName())->toBe('Asia/Tashkent')
        ->and($verdict->deadlineAt?->equalTo($deadline))->toBeTrue()
        ->and($verdict->allowed)->toBe($allowed);

    if ($allowed) {
        $response->assertCreated();

        expect(RefundRequest::query()->where('payment_id', $payment->getKey())->exists())->toBeTrue();

        return;
    }

    $response->assertStatus(422)->assertJsonPath(
        'errors.refund.0.message',
        (string) __('billing.refund_request.errors.'.RefundEligibility::CODE_WINDOW_EXPIRED),
    );

    expect($verdict->code)->toBe(RefundEligibility::CODE_WINDOW_EXPIRED)
        ->and(RefundRequest::query()->where('payment_id', $payment->getKey())->exists())->toBeFalse();
})->with([
    'the sixth calendar day in Tashkent' => ['2026-03-07 23:59:59', true],
    'the same clock time on the seventh day' => ['2026-03-08 23:30:00', true],
    'the last second of the seventh calendar day' => ['2026-03-08 23:59:59', true],
    'the first instant of the eighth day' => ['2026-03-09 00:00:00', false],
]);

it('keeps the refund category out of the generic support form', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from('/uz/support/new')
        ->post('/uz/support/new', [
            'category' => SupportTicket::CATEGORY_REFUND,
            'subject' => 'Pulni qaytaring',
            'message' => 'Tolovni qaytarishni soraman.',
        ])
        ->assertRedirect('/uz/support/new')
        ->assertSessionHasErrors('category');

    expect(SupportTicket::query()->count())->toBe(0)
        ->and(SupportTicket::categories())->not->toContain(SupportTicket::CATEGORY_REFUND)
        ->and(SupportTicket::allCategories())->toContain(SupportTicket::CATEGORY_REFUND);
});

it('lets the database refuse the second open request for one account, and frees the slot only once the first is rejected', function (): void {
    ['user' => $user, 'payment' => $first] = RefundRequestTestSupport::scenario();
    ['payment' => $second] = RefundRequestTestSupport::scenario(user: $user);
    $service = app(SupportRefundRequestService::class);
    $alreadyRequested = (string) __('billing.refund_request.errors.'.RefundEligibility::CODE_ALREADY_REQUESTED);

    $opened = $service->submit($user, $first->public_id, 'Birinchi sorov.');

    expect(fn () => $service->submit($user, $second->public_id, 'Ikkinchi sorov.'))
        ->toThrow(ValidationException::class, $alreadyRequested)
        // The same refusal with the in-PHP guard out of the way: written straight to the
        // table, so only refund_requests.open_user_id can separate the two.
        ->and(fn () => RefundRequestTestSupport::insertRawRequest($user, $second, RefundRequest::STATUS_PENDING))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(RefundRequest::query()->count())->toBe(1);

    $opened->forceFill(['status' => RefundRequest::STATUS_APPROVED, 'approved_at' => now()])->save();

    expect(fn () => $service->submit($user, $second->public_id, 'Uchinchi sorov.'))
        ->toThrow(ValidationException::class, (string) __('billing.refund_request.errors.'.RefundEligibility::CODE_ALLOWANCE_SPENT))
        ->and(fn () => RefundRequestTestSupport::insertRawRequest($user, $second, RefundRequest::STATUS_PENDING))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(RefundRequest::query()->count())->toBe(1);

    $opened->forceFill([
        'status' => RefundRequest::STATUS_REJECTED,
        'approved_at' => null,
        'rejected_at' => now(),
    ])->save();

    $reopened = $service->submit($user, $second->public_id, 'Rad etilgandan keyingi sorov.');

    expect($reopened->status)->toBe(RefundRequest::STATUS_PENDING)
        ->and((int) $reopened->payment_id)->toBe((int) $second->getKey())
        ->and(RefundRequest::query()->count())->toBe(2)
        ->and(DB::table('refund_requests')->whereNotNull('open_user_id')->count())->toBe(1);
});

it('answers the ordinary refusal when the unique index, not the guard, is what refuses the submission', function (): void {
    ['user' => $user, 'payment' => $first] = RefundRequestTestSupport::scenario();
    ['payment' => $second] = RefundRequestTestSupport::scenario(user: $user);

    // The competing row is inserted in-process, from the `creating` hook, so this pins the
    // UniqueConstraintViolationException-to-refusal mapping and not provider concurrency:
    // two real submissions serialize on different payment rows, and only the index
    // separates them, but that engine-level race is not what runs here.
    $raced = false;
    RefundRequest::creating(function () use (&$raced, $user, $first): void {
        if ($raced) {
            return;
        }

        $raced = true;
        RefundRequestTestSupport::insertRawRequest($user, $first, RefundRequest::STATUS_PENDING);
    });

    $thrown = null;

    try {
        app(SupportRefundRequestService::class)->submit($user, $second->public_id, 'Poyga ichidagi sorov.');
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($raced)->toBeTrue()
        ->and($thrown)->toBeInstanceOf(ValidationException::class)
        ->and($thrown instanceof ValidationException ? $thrown->errors() : [])
        ->toBe(['refund' => [(string) __('billing.refund_request.errors.'.RefundEligibility::CODE_ALREADY_REQUESTED)]])
        ->and(RefundRequest::query()->where('payment_id', $second->getKey())->exists())->toBeFalse()
        ->and(SupportTicket::query()->count())->toBe(0);
});

it('answers a throttled refund submission with a JSON 429 instead of a redirect the browser reads as success', function (): void {
    ['user' => $user, 'payment' => $payment] = RefundRequestTestSupport::scenario();

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->actingAs($user)
            ->postJson('/uz/support/refunds', ['payment_id' => '', 'reason' => 'Notogri sorov.'])
            ->assertStatus(422);
    }

    $response = $this->actingAs($user)->postJson('/uz/support/refunds', [
        'payment_id' => $payment->public_id,
        'reason' => 'Chegaradan keyingi haqiqiy sorov.',
    ]);

    $response->assertStatus(429)->assertJsonStructure(['message', 'errors' => ['subject']]);

    expect($response->headers->get('Location'))->toBeNull()
        ->and($response->headers->get('Content-Type'))->toStartWith('application/json')
        ->and($response->headers->get('Retry-After'))->not->toBeNull()
        ->and(RefundRequest::query()->count())->toBe(0)
        ->and(SupportTicket::query()->count())->toBe(0);
});

it('withdraws the refund request when its support ticket cannot be created, and lets the payer submit again', function (): void {
    ['user' => $user, 'payment' => $payment] = RefundRequestTestSupport::scenario();

    $this->mock(SupportTicketService::class)
        ->shouldReceive('createTicket')
        ->once()
        ->andThrow(new RuntimeException('support desk unavailable'));

    // A request left behind without its ticket holds refund_requests.open_user_id, which
    // is the account's only open slot, and nothing can answer or close it.
    expect(fn () => app(SupportRefundRequestService::class)->submit($user, $payment->public_id, 'Ikki marta yechildi.'))
        ->toThrow(RuntimeException::class)
        ->and(RefundRequest::query()->where('payment_id', $payment->getKey())->exists())->toBeFalse()
        ->and(RefundRequest::query()->where('user_id', $user->getKey())->count())->toBe(0)
        ->and(DB::table('refund_requests')->whereNotNull('open_user_id')->count())->toBe(0)
        ->and(SupportTicket::query()->count())->toBe(0);

    app()->forgetInstance(SupportTicketService::class);

    $reopened = app(SupportRefundRequestService::class)->submit($user, $payment->public_id, 'Qayta soraym.');

    expect($reopened->status)->toBe(RefundRequest::STATUS_PENDING)
        ->and((int) $reopened->payment_id)->toBe((int) $payment->getKey())
        ->and((int) $reopened->support_ticket_id)->toBe((int) SupportTicket::query()->sole()->getKey())
        ->and(RefundRequest::query()->count())->toBe(1);
});

/**
 * QA-08: the lifetime allowance belongs to charges the buyer initiated. An automatic renewal
 * is not one, so an allowance already spent may not refuse it at the intake the payer
 * actually uses — while the same account's buyer-initiated payment is still refused by it.
 */
it('admits an automatic renewal to the intake while the spent lifetime allowance refuses the buyer-initiated payment', function (): void {
    ['user' => $user] = RefundRequestTestSupport::scenario(
        status: PaymentStatus::Refunded->value,
        paidAt: now()->subMonth(),
    );
    ['payment' => $initiated] = RefundRequestTestSupport::scenario(user: $user);

    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $renewalIntent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => RefundRequestTestSupport::provider()->getKey(),
        'amount_minor' => (int) $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'metadata' => ['renewal_origin' => true],
    ]);
    ['payment' => $renewal] = RefundRequestTestSupport::scenario(
        user: $user,
        paymentOverrides: ['payment_intent_id' => $renewalIntent->getKey()],
    );

    // Both verdicts are read from one service instance and before any request exists, so
    // it is the payment type that separates them and not an open request.
    $service = app(SupportRefundRequestService::class);
    $initiatedVerdict = $service->eligibility($user, $initiated->fresh());
    $renewalVerdict = $service->eligibility($user, $renewal->fresh());

    $this->actingAs($user)
        ->postJson('/uz/support/refunds', [
            'payment_id' => $renewal->public_id,
            'reason' => 'Avtomatik yangilanish uchun pulni qaytaring.',
        ])
        ->assertCreated();

    expect(RefundRules::isAutomaticRenewal($renewal->fresh()))->toBeTrue()
        ->and($initiatedVerdict->allowed)->toBeFalse()
        ->and($initiatedVerdict->code)->toBe(RefundEligibility::CODE_ALLOWANCE_SPENT)
        ->and($renewalVerdict->allowed)->toBeTrue()
        ->and($renewalVerdict->code)->toBeNull()
        ->and(RefundRequest::query()->where('payment_id', $renewal->getKey())->sole()->status)
        ->toBe(RefundRequest::STATUS_PENDING);
});
