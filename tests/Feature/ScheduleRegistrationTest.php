<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;

/**
 * The recurring maintenance schedule is registered lazily via Artisan::starting
 * (bootstrap/app.php withSchedule). Running any console command triggers that
 * callback and populates the shared Schedule singleton.
 */
function scheduledEvents(): array
{
    Artisan::call('inspire');

    return app(Schedule::class)->events();
}

function findScheduledEvent(string $needle): ?Event
{
    foreach (scheduledEvents() as $event) {
        $identifier = (string) ($event->command ?? $event->description ?? '');

        if (str_contains($identifier, $needle)) {
            return $event;
        }
    }

    return null;
}

it('schedules every recurring maintenance task with the expected cron expression and overlap protection', function (string $needle, string $expression): void {
    $event = findScheduledEvent($needle);

    expect($event)->not->toBeNull("Scheduled task [{$needle}] is not registered.");
    expect($event->expression)->toBe($expression);
    expect($event->withoutOverlapping)->toBeTrue("Scheduled task [{$needle}] must run withoutOverlapping.");
})->with([
    'daily analytics flush' => ['analytics:flush-daily', '10 0 * * *'],
    'billing expire pending' => ['billing:expire-pending', '*/5 * * * *'],
    'billing subscription reminders' => ['billing:send-subscription-reminders', '0 9-20 * * *'],
    'billing charge renewals' => ['billing:charge-renewals', '0 8 * * *'],
    'billing deferred webhooks' => ['billing:settle-deferred-webhooks', '*/10 * * * *'],
    'billing provider cancellation retry' => ['billing:retry-provider-cancellations', '0 * * * *'],
    'billing stale refund reconciliation' => ['billing:reconcile-stale-refunds', '0 * * * *'],
    'billing invariant monitoring' => ['billing:check-invariants', '*/10 * * * *'],
    'lemon squeezy store currency probe' => ['billing:open-rail --check', '0 * * * *'],
    'organization licence maintenance' => ['organizations:maintain', '0 * * * *'],
    'organization product metrics' => ['organizations:metrics', '15 6 * * *'],
    'media prune temporary' => ['media:prune-temporary', '0 * * * *'],
    'media cdn state reconciliation' => ['media:reconcile-cdn-state --apply', '*/5 * * * *'],
    'game builder drafts prune' => ['games:prune-drafts', '15 3 * * *'],
    'guest ranking retention' => ['free-games:prune-rankings', '45 3 * * *'],
    'online game history retention' => ['games:prune-online-history', '55 3 * * *'],
    'quiz subject tombstone retention' => ['games:prune-quiz-subject-deletions', '50 3 * * *'],
    'ai support sweeper' => ['ai-support:sweep', '* * * * *'],
    'chess arena finalisation' => ['chess:finalize-arenas', '* * * * *'],
    'live session reconciliation' => ['live:reconcile', '* * * * *'],
    'ai support log retention' => ['ai-support:prune --apply', '10 4 * * *'],
    'ai material generation sweeper' => ['ai-materials:sweep', '* * * * *'],
    'ai material attempt retention' => ['ai-materials:prune --apply', '15 4 * * *'],
    'reading transcript retention' => ['reading:prune-probe-transcripts --apply', '35 4 * * *'],
    'verification code prune' => ['auth:prune-verification-codes', '0 0 * * *'],
    'consent identifier retention' => ['legal:scrub-consent-identifiers', '10 4 * * *'],
    'email suppression retention' => ['notifications:prune-email-suppressions', '25 4 * * *'],
    'search index rebuild' => ['search:rebuild', '30 3 * * *'],
    'scheduled publication indexing' => ['search:refresh-published', '*/5 * * * *'],
    'notification delivery dispatch' => ['notifications:dispatch-pending-deliveries', '*/5 * * * *'],
    'geoip database update' => ['geoip:update', '45 4 * * 3'],
    'media orphan prune' => ['media:prune-orphans', '30 4 1 * *'],
    'CDN media orphan report' => ['media:prune-orphans --disk=cdn', '40 4 1 * *'],
    'library event retention' => ['library:prune-events', '35 4 * * *'],
    'user country retention' => ['analytics:prune-user-country-stats --apply', '55 4 * * *'],
    'audit log retention' => ['audit:prune-user-logs', '5 4 * * *'],
    'login event retention' => ['auth:prune-login-events', '15 4 * * *'],
    'payment event retention' => ['billing:prune-payment-events', '20 4 * * *'],
    'premium offer retention' => ['billing:prune-premium-offers', '20 4 * * *'],
    'consent seal verification' => ['legal:verify-consents', '40 4 * * 1'],
    'unverified saved card sweep' => ['billing:sweep-pending-cards', '0 * * * *'],
    'card charge reconciliation' => ['billing:reconcile-card-charges', '*/5 * * * *'],
    'failed job retention' => ['queue:prune-failed --hours=720', '50 4 * * *'],
    'avatar cleanup ledger retention' => ['avatars:prune-cleanup-ledgers --apply', '0 5 * * *'],
    'e-mail domain verdict sweep' => ['mail:sweep-email-domains', '0 * * * *'],
    'verification reminders' => ['auth:send-verification-reminders', '0 * * * *'],
    'closed account erasure' => ['profile:erase-closed-accounts --apply', '45 4 * * *'],
    'contact message retention' => ['contact:prune-messages --apply', '30 4 * * *'],
]);

it('offers the subscription reminders every hour of the day window and never at night', function (): void {
    $event = findScheduledEvent('billing:send-subscription-reminders');
    $due = array_values(array_filter(range(0, 23), function (int $hour) use ($event): bool {
        $this->travelTo(now()->setTime($hour, 0));

        return $event->isDue(app());
    }));

    expect($due)->toBe([9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20]);
});

it('registers every scheduled task the application declares', function (): void {
    $registered = count(scheduledEvents());

    // Guards the dataset above against a task added without coverage.
    expect($registered)->toBe(48);
});

it('runs every scheduled media sweep as a report only', function (): void {
    $sweeps = array_filter(scheduledEvents(), fn (Event $event): bool => str_contains((string) $event->command, 'media:prune-orphans'));

    expect($sweeps)->toHaveCount(2);

    foreach ($sweeps as $event) {
        expect((string) $event->command)->not->toContain('--apply');
    }
});

/**
 * `2026-09-25-code-review.md` CR-02: `withoutOverlapping()` defaults to a 24-hour mutex, so a run
 * killed by a restart or an OOM held its lock for a day and every five-minute task after it
 * skipped silently. Each lock now expires within twice its own cadence, and never later than two
 * hours for a daily task.
 */
it('lets every overlap lock expire within twice its own cadence', function (): void {
    $cadenceMinutes = fn (string $expression): int => match (true) {
        str_starts_with($expression, '*/5 ') => 5,
        str_starts_with($expression, '*/10 ') => 10,
        str_starts_with($expression, '0 * ') => 60,
        default => 60,
    };

    $events = array_filter(scheduledEvents(), fn (Event $event): bool => $event->withoutOverlapping);

    expect($events)->not->toBeEmpty();

    foreach ($events as $event) {
        $cadence = $cadenceMinutes($event->expression);

        expect($event->expiresAt)->toBeLessThanOrEqual($cadence < 60 ? 2 * $cadence : 120, (string) $event->command);
    }
});
