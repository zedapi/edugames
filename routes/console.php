<?php

use App\Models\AuthVerificationCode;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\SubscriptionReminderService;
use App\Services\Notifications\VapidKeyGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Console\Command\Command;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$flushDailyAnalytics = function (DailyAnalyticsService $analytics, string $dateOption): array {
    $option = strtolower(trim($dateOption));
    $date = match ($option) {
        'yesterday' => CarbonImmutable::yesterday(),
        'today' => CarbonImmutable::today(),
        '' => CarbonImmutable::yesterday(),
        default => CarbonImmutable::parse($option),
    };

    // flushRecent, not flush: the Redis hashes live 8 days, so an operator running this
    // after a worker outage must recover the same window the scheduled job covers —
    // a single-day flush silently abandons days 2..7.
    return ['date' => $date, 'result' => $analytics->flushRecent($date)];
};

Artisan::command('analytics:flush-daily {--date=yesterday}', function (DailyAnalyticsService $analytics) use ($flushDailyAnalytics) {
    ['date' => $date, 'result' => $result] = $flushDailyAnalytics($analytics, (string) $this->option('date'));

    $this->info(sprintf(
        'Flushed analytics for %s. Game stats: %d. User activities: %d.',
        $date->toDateString(),
        (int) ($result['game_stats'] ?? 0),
        (int) ($result['user_activities'] ?? 0),
    ));
})->purpose('Flush Redis-backed daily analytics into the database.');

Artisan::command('games:flush-play-stats {--date=yesterday}', function (DailyAnalyticsService $analytics) use ($flushDailyAnalytics) {
    $this->warn('games:flush-play-stats is deprecated; use analytics:flush-daily.');

    ['date' => $date, 'result' => $result] = $flushDailyAnalytics($analytics, (string) $this->option('date'));

    $this->info(sprintf(
        'Flushed aggregated game stats for %s. Applied plays: %d.',
        $date->toDateString(),
        (int) ($result['game_stats'] ?? 0),
    ));
})->purpose('Deprecated alias of analytics:flush-daily. Flush aggregated game play statistics into the database.');

Artisan::command('billing:send-subscription-reminders', function (SubscriptionReminderService $reminders) {
    $count = $reminders->sendDueReminders();

    $this->info("Sent {$count} subscription expiry reminders.");
})->purpose('Send subscription expiry reminders 3 days, 1 day, and on the expiry date.');

Artisan::command('notifications:browser-push-vapid', function (VapidKeyGenerator $generator) {
    $keys = $generator->generate();

    $this->line('BROWSER_PUSH_VAPID_PUBLIC_KEY='.$keys['publicKey']);
    $this->line('BROWSER_PUSH_VAPID_PRIVATE_KEY='.$keys['privateKey']);
    $this->line('BROWSER_PUSH_VAPID_SUBJECT=mailto:admin@edugames.uz');

    return Command::SUCCESS;
})->purpose('Generate VAPID keys for browser push notifications.');

Artisan::command('billing:expire-pending', function (CheckoutService $checkout) {
    $count = $checkout->expirePendingIntents();

    $this->info("Expired {$count} pending payment intents.");
})->purpose('Mark payment intents pending longer than the configured TTL as expired.');

Artisan::command('billing:charge-renewals', function (CheckoutService $checkout) {
    if (! $checkout->cardTokenGateway()->recurringEnabled()) {
        $this->info('Recurring billing is disabled; nothing to charge.');

        return Command::SUCCESS;
    }

    $due = $checkout->subscriptionsDueForRenewal();
    $charged = 0;
    $failed = 0;

    foreach ($due as $subscription) {
        try {
            $checkout->chargeRenewal($subscription) ? $charged++ : $failed++;
        } catch (\Throwable $exception) {
            $failed++;
            report($exception);
        }
    }

    $this->info("Renewals — charged: {$charged}, skipped/failed: {$failed}, due: {$due->count()}.");

    return Command::SUCCESS;
})->purpose('Auto-charge saved cards for subscriptions due to renew (Click card token).');

