<?php

use App\Enums\PaymentStatus;
use App\Mail\Billing\PaymentFailedMail;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\PaymentFailedMailService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(fn () => publishLegalArchive());

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Mail::fake();

    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_id' => 'm-1',
        'edugames.payments.click.merchant_user_id' => 'muid',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
        'edugames.payments.click.recurring_max_failures' => 3,
        'edugames.payments.click.recurring_renew_before_days' => 1,
    ]);
});

function fakeFailureMailClickCard(int $paymentErrorCode = 0): void
{
    Illuminate\Support\Facades\Http::fake([
        '*card_token/request' => Illuminate\Support\Facades\Http::response([
            'card_token' => 'TOK-'.uniqid(),
            'phone_number' => '+9989******12',
            'error_code' => 0,
            'error_note' => 'Success',
        ]),
        '*card_token/verify' => Illuminate\Support\Facades\Http::response([
            'card_number' => '860012******1234',
            'error_code' => 0,
            'error_note' => 'Success',
        ]),
        '*card_token/payment' => Illuminate\Support\Facades\Http::response([
            'payment_id' => 987654,
            'payment_status' => 2,
            'error_code' => $paymentErrorCode,
            'error_note' => $paymentErrorCode === 0 ? 'Success' : 'Declined',
        ]),
        '*' => Illuminate\Support\Facades\Http::response([], 200),
    ]);
}

function failureMailCard(User $user): PaymentMethod
{
    return PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-SAVED',
        'card_number_masked' => '**** **** **** 1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);
}

function failureMailRenewalSubscription(User $user, PaymentMethod $method, Carbon $now): Subscription
{
    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->firstOrFail()->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonth(),
        'ends_at' => $now->copy()->addHours(12),
        'current_period_starts_at' => $now->copy()->subMonth(),
        'current_period_ends_at' => $now->copy()->addHours(12),
        'auto_renew' => true,
        'payment_method_id' => $method->getKey(),
        // `linkAutoRenew()` writes the saved card and the amount its renewal may take in one
        // statement, so a row that carries the card and no amount is a state production cannot
        // reach; the sweep refuses it rather than charging the current price.
        'renewal_amount_minor' => Plan::query()->where('code', 'plus')->value('price_minor'),
    ]);
}

it('queues the failure mail exactly once when a card charge is declined', function (): void {
    fakeFailureMailClickCard(paymentErrorCode: -5);
    $user = User::factory()->create(['email_verified_at' => now(), 'locale' => 'uz']);
    $method = failureMailCard($user);

    $this->actingAs($user)
        ->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
            'method_id' => $method->getKey(),
            'sms_code' => '12345',
            'plan_code' => 'premium',
            'auto_renew' => true,
        ])
        ->assertStatus(422);

    $payment = Payment::query()->where('user_id', $user->getKey())->sole();
    expect($payment->status)->toBe(PaymentStatus::Failed);

    Mail::assertQueuedCount(1);
    Mail::assertQueued(PaymentFailedMail::class, fn (PaymentFailedMail $mail): bool => (int) $mail->payment->getKey() === (int) $payment->getKey()
        && (int) $mail->user->getKey() === (int) $user->getKey());

    $notification = Notification::query()->where('message_key', 'notifications.billing.payment_failed_message')->sole();

    expect($notification->params['payment_id'])->toBe($payment->displayReference())
        ->and($notification->message)->toBe(__('notifications.billing.payment_failed_message', $notification->params, 'uz'));
});

it('queues the failure mail when an unattended auto-renewal charge is declined', function (): void {
    config(['edugames.payments.click.recurring_max_failures' => 1]);
    fakeFailureMailClickCard(paymentErrorCode: -5);

    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create(['email_verified_at' => now(), 'locale' => 'uz']);
    failureMailRenewalSubscription($user, failureMailCard($user), $now);

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect(Payment::query()->where('user_id', $user->getKey())->sole()->status)->toBe(PaymentStatus::Failed);
    Mail::assertQueued(PaymentFailedMail::class, 1);
});

it('does not queue the failure mail when the card charge succeeds', function (): void {
    fakeFailureMailClickCard();
    $user = User::factory()->create(['email_verified_at' => now(), 'locale' => 'uz']);
    $method = failureMailCard($user);

    $this->actingAs($user)
        ->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
            'method_id' => $method->getKey(),
            'sms_code' => '12345',
            'plan_code' => 'premium',
            'auto_renew' => true,
        ])
        ->assertOk();

    expect(Payment::query()->where('user_id', $user->getKey())->sole()->status)->toBe(PaymentStatus::Paid);
    Mail::assertNotQueued(PaymentFailedMail::class);
});

function failureMailPayment(User $user, array $attributes = []): Payment
{
    $payment = new Payment;
    $payment->forceFill([
        'public_id' => (string) Illuminate\Support\Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->firstOrFail()->getKey(),
        'amount_minor' => 4900000,
        'currency' => 'UZS',
        'status' => 'failed',
        ...$attributes,
    ])->save();

    return $payment->refresh();
}

