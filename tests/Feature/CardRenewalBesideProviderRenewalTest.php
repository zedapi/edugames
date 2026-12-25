<?php

use App\Models\Notification;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Monolog\Handler\NullHandler;
use Tests\Feature\Billing\SubscriptionQueueTestSupport;

uses(RefreshDatabase::class, SubscriptionQueueTestSupport::class);

beforeEach(function (): void {
    $this->bootQueueScenario();
    config(['logging.channels.card_renewal_capture' => ['driver' => 'monolog', 'handler' => NullHandler::class, 'level' => 'debug']]);
    Log::setDefaultDriver('card_renewal_capture');
    $this->skips = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $entry): void {
        if ($entry->message === 'billing.renewal.skipped_beside_provider_renewal') {
            $this->skips->append($entry->context);
        }
    });
    $this->user = User::factory()->create(['email_verified_at' => now()]);
});

function providerRenewalFor(User $user): Subscription
{
    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'lemon_squeezy',
        'provider_subscription_id' => 'sub-'.$user->getKey(),
        'auto_renew' => true,
        'cancel_at_period_end' => false,
        'starts_at' => now(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
        'ends_at' => now()->addMonth(),
    ]);
}

it('leaves a due card renewal untouched while the provider renews and charges it afterwards', function (int $endsInHours, int $failures): void {
    Mail::fake();
    $this->fakeClick(chargeStatus: 2);
    $card = $this->cardRow($this->user, now()->subMonth(), now()->addHours($endsInHours), $failures);
    $provider = providerRenewalFor($this->user);
    $before = $card->fresh()->getAttributes();

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($this->cardCharges())->toBe(0)
        ->and($card->fresh()->getAttributes())->toBe($before)
        ->and(PaymentIntent::query()->count())->toBe(0)
        ->and(PaymentEvent::query()->count())->toBe(0)
        ->and(Notification::query()->where('user_id', $this->user->getKey())->count())->toBe(0)
        ->and($this->skips->getArrayCopy())->toBe([['subscription_id' => $card->getKey()]]);
    Mail::assertNothingOutgoing();

    $provider->forceFill(['auto_renew' => false, 'cancel_at_period_end' => true])->save();
    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($this->cardCharges())->toBe(1)
        ->and(PaymentIntent::query()->sole()->status)->toBe('paid')
        ->and($card->fresh()->current_period_ends_at->isAfter(now()->addWeeks(2)))->toBeTrue()
        ->and($this->skips)->toHaveCount(1);
})->with([
    'before the period ends' => [6, 0],
    'retry after a refused charge' => [-20, 1],
]);

it('charges a due card renewal when only somebody else has a provider renewal', function (): void {
    $this->fakeClick(chargeStatus: 2);
    $this->cardRow($this->user, now()->subMonth(), now()->addHours(6));
    providerRenewalFor(User::factory()->create());

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($this->cardCharges())->toBe(1)
        ->and($this->skips)->toHaveCount(0);
});

it('still reports an unresolved earlier charge while the provider renews', function (): void {
    $card = $this->cardRow($this->user, now()->subMonth(), now()->addHours(6));
    $this->fakeClick();
    $this->unsentRenewalIntent($card, $this->user);
    providerRenewalFor($this->user);
    $this->travel(7)->hours();

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($this->cardCharges())->toBe(0)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::RENEWAL_STALE_CLAIM_WITH_OPEN_INTENT)->count())->toBe(1);
});