Artisan::command('billing:reconcile-card-charges', function (CheckoutService $checkout) {
    $counts = $checkout->reconcilePendingCardCharges();

    $this->info("Card charges — paid: {$counts['paid']}, failed: {$counts['failed']}, pending: {$counts['pending']}.");

    return Command::SUCCESS;
})->purpose('Resolve Click card charges whose outcome was unknown when they were sent.');

Artisan::command('billing:sweep-pending-cards {--minutes=}', function (CheckoutService $checkout) {
    $minutes = (int) ($this->option('minutes') ?: config('edugames.payments.click.recurring_pending_ttl_minutes', 60));
    $swept = $checkout->sweepUnverifiedCards($minutes);

    $this->info("Removed {$swept} unverified saved cards older than {$minutes} minutes.");

    return Command::SUCCESS;
})->purpose('Delete cards whose SMS verification was abandoned, here and at the provider.');

Artisan::command('billing:retry-provider-cancellations', function (\App\Services\Billing\ProviderCancellationService $cancellations) {
    $count = $cancellations->retryOverdue();

    $this->info("Queued {$count} unconfirmed provider cancellations.");
})->purpose('Queue provider cancellations still unconfirmed a day after they were requested.');

Artisan::command('billing:settle-deferred-webhooks', function (\App\Services\Billing\Webhooks\LemonSqueezyWebhookService $webhooks) {
    $counts = $webhooks->settleDeferredEvents();

    $this->info("Deferred webhooks — settled: {$counts['settled']}, pending: {$counts['pending']}, alerted: {$counts['alerted']}.");
})->purpose('Finish webhook deliveries that were asked to retry and alert on the ones left unfinished.');

Artisan::command('billing:reconcile-stale-refunds {--minutes=30}', function (\App\Services\Billing\RefundService $refunds) {
    $minutes = max(1, (int) $this->option('minutes'));
    $count = $refunds->reconcileStaleProcessing($minutes);

    $this->info("Moved {$count} stale processing refunds to manual review.");
})->purpose('Flag refunds stuck in processing (possible provider success without local finalize) for manual review.');

Artisan::command('billing:check-invariants {--minutes=30}', function (BillingInvariantMonitor $monitor) {
    $startedAt = hrtime(true);

    try {
        $snapshot = $monitor->snapshot(max(1, (int) $this->option('minutes')));
    } catch (\Throwable $exception) {
        \Illuminate\Support\Facades\Log::error('billing.invariant.check_failed', [
            'checked_at' => now()->toIso8601String(),
            'duration_ms' => (int) round((hrtime(true) - $startedAt) / 1_000_000),
            'error_type' => $exception::class,
        ]);
        report($exception);

        return Command::FAILURE;
    }

    $violations = array_filter(
        $snapshot,
        fn (int $value, string $key): bool => $value > 0 && $key !== 'manual_review_oldest_age_seconds',
        ARRAY_FILTER_USE_BOTH,
    );

    $events = app(\App\Services\Billing\PaymentEventRecorder::class);

    foreach ($violations as $invariant => $count) {
        \Illuminate\Support\Facades\Log::error('billing.invariant.violation', [
            'invariant' => $invariant,
            'count' => $count,
            'manual_review_oldest_age_seconds' => $snapshot['manual_review_oldest_age_seconds'],
        ]);
        $events->record(
            \App\Models\PaymentEvent::INVARIANT_VIOLATION,
            \App\Models\PaymentEvent::SEVERITY_ERROR,
            externalId: $invariant,
            context: [
                'invariant' => $invariant,
                'count' => $count,
                'manual_review_oldest_age_seconds' => $snapshot['manual_review_oldest_age_seconds'],
            ],
        );
    }

    \Illuminate\Support\Facades\Log::info('billing.invariant.check_completed', [
        'checked_at' => now()->toIso8601String(),
        'duration_ms' => (int) round((hrtime(true) - $startedAt) / 1_000_000),
        'status' => $violations === [] ? 'healthy' : 'violations',
        'violation_type_count' => count($violations),
        'violation_record_count' => array_sum($violations),
    ]);

    $this->info('Billing invariants checked: '.count($violations).' violation type(s).');

    return $violations === [] ? Command::SUCCESS : Command::FAILURE;
})->purpose('Check payment/refund invariants and fail for monitoring when divergence exists.');