it('queues the failure mail with six tries spread over a mail outage', function (): void {
    $user = User::factory()->create(['locale' => 'uz']);
    $job = new SendQueuedMailable(new PaymentFailedMail($user, failureMailPayment($user)));
    $payload = json_decode((new ReflectionMethod(SyncQueue::class, 'createPayload'))->invoke(app('queue')->connection('sync'), $job, 'default'), true);

    expect($payload['maxTries'])->toBe(6)
        ->and($payload['backoff'])->toBe('60,300,900,3600,10800');
});

it('delivers a late failure mail only while the payer has not paid since', function (array $later, bool $delivered): void {
    $user = User::factory()->create(['locale' => 'uz']);
    $failed = failureMailPayment($user, ['created_at' => now()->subHours(2)]);
    failureMailPayment($later['foreign'] ?? false ? User::factory()->create() : $user, array_diff_key([
        ...$later,
        'paid_at' => isset($later['paid_hours_ago']) ? now()->subHours($later['paid_hours_ago']) : null,
    ], ['foreign' => true, 'paid_hours_ago' => true]));

    $mailer = new Mailer('array', app('view'), $transport = new ArrayTransport, app('events'));
    $mailer->alwaysFrom('noreply@edugames.test');
    (new PaymentFailedMail($user, $failed))->to('payer@edugames.test')->send($mailer);

    expect($transport->messages())->toHaveCount($delivered ? 1 : 0);
})->with([
    'paid afterwards' => [['status' => 'paid', 'paid_hours_ago' => 1], false],
    'paid afterwards and refunded' => [['status' => 'refunded', 'paid_hours_ago' => 1], false],
    'paid before the failed charge' => [['status' => 'paid', 'paid_hours_ago' => 3], true],
    'failed again' => [['status' => 'failed'], true],
    'another payer paid' => [['status' => 'paid', 'paid_hours_ago' => 1, 'foreign' => true], true],
    'team licence paid' => [['status' => 'paid', 'paid_hours_ago' => 1, 'organization_subscription_id' => 5], true],
    'granted without a payment' => [['status' => 'paid', 'paid_hours_ago' => 1, 'is_synthetic' => true], true],
]);

it('sends no second mail when the same failed payment is reprocessed', function (): void {
    $user = User::factory()->create(['locale' => 'uz']);
    $payment = Payment::query()->create([
        'public_id' => (string) Illuminate\Support\Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->firstOrFail()->getKey(),
        'amount_minor' => 4900000,
        'currency' => 'UZS',
        'status' => 'failed',
    ]);

    $service = app(PaymentFailedMailService::class);

    expect($service->queue($payment))->toBeTrue()
        ->and($service->queue($payment))->toBeFalse()
        ->and($service->queue($payment->fresh()))->toBeFalse();

    Mail::assertQueued(PaymentFailedMail::class, 1);
});

it('keeps payment processing intact when queueing the failure mail throws', function (): void {
    fakeFailureMailClickCard(paymentErrorCode: -5);
    $user = User::factory()->create(['email_verified_at' => now(), 'locale' => 'uz']);
    $method = failureMailCard($user);

    Log::spy();
    Mail::shouldReceive('to')->andThrow(new RuntimeException('mail transport unavailable'));

    $this->actingAs($user)
        ->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
            'method_id' => $method->getKey(),
            'sms_code' => '12345',
            'plan_code' => 'premium',
            'auto_renew' => true,
        ])
        ->assertStatus(422);

    expect(Payment::query()->where('user_id', $user->getKey())->sole()->status)->toBe(PaymentStatus::Failed)
        ->and(Subscription::query()->where('user_id', $user->getKey())->where('status', 'active')->count())->toBe(0);

    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context = []): bool => $message === 'payment failed mail queue failed'
            && ! array_key_exists('exception_message', $context)
    )->once();
});

it('keeps payment processing intact when the mail dedupe cache is unavailable', function (): void {
    Mail::fake();
    $user = User::factory()->create(['email_verified_at' => now(), 'locale' => 'uz']);
    $payment = Payment::query()->create([
        'public_id' => (string) Illuminate\Support\Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->firstOrFail()->getKey(),
        'amount_minor' => 4900000,
        'currency' => 'UZS',
        'status' => 'failed',
    ]);

    Log::spy();
    Cache::shouldReceive('add')
        ->once()
        ->andThrow(new RuntimeException('cache unavailable'));

    expect(app(PaymentFailedMailService::class)->queue($payment))->toBeFalse();
    Mail::assertNothingQueued();

    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context = []): bool => $message === 'payment failed mail dedupe unavailable'
            && ! array_key_exists('exception_message', $context)
    )->once();
});

it('skips the failure mail when the payer has no email address', function (): void {
    $user = User::factory()->create(['email' => '', 'locale' => 'uz']);
    $payment = Payment::query()->create([
        'public_id' => (string) Illuminate\Support\Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->firstOrFail()->getKey(),
        'amount_minor' => 4900000,
        'currency' => 'UZS',
        'status' => 'failed',
    ]);

    expect(app(PaymentFailedMailService::class)->queue($payment))->toBeFalse();
    Mail::assertNothingQueued();
});

