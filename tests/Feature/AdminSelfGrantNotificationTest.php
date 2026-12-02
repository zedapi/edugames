<?php

use App\Jobs\SendPaymentReceiptEmailJob;
use App\Mail\Billing\AdminSubscriptionGrantedMail;
use App\Mail\Billing\AdminSubscriptionRevokedMail;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Services\Notifications\NotificationService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/**
 * The three notifications this service writes disagreed about one seam. The e-mails never
 * excluded the acting administrator and the revoke notification never did either, but the grant
 * and the auto-renew notifications returned early whenever the administrator was the account
 * holder. An administrator activating their own plan was told by e-mail and told nothing inside
 * the account, which is how the owner found it.
 */
it('notifies the account holder on a grant even when the administrator is the account holder', function (): void {
    $now = Carbon::parse('2026-09-19 10:02:00');
    $this->travelTo($now);
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();
    Mail::fake();

    // `SubscriptionPolicy::createForUser()` lets exactly one role grant to its own account, so a
    // superadmin is the only actor that can reach the branch this case is about.
    $admin = User::factory()->admin()->create(['email_verified_at' => $now]);
    $admin->syncRoles([config('admin.roles.superadmin')]);
    $plan = Plan::query()->where('code', 'gift')->firstOrFail();

    $this->actingAs($admin);

    app(AdminSubscriptionManagementService::class)->createForUser($admin, [
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
    ]);

    expect(NotificationRecipient::query()->where('user_id', $admin->getKey())->count())->toBe(1);

    Mail::assertQueued(AdminSubscriptionGrantedMail::class, fn (AdminSubscriptionGrantedMail $mail): bool => $mail->hasTo($admin->email));
});

/**
 * The other half of the same enumeration (retro-13). Self-revoke is unreachable — the policy lets a
 * superadmin grant to its own account but never manage a staff subscription afterwards — so the
 * reachable branch is the one pinned here: revoke agrees with its e-mail, and both reach the holder.
 */
it('notifies the account holder on a revoke and mails the same account', function (): void {
    $now = Carbon::parse('2026-09-19 10:02:00');
    $this->travelTo($now);
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();
    Mail::fake();

    $admin = User::factory()->admin()->create(['email_verified_at' => $now]);
    $target = User::factory()->create(['email_verified_at' => $now]);
    $plan = Plan::query()->where('code', 'gift')->firstOrFail();
    $service = app(AdminSubscriptionManagementService::class);

    $this->actingAs($admin);

    $subscription = $service->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
    ]);

    $service->revokeAdminGrant($subscription->fresh(), 'Granted to the wrong account.');

    // One for the grant and one for the revoke, both addressed to the account they happened to.
    expect(NotificationRecipient::query()->where('user_id', $target->getKey())->count())->toBe(2);

    Mail::assertQueued(AdminSubscriptionRevokedMail::class, fn (AdminSubscriptionRevokedMail $mail): bool => $mail->hasTo($target->email));
});

/**
 * A grant to somebody else is unchanged: the account holder is notified once, and the
 * administrator who acted is not an audience for it.
 */
it('leaves a grant to another account notifying only that account', function (): void {
    $now = Carbon::parse('2026-09-19 10:02:00');
    $this->travelTo($now);
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();
    Mail::fake();

    $admin = User::factory()->admin()->create(['email_verified_at' => $now]);
    $target = User::factory()->create(['email_verified_at' => $now]);
    $plan = Plan::query()->where('code', 'gift')->firstOrFail();

    $this->actingAs($admin);

    app(AdminSubscriptionManagementService::class)->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
    ]);

    expect(NotificationRecipient::query()->where('user_id', $target->getKey())->count())->toBe(1)
        ->and(NotificationRecipient::query()->where('user_id', $admin->getKey())->count())->toBe(0);
});

/**
 * A grant that moved no money writes a synthetic payment row, and `customerFacingPayment()` — a
 * money question — used to gate the receipt job as well, so a free activation produced no document
 * e-mail at all. The document it mails is an activation confirmation, so it has one now.
 */
it('mails the activation document for a grant that moved no money', function (): void {
    $now = Carbon::parse('2026-09-19 10:02:00');
    $this->travelTo($now);
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();
    Mail::fake();

    $admin = User::factory()->admin()->create(['email_verified_at' => $now]);
    $target = User::factory()->create(['email_verified_at' => $now]);
    $plan = Plan::query()->where('code', 'gift')->firstOrFail();

    $this->actingAs($admin);

    app(AdminSubscriptionManagementService::class)->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
    ]);

    $payment = Payment::query()->where('user_id', $target->getKey())->latest('id')->firstOrFail();

    // The fixture only proves anything while the row is the synthetic, zero-amount kind.
    expect((int) $payment->amount_minor)->toBe(0)
        ->and($payment->isSynthetic())->toBeTrue();

    Queue::assertPushed(SendPaymentReceiptEmailJob::class, 1);
});