Artisan::command('auth:prune-verification-codes', function () {
    $deleted = AuthVerificationCode::where('expires_at', '<', now()->subDays(7))->delete();
    $this->info("Pruned {$deleted} expired verification codes.");
})->purpose('Remove expired and consumed verification codes older than 7 days.');

Artisan::command('billing:seed-fake-success {email} {--plan=premium} {--provider=manual_test} {--deliver-now=1}', function (CheckoutService $checkout) {
    if (config('app.env') === 'production' && ! (bool) config('edugames.payments.allow_fake_seeding', false)) {
        $this->error('Fake payment seeding is disabled in production.');

        return Command::FAILURE;
    }

    $email = strtolower(trim((string) $this->argument('email')));
    $planCode = strtolower(trim((string) $this->option('plan')));
    $providerCode = strtolower(trim((string) $this->option('provider')));
    $deliverNow = filter_var($this->option('deliver-now'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    $deliverNow = $deliverNow ?? true;

    if (isset(CheckoutService::PROVIDERS[$providerCode])) {
        $this->error("Provider [{$providerCode}] is a live checkout rail and cannot be seeded.");

        return Command::FAILURE;
    }

    $user = User::query()->where('email', $email)->first();
    if (! $user) {
        $this->error("User not found for {$email}.");

        return Command::FAILURE;
    }

    $plan = Plan::query()->where('code', $planCode)->first();
    if (! $plan) {
        $this->error("Plan [{$planCode}] not found.");

        return Command::FAILURE;
    }

    $provider = PaymentProvider::query()->firstOrCreate(
        ['code' => $providerCode],
        [
            'name' => Str::headline(str_replace('_', ' ', $providerCode)),
            'is_active' => false,
        ],
    );

    if ($deliverNow) {
        config(['queue.default' => 'sync']);
    }

    config(['broadcasting.default' => 'null']);

    $intent = DB::transaction(function () use ($user, $plan, $provider): PaymentIntent {
        $intentPublicId = (string) Str::ulid();
        $paymentPublicId = (string) Str::ulid();

        $intent = PaymentIntent::query()->create([
            'public_id' => $intentPublicId,
            'user_id' => $user->getKey(),
            'plan_id' => $plan->getKey(),
            'provider_id' => $provider->getKey(),
            'amount_minor' => $plan->price_minor,
            'currency' => $plan->currency ?: 'UZS',
            'status' => 'pending',
            'metadata' => [
                'manual_seed' => true,
                'payment_public_id' => $paymentPublicId,
                'plan_code' => $plan->code,
                'provider_code' => $provider->code,
            ],
            'expires_at' => now()->addHour(),
            'confirmed_at' => null,
        ]);

        Payment::query()->create([
            'public_id' => $paymentPublicId,
            'user_id' => $user->getKey(),
            'plan_id' => $plan->getKey(),
            'payment_intent_id' => $intent->getKey(),
            'provider_id' => $provider->getKey(),
            'amount_minor' => $plan->price_minor,
            'currency' => $plan->currency ?: 'UZS',
            'status' => 'pending',
            'note' => 'Manually seeded successful payment.',
        ]);

        return $intent;
    });

    $externalId = 'manual-seed-'.strtolower((string) Str::ulid());
    $paidIntent = $checkout->confirmPaid($intent, $externalId, [
        'source' => 'manual_seed',
        'seeded_by' => 'artisan',
        'seeded_at' => now()->toIso8601String(),
    ]);

    $payment = $paidIntent->fresh(['payment', 'user', 'plan'])->payment;

    $this->info(sprintf(
        'Created paid payment %s for %s on %s.',
        (string) ($payment?->public_id ?? 'unknown'),
        $email,
        $plan->code,
    ));

    return Command::SUCCESS;
})->purpose('Create a fake successful payment using the normal paid-flow side effects.');
