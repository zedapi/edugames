<?php

use App\Mail\Billing\AdminSubscriptionGrantedMail;
use App\Mail\Billing\SubscriptionReminderMail;
use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Services\Billing\SubscriptionReminderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Billing\SubscriptionQueueTestSupport;

uses(RefreshDatabase::class, SubscriptionQueueTestSupport::class);

beforeEach(function (): void {
    $this->bootQueueScenario();
});

it('sends no expiry reminder while a stacked row continues the coverage', function (): void {
    $user = User::factory()->create();
    $paid = $this->grantPaidPlan($user, 'premium');
    $this->grantPlan($user, 'premium');

    $this->travelTo($paid->current_period_ends_at->copy()->subDays(3)->subHour());

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(0)
        ->and(Notification::query()->where('message_key', 'like', 'notifications.billing.subscription_expiring%')->count())->toBe(0);
});

it('suppresses a queued reminder mail once a stacked row continues the coverage', function (): void {
    Illuminate\Support\Facades\Mail::fake();
    $user = User::factory()->create();
    $paid = $this->grantPaidPlan($user, 'premium');
    $this->travelTo($paid->current_period_ends_at->copy()->subDays(3)->subHour());

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1);

    $this->grantPlan($user, 'plus');
    $attempt = App\Models\NotificationDeliveryAttempt::query()->sole();
    (new App\Jobs\SendSubscriptionReminderEmailJob((int) $attempt->getKey()))->handle();

    expect($attempt->fresh()->state)->toBe(App\Models\NotificationDeliveryAttempt::STATE_SUPPRESSED);
    Illuminate\Support\Facades\Mail::assertNothingSent();
});

it('sends the win-back to a lapsed user whose only paid row has not started', function (): void {
    $user = User::factory()->create();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plus->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $this->now->copy()->subMonth(),
        'ends_at' => $this->now->copy()->subDay(),
        'current_period_starts_at' => $this->now->copy()->subMonth(),
        'current_period_ends_at' => $this->now->copy()->subDay(),
    ]);
    $startsAt = $this->now->copy()->addDays(10);
    $this->grantPlan($user, 'plus', ['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addDays(30)]);

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1)
        ->and(Notification::query()->where('message_key', 'like', 'notifications.billing.subscription_lapsed%')->count())->toBe(1);
});

it('announces a plan change at the end of a covered period without a renew prompt', function (): void {
    Mail::fake();
    $user = User::factory()->create(['locale' => 'en']);
    $paid = $this->grantPaidPlan($user, 'premium');
    $next = $this->grantPlan($user, 'plus');
    $this->travelTo($paid->current_period_ends_at->copy()->subDays(3)->subHour());

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1);

    $notification = Notification::query()->where('message_key', 'notifications.billing.subscription_plan_change_message')->sole();

    expect($notification->link)->toContain('/dashboard')
        ->and($notification->message)->toBe(__('notifications.billing.subscription_plan_change_message', [
            'current' => $paid->plan->name,
            'date' => $paid->current_period_ends_at->format('d.m.Y'),
            'next' => $next->plan->name,
            'end' => $next->current_period_ends_at->format('d.m.Y'),
        ], 'en'));

    (new App\Jobs\SendSubscriptionReminderEmailJob((int) NotificationDeliveryAttempt::query()->sole()->getKey()))->handle();

    Mail::assertSent(SubscriptionReminderMail::class, fn (SubscriptionReminderMail $mail): bool => $mail->next?->is($next) === true
        && ! str_contains($mail->render(), '/pricing'));
});

it('announces a plan change once however many times the day is run', function (): void {
    Mail::fake();
    $user = User::factory()->create(['locale' => 'en']);
    $paid = $this->grantPaidPlan($user, 'premium');
    $this->grantPlan($user, 'plus');
    $noticeDay = $paid->current_period_ends_at->copy()->subDays(3);
    $counts = [];

    foreach ([9, 10, 20] as $hour) {
        $this->travelTo($noticeDay->copy()->setTime($hour, 0));
        $counts[] = app(SubscriptionReminderService::class)->sendDueReminders();
    }

    expect($counts)->toBe([1, 0, 0])
        ->and(Notification::query()->where('message_key', 'notifications.billing.subscription_plan_change_message')->count())->toBe(1);
});

