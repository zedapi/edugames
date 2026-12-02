<?php

use App\Models\Notification;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\AdminSubscriptionManagementService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/**
 * One notification is stored twice: as the rendered `message` column and as the `params` the reader
 * re-renders from. The column is what the Filament list and infolist show an administrator, and the
 * fallback `messageText()` returns if the key is ever renamed, so a placeholder the render never
 * received is a defect in the row rather than a cosmetic one (retro-07: one fact, one writer).
 */
function grantWithPayment(int $amount): array
{
    $now = Carbon::parse('2026-09-19 10:02:00');
    test()->travelTo($now);
    test()->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();
    Mail::fake();

    $admin = User::factory()->admin()->create(['email_verified_at' => $now]);
    $target = User::factory()->create(['email_verified_at' => $now]);
    // A paid plan: the grant records at most the plan price (ARCH-05), and 50 000 fits under it.
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    test()->actingAs($admin);

    app(AdminSubscriptionManagementService::class)->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
        'payment_amount' => $amount,
    ]);

    return [
        'notification' => Notification::query()->latest('id')->firstOrFail(),
        'payment' => Payment::query()->latest('id')->firstOrFail(),
    ];
}

it('writes the payment reference into the stored message, never a raw placeholder', function (): void {
    ['notification' => $notification, 'payment' => $payment] = grantWithPayment(50000);

    expect($notification->message)->not->toContain(':payment_id')
        ->and($notification->message)->toContain((string) $payment->displayReference());
});

/**
 * The same array must feed both writers, so the stored params keep the reference the column now
 * carries: the reader re-renders from params and outranks the column.
 */
it('keeps the stored params and the stored message in agreement', function (): void {
    ['notification' => $notification, 'payment' => $payment] = grantWithPayment(50000);

    expect($notification->params['payment_id'])->toBe($payment->displayReference())
        ->and($notification->params)->toHaveKey('subscription_id')
        ->and($notification->message)->toContain((string) $notification->params['payment_id']);
});

it('leaves no placeholder unrendered in either grant variant', function (int $amount): void {
    ['notification' => $notification] = grantWithPayment($amount);

    expect($notification->message)->not->toMatch('/:(actor|name|plan|date|amount|payment_id|support_url)\b/');
})->with([0, 50000]);
