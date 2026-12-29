<?php

use App\Jobs\SendLicenceReviewAlertJob;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\PaymentIntent;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentReceiptService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo('2026-12-29 10:00:00');
    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'organizations.enabled' => true,
    ]);
    $this->seed(PlansSeeder::class);
    $this->seed(RolesAndPermissionsSeeder::class);
    activeLocalPaymentProviders();
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();
    Bus::fake([SendLicenceReviewAlertJob::class]);
});

function letterSchool(): Organization
{
    $school = OrganizationTestSupport::organization();
    app(OrganizationLicenceService::class)->grantByAdmin($school, OrganizationTestSupport::teamPlan(), 6, 12, User::factory()->create());

    return $school->fresh();
}

function letterOrder(Organization $school, ?User $payer = null, ?int $addedSeats = null, int $seats = 6): PaymentIntent
{
    $licence = $school->latestLicence();
    $plan = OrganizationTestSupport::teamPlan();
    $quote = $addedSeats === null
        ? app(OrganizationQuoteService::class)->quote($plan, $seats)
        : app(OrganizationLicenceService::class)->seatsQuote($licence, $plan, $addedSeats);

    return app(CheckoutService::class)->createOrganizationIntent($payer ?? $school->owner, $licence, $plan, $quote, 'click')['intent'];
}

function letterConfirm(PaymentIntent $intent): PaymentIntent
{
    app(CheckoutService::class)->confirmPaid($intent, 'ext-'.$intent->getKey(), []);

    return $intent->fresh();
}

function letterOf(PaymentIntent $intent): Notification
{
    return Notification::query()->where('params->payment_id', $intent->payment->displayReference())->sole();
}

it('dates the letter for the next year by that year', function (): void {
    $letter = letterOf(letterConfirm(letterOrder(letterSchool())));

    expect($letter->message_key)->toBe('notifications.billing.payment_success_queued_message')
        ->and($letter->params['start_date'])->toBe('29.12.2027')
        ->and($letter->params['expire_date'])->toBe('29.12.2028');
});

it('dates the letter for added places by the part that was bought', function (bool $orderedBefore, string $until): void {
    $school = letterSchool();
    $order = $orderedBefore ? letterOrder($school, addedSeats: 1) : null;
    letterConfirm(letterOrder($school));
    $intent = letterConfirm($order ?? letterOrder($school, addedSeats: 1));
    $letter = letterOf($intent);

    expect($intent->payment->licenceEntries()->whereNotNull('applied_at')->get()->max('ends_at')->format('d.m.Y'))->toBe($until)
        ->and($letter->message_key)->toBe('notifications.billing.payment_success_started_message')
        ->and($letter->params['expire_date'])->toBe($until)
        ->and($letter->message)->toContain($until)
        ->and(app(PaymentReceiptService::class)->data($intent->payment, 'uz')['receipt']['end_date'])->toBe($until);
})->with([
    'ordered after the next year was paid' => [false, '29.12.2028'],
    'ordered before it and paid after' => [true, '29.12.2027'],
]);

it('dates the letter by the school when the payer holds no place in it', function (bool $personal): void {
    $school = letterSchool();
    $payer = OrganizationTestSupport::member($school, attributes: ['role' => 'admin'])->user;

    if ($personal) {
        Subscription::query()->create([
            'user_id' => $payer->getKey(), 'plan_id' => OrganizationTestSupport::teamPlan()->getKey(), 'status' => 'active', 'source' => 'payment',
            'starts_at' => now(), 'ends_at' => now()->addMonth(), 'current_period_starts_at' => now(), 'current_period_ends_at' => now()->addMonth(),
        ]);
    }

    $letter = letterOf(letterConfirm(letterOrder($school, $payer)));

    expect($letter->params['start_date'])->toBe('29.12.2027')
        ->and($letter->params['expire_date'])->toBe('29.12.2028')
        ->and($letter->message)->not->toContain('29.01.2027');
})->with(['with a plan of their own' => true, 'without one' => false]);

it('promises no date for a payment that is held', function (): void {
    $school = letterSchool();
    $school->latestLicence()->forceFill(['seats_used' => 5])->save();
    $intent = letterConfirm(letterOrder($school, seats: 4));
    $letter = letterOf($intent);

    expect($intent->payment->licenceEntries()->whereNotNull('applied_at')->exists())->toBeFalse()
        ->and($letter->message_key)->toBe('notifications.billing.payment_licence_deferred_message')
        ->and($letter->params)->not->toHaveKeys(['expire_date', 'start_date'])
        ->and($letter->message)->not->toMatch('/\d{2}\.\d{2}\.\d{4}/');
});