it('sends no reminder and names no queued period for a zero-length card row behind the gift', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['locale' => 'en']);
    $gift = $this->grantPaidPlan($user, 'plus');
    $end = $gift->current_period_ends_at->copy();
    $this->cardRow($user, $end, $end);
    $this->travelTo($end->copy()->subDays(3)->subHour());

    $response = $this->actingAs($user->fresh())->get('/en/dashboard')->assertOk()->assertDontSee('bg-warning-700 hover:bg-warning-800', false);

    expect($response->viewData('dashboardSubscriptionCard')['nextPeriodText'])->toBeNull()
        ->and(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(0);
});

it('names the charge, a paid period or a gift in the plan-change notice', function (string $kind): void {
    $this->clickReportsNotFound();
    $this->fakeClick();
    Mail::fake();
    $user = User::factory()->create(['locale' => 'en', 'email_verified_at' => $this->now]);

    if ($kind === 'charge') {
        $card = $this->cardRow($user, $this->now->copy()->subDays(20), $this->now->copy()->addDays(10));
        $current = $this->grantPlan($user, 'premium');
        $next = $card;
    } else {
        $current = $this->grantPaidPlan($user, 'premium');
        $next = $kind === 'paid' ? $this->grantPaidPlan($user, 'plus') : $this->grantPlan($user, 'plus');
    }

    $this->travelTo($current->current_period_ends_at->copy()->subDays(3)->subHour());

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1);

    $notification = Notification::query()->where('message_key', 'like', 'notifications.billing.subscription_plan_change%')->sole();
    (new App\Jobs\SendSubscriptionReminderEmailJob((int) NotificationDeliveryAttempt::query()->sole()->getKey()))->handle();
    $note = match ($kind) {
        'charge' => 'billing.reminders.plan_change_charge_note',
        'paid' => 'billing.reminders.plan_change_paid_note',
        default => 'billing.reminders.plan_change_note',
    };

    expect($notification->message_key)->toBe($kind === 'charge'
        ? 'notifications.billing.subscription_plan_change_charge_message'
        : 'notifications.billing.subscription_plan_change_message');
    Mail::assertSent(SubscriptionReminderMail::class, function (SubscriptionReminderMail $mail) use ($next, $note): bool {
        $html = $mail->render();

        return $mail->next?->is($next) === true
            && str_contains($html, e(__($note, [], 'en')))
            && ($note === 'billing.reminders.plan_change_note' || ! str_contains($html, e(__('billing.reminders.plan_change_note', [], 'en'))));
    });
})->with(['charge', 'paid', 'gift']);

it('announces a plan change as info three days ahead and on the day, never on the day before', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $paid = $this->grantPaidPlan($user, 'premium');
    $next = $this->grantPlan($user, 'plus');
    $reminders = app(SubscriptionReminderService::class);

    $this->travelTo($paid->current_period_ends_at->copy()->subDays(3)->subHour());
    expect($reminders->sendDueReminders())->toBe(1);
    $this->travelTo($paid->current_period_ends_at->copy()->subDay()->subHour());
    expect($reminders->sendDueReminders())->toBe(0);
    $this->travelTo($paid->current_period_ends_at->copy()->subHour());
    expect($reminders->sendDueReminders())->toBe(1);

    expect(Notification::query()->where('message_key', 'like', 'notifications.billing.subscription_plan_change%')->pluck('type')->unique()->all())->toBe(['info'])
        ->and(Notification::query()->where('message_key', 'notifications.billing.subscription_plan_change_today_message')->sole()->message)
        ->toBe(__('notifications.billing.subscription_plan_change_today_message', [
            'current' => $paid->plan->name,
            'date' => $paid->current_period_ends_at->format('d.m.Y'),
            'next' => $next->plan->name,
            'end' => $next->current_period_ends_at->format('d.m.Y'),
        ], 'en'));
});

it('calls the change paid once the card renewal is charged, a charge before it', function (): void {
    $this->fakeClickPaidById();
    $user = User::factory()->create(['email_verified_at' => $this->now]);
    $card = $this->cardRow($user, $this->now->copy()->subDays(20), $this->now->copy()->addDays(10));
    $gift = $this->grantPlan($user, 'premium');
    $reminders = app(SubscriptionReminderService::class);

    $this->travelTo($gift->current_period_ends_at->copy()->subDays(3));

    expect($reminders->planChangeKind($card->fresh()))->toBe(SubscriptionReminderService::PLAN_CHANGE_CHARGE);

    $this->travelTo($gift->current_period_ends_at->copy()->subHours(12));
    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($this->cardCharges())->toBe(1)
        ->and($reminders->planChangeKind($card->fresh()))->toBe(SubscriptionReminderService::PLAN_CHANGE_PAID);
});