it('renders the failure mail in every supported locale without leaking payment internals', function (string $locale): void {
    $user = User::factory()->create(['name' => "O'Brien & Sons", 'locale' => $locale]);
    $payment = Payment::query()->create([
        'public_id' => (string) Illuminate\Support\Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->firstOrFail()->getKey(),
        'amount_minor' => 4900000,
        'currency' => 'UZS',
        'status' => 'failed',
    ]);

    $mail = new PaymentFailedMail($user, $payment);

    $mail->assertSeeInHtml((string) __('billing.failure.email_subject', [], $locale))
        ->assertSeeInHtml($payment->displayReference())
        ->assertSeeInText((string) __('billing.failure.retry_note', [], $locale))
        ->assertDontSeeInText('4900000')
        ->assertDontSeeInHtml('4900000');

    expect($mail->envelope()->subject)->toBe((string) __('billing.failure.email_subject', [], $locale));
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('delivers uz apostrophes unescaped in the plain-text part', function (): void {
    $user = User::factory()->create(['name' => "O'Brien", 'locale' => 'uz']);
    $payment = Payment::query()->create([
        'public_id' => (string) Illuminate\Support\Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->firstOrFail()->getKey(),
        'amount_minor' => 4900000,
        'currency' => 'UZS',
        'status' => 'failed',
    ]);

    $intro = (string) __('billing.failure.email_intro', ['name' => "O'Brien"], 'uz');
    expect($intro)->toContain("'");

    (new PaymentFailedMail($user, $payment))
        ->assertSeeInText($intro)
        ->assertDontSeeInText('&#039;');
});

it('names the method in the failed payment mail by its title in the reader language, not the provider row name', function (string $locale, string $line, string $title): void {
    $provider = App\Models\PaymentProvider::query()->create(['code' => 'click_card', 'name' => 'Click Card', 'is_active' => true]);
    $user = User::factory()->create(['locale' => $locale]);
    $payment = Payment::query()->create([
        'public_id' => (string) Illuminate\Support\Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->firstOrFail()->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 4900000,
        'currency' => 'UZS',
        'status' => 'failed',
    ]);

    (new PaymentFailedMail($user, $payment))
        ->assertSeeInHtml($title)
        ->assertDontSeeInHtml('Click Card')
        ->assertSeeInText($line)
        ->assertDontSeeInText('Click Card');
})->with([
    'uz' => ['uz', "To'lov usuli: Click karta", 'Click karta'],
    'en' => ['en', 'Payment method: Click card', 'Click card'],
    'ru' => ['ru', 'Способ оплаты: Карта Click', 'Карта Click'],
    'de' => ['de', 'Zahlungsart: Click-Karte', 'Click-Karte'],
    'es' => ['es', 'Método de pago: Tarjeta Click', 'Tarjeta Click'],
]);

it('falls back to the provider row name, then to the unknown method wording, in the failed payment mail when the method has no title', function (string $name, string $shown): void {
    $provider = App\Models\PaymentProvider::query()->create(['code' => 'bank_transfer', 'name' => $name, 'is_active' => false]);
    $user = User::factory()->create(['locale' => 'uz']);
    $payment = Payment::query()->create([
        'public_id' => (string) Illuminate\Support\Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->firstOrFail()->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 4900000,
        'currency' => 'UZS',
        'status' => 'failed',
    ]);

    (new PaymentFailedMail($user, $payment))
        ->assertSeeInHtml($shown)
        ->assertSeeInText("To'lov usuli: ".$shown);
})->with([
    'row name' => ['Bank Transfer', 'Bank Transfer'],
    'blank row name' => ['', "Noma'lum to'lov usuli"],
]);

it('names the click card by its title in the payer notifications of a declined and of a paid charge', function (int $errorCode, string $messageKeyPrefix, ?string $line): void {
    fakeFailureMailClickCard(paymentErrorCode: $errorCode);
    $user = User::factory()->create(['email_verified_at' => now(), 'locale' => 'uz']);

    $this->actingAs($user)
        ->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
            'method_id' => failureMailCard($user)->getKey(),
            'sms_code' => '12345',
            'plan_code' => 'premium',
            'auto_renew' => true,
        ])
        ->assertStatus($errorCode === 0 ? 200 : 422);

    expect(App\Models\PaymentProvider::query()->where('code', 'click_card')->value('name'))->toBe('Click Card');

    $notification = Notification::query()->where('message_key', 'like', $messageKeyPrefix.'%')->sole();

    expect($notification->params['provider'])->toBe('Click karta')
        ->and($notification->message)->not->toContain('Click Card');

    if ($line !== null) {
        expect($notification->message)->toContain($line);
    }
})->with([
    'declined' => [-5, 'notifications.billing.payment_failed', null],
    'paid' => [0, 'notifications.billing.payment_success', "<b>To'lov usuli:</b> Click karta · "],
]);