/**
 * The rich notification body reads its facts out of the stored params, and the plan card above it
 * reads the same pair. A param the copy names and the row does not carry renders as a raw
 * `:placeholder` in front of the account holder.
 */
it('stores every param the grant notification copy names', function (): void {
    $now = Carbon::parse('2026-09-19 10:02:00');
    $this->travelTo($now);
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();
    Mail::fake();

    $admin = User::factory()->admin()->create(['email_verified_at' => $now]);
    $target = User::factory()->create(['email_verified_at' => $now, 'name' => 'Target Teacher']);
    $plan = Plan::query()->where('code', 'gift')->firstOrFail();

    $this->actingAs($admin);

    app(AdminSubscriptionManagementService::class)->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
    ]);

    $notification = Notification::query()->latest('id')->firstOrFail();
    $params = (array) $notification->params;

    expect($notification->message_key)->toBe('notifications.billing.subscription_granted_message')
        ->and($params['name'])->toBe('Target Teacher')
        ->and($params['plan'])->toBe($plan->name)
        ->and($params['support_url'])->toContain('/support')
        ->and($params['date'])->not->toBe('-');

    // Every placeholder the copy names resolves; a leftover one would print as ":name" on the page.
    $rendered = __($notification->message_key, array_filter($params, 'is_scalar'), 'uz');

    expect($rendered)->not->toContain(':name')
        ->and($rendered)->not->toContain(':plan')
        ->and($rendered)->not->toContain(':date')
        ->and($rendered)->not->toContain(':actor')
        ->and($rendered)->not->toContain(':support_url')
        // The free variant never speaks about money.
        ->and($rendered)->not->toContain(':amount')
        ->and($rendered)->not->toContain(':payment_id');
});

/**
 * The plan card and the payments-history label used to test the message-key prefix each for
 * themselves; a grant now reaches both through the one reader that answers that question.
 */
it('shows the plan card on a grant notification', function (): void {
    $now = Carbon::parse('2026-09-19 10:02:00');
    $this->travelTo($now);
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();
    Mail::fake();

    $admin = User::factory()->admin()->create(['email_verified_at' => $now]);
    $target = User::factory()->create(['email_verified_at' => $now]);
    $plan = Plan::query()->where('code', 'gift')->firstOrFail();

    $this->actingAs($admin);

    app(AdminSubscriptionManagementService::class)->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
    ]);

    $recipient = NotificationRecipient::query()->where('user_id', $target->getKey())->latest('id')->firstOrFail();
    $presented = app(NotificationService::class)->presentRecipient($recipient);

    expect($presented['highlight'])->not->toBeNull()
        ->and($presented['highlight']['plan'])->toBe($plan->name)
        ->and($presented['highlight']['validUntil'])->not->toBeNull()
        ->and($presented['linkLabel'])->toBe(__('notifications.billing.payment_receipt_cta', [], $target->preferredLocale()));
});

/**
 * A row written before a copy change carries only the params that copy named then. The grant
 * notifications already in the database were written without `name` and `support_url`, so the
 * rewritten copy would have printed ":name" and an empty link to the account holder.
 */
it('renders a row written before the copy change without leaking a placeholder', function (): void {
    $now = Carbon::parse('2026-09-19 10:02:00');
    $this->travelTo($now);
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);

    $target = User::factory()->create(['email_verified_at' => $now, 'name' => 'Older Row Reader']);

    // Exactly the param set the grant notification stored before this change.
    $notification = Notification::query()->create([
        'sender_type' => Notification::SENDER_TYPE_SYSTEM,
        'type' => 'success',
        'title' => __('notifications.billing.subscription_granted_title', [], 'uz'),
        'message' => '',
        'message_key' => 'notifications.billing.subscription_granted_message',
        'params' => ['actor' => 'Administrator', 'plan' => 'GIFT', 'date' => '18.11.2026'],
        'created_at' => $now,
    ]);

    $recipient = NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $target->getKey(),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $presented = app(NotificationService::class)->presentRecipient($recipient->fresh());

    expect($presented['message'])->not->toContain(':name')
        ->and($presented['message'])->not->toContain(':support_url')
        ->and($presented['message'])->toContain('Older Row Reader')
        ->and($presented['message'])->toContain('/support');
});