it('warns about a short tail in the sidebar, while the sweep keeps one reminder at the tail', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $paid = $this->grantPaidPlan($user, 'premium');
    $tail = $this->grantPlan($user, 'premium', ['starts_at' => $this->now, 'ends_at' => $this->now->copy()->addDays(2)]);
    $reminders = app(SubscriptionReminderService::class);
    $this->travelTo($paid->current_period_ends_at->copy()->subDay()->subHour());

    expect($reminders->coverageContinues($paid->fresh(), beyondReminderWindow: true))->toBeFalse()
        ->and($reminders->coverageContinues($paid->fresh()))->toBeTrue()
        ->and($reminders->sendDueReminders())->toBe(1);

    $this->travelTo($paid->current_period_ends_at->copy()->subHour());

    expect($reminders->sendDueReminders())->toBe(0)
        ->and(Notification::query()->where('message_key', 'like', 'notifications.billing.subscription_expiring%')->sole()->message)
        ->toContain($tail->current_period_ends_at->format('d.m.Y'));
});

it('sends the charge mail with its own badge, a preheader apart from the intro and a link to Payments', function (): void {
    $this->fakeClickPaidById();
    Mail::fake();
    $user = User::factory()->create(['locale' => 'en', 'email_verified_at' => $this->now]);
    $this->cardRow($user, $this->now->copy()->subDays(20), $this->now->copy()->addDays(10));
    $gift = $this->grantPlan($user, 'premium');
    $this->travelTo($gift->current_period_ends_at->copy()->subDays(3)->subHour());

    app(SubscriptionReminderService::class)->sendDueReminders();
    (new App\Jobs\SendSubscriptionReminderEmailJob((int) NotificationDeliveryAttempt::query()->sole()->getKey()))->handle();

    Mail::assertSent(SubscriptionReminderMail::class, function (SubscriptionReminderMail $mail): bool {
        $content = $mail->content()->with;

        return str_contains((string) $content['pricingUrl'], '/payments#auto')
            && $content['badge'] === __('billing.reminders.plan_change_badge', [], 'en')
            && $content['preheader'] !== $content['intro'];
    });
});

it('names the claimed zero-length card row behind a gift as the plan change', function (): void {
    $this->fakeClickPaidById();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $card = $this->cardRow($user, $this->now->copy()->subDays(20), $this->now->copy()->addDays(10));
    $gift = $this->grantPlan($user, 'premium');
    $end = $gift->current_period_ends_at->copy();
    $card->forceFill(['current_period_starts_at' => $end, 'current_period_ends_at' => $end, 'ends_at' => $end])->save();
    $this->travelTo($end->copy()->subHours(20));

    expect(app(SubscriptionReminderService::class)->planChangeAhead($gift->fresh())?->getKey())->toBe($card->getKey());
});

it('keeps a renewed card row a charge ahead of a later gift', function (): void {
    $this->fakeClickPaidById();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $card = $this->cardRow($user, $this->now->copy()->subMonth(), $this->now->copy()->addHours(12));
    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($card->fresh()->current_period_ends_at->greaterThan($this->now->copy()->addDays(20)))->toBeTrue();

    $this->travel(2)->days();
    $gift = $this->grantPlan($user, 'premium');
    $this->travelTo($gift->fresh()->current_period_ends_at->copy()->subDays(3)->subHour());
    $reminders = app(SubscriptionReminderService::class);
    $next = $reminders->planChangeAhead($gift->fresh());

    expect($next?->getKey())->toBe($card->getKey())
        ->and($reminders->planChangeKind($next))->toBe(SubscriptionReminderService::PLAN_CHANGE_CHARGE);
});

it('announces a queued grant as starting later, in the notice and the mail', function (): void {
    Mail::fake();
    $user = User::factory()->create(['locale' => 'en']);
    $this->grantPaidPlan($user, 'premium');
    $queued = $this->grantPlan($user, 'plus');

    expect(Notification::query()->where('message_key', 'notifications.billing.subscription_granted_queued_message')->count())->toBe(1);

    $mail = new AdminSubscriptionGrantedMail($user->fresh(), $queued->fresh(['plan']), $this->admin);

    expect($mail->envelope()->subject)->toBe(__('billing.admin_grant_mail.queued_subject', ['plan' => $queued->plan->name, 'start' => $queued->current_period_starts_at->format('d.m.Y')], 'en'))
        ->and($mail->content()->with['badge'])->toBe(__('billing.admin_grant_mail.queued_badge', [], 'en'));
});

it('announces a card renewal paid ahead of a gift as starting later', function (): void {
    $this->fakeClickPaidById();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $this->cardRow($user, $this->now->copy()->subDays(20), $this->now->copy()->addDays(10));
    $gift = $this->grantPlan($user, 'premium');
    $this->travelTo($gift->current_period_ends_at->copy()->subHours(12));

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($this->cardCharges())->toBe(1)
        ->and(Notification::query()->where('message_key', 'notifications.billing.payment_success_queued_message')->count())->toBe(1);
});

it('says the charge is still pending on the day of a card plan change', function (): void {
    $this->fakeClickPaidById();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $this->cardRow($user, $this->now->copy()->subDays(20), $this->now->copy()->addDays(10));
    $gift = $this->grantPlan($user, 'premium');
    $this->travelTo($gift->current_period_ends_at->copy()->subHours(5));

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1)
        ->and(Notification::query()->where('message_key', 'notifications.billing.subscription_plan_change_today_charge_message')->count())->toBe(1);
});

it('titles a day-0 card plan change as renewing once the charge goes through', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $card = $this->cardRow($user, $this->now->copy()->subDays(20), $this->now->copy()->addDays(10));
    $gift = app(AdminSubscriptionManagementService::class)->createForUser($user, [
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'admin',
    ]);
    $this->travelTo($gift->current_period_ends_at->copy()->subHours(5));
    $params = ['current' => $gift->plan->name, 'next' => $card->plan->name];

    app(SubscriptionReminderService::class)->sendDueReminders();
    $mail = new SubscriptionReminderMail($gift->fresh(['user', 'plan']), 0, 0, $card->fresh(['plan']));

    expect(Notification::query()->where('message_key', 'notifications.billing.subscription_plan_change_today_charge_message')->value('title'))
        ->toBe(__('notifications.billing.subscription_plan_change_today_charge_title', $params, 'en'))
        ->and($mail->envelope()->subject)->toBe(__('billing.reminders.plan_change_today_charge_subject', $params, 'en'))
        ->and($mail->content()->with['headline'])->toBe(__('billing.reminders.plan_change_today_charge_headline', $params, 'en'));
});

it('keeps the ordinary plan-change copy on a card renewal before the day', function (): void {
    $this->fakeClick();
    $user = User::factory()->create(['email_verified_at' => $this->now, 'locale' => 'en']);
    $card = $this->cardRow($user, $this->now->copy()->subDays(20), $this->now->copy()->addDays(10));
    $gift = app(AdminSubscriptionManagementService::class)->createForUser($user, [
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'admin',
    ]);
    $this->travelTo($gift->current_period_ends_at->copy()->subDays(3)->subHour());

    $mail = new SubscriptionReminderMail($gift->fresh(['user', 'plan']), 3, 0, $card->fresh(['plan']));

    expect($mail->envelope()->subject)->not->toBe(__('billing.reminders.plan_change_today_charge_subject', ['current' => $gift->plan->name, 'next' => $card->plan->name], 'en'));
});

it('suppresses a plan-change mail whose queued plan was swapped before delivery', function (): void {
    Mail::fake();
    $user = User::factory()->create(['locale' => 'en', 'email_verified_at' => $this->now]);
    $current = $this->grantPaidPlan($user, 'premium');
    $gift = $this->grantPlan($user, 'plus');
    $this->travelTo($current->current_period_ends_at->copy()->subDays(3)->subHour());

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1);

    app(AdminSubscriptionManagementService::class)->cancelImmediately($gift->fresh(), 'swap');
    $this->grantPlan($user->fresh(), 'vip');
    $attempt = NotificationDeliveryAttempt::query()->sole();
    (new App\Jobs\SendSubscriptionReminderEmailJob((int) $attempt->getKey()))->handle();

    expect($attempt->fresh()->state)->toBe(NotificationDeliveryAttempt::STATE_SUPPRESSED);
    Mail::assertNotSent(SubscriptionReminderMail::class);
});
