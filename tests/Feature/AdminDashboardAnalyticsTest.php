<?php

use App\Enums\SubscriptionStatus;
use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\DailyGameStat;
use App\Models\DailyUserActivityStat;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\GameContentService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function dashboardService(): AdminDashboardAnalyticsService
{
    return app(AdminDashboardAnalyticsService::class);
}

function dashboardPlan(string $code): Plan
{
    return Plan::query()->where('code', $code)->firstOrFail();
}

function dashboardSubscribe(User $user, string $planCode, string $status = 'active', ?string $endsAt = '+1 month'): Subscription
{
    $ends = $endsAt === null ? null : now()->parse($endsAt);

    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => dashboardPlan($planCode)->getKey(),
        'status' => $status,
        'source' => 'payment',
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => $ends,
        'starts_at' => now()->subDay(),
        'ends_at' => $ends,
    ]);
}

function dashboardPay(User $user, array $overrides = []): Payment
{
    static $sequence = 0;
    $sequence++;

    return Payment::query()->create(array_merge([
        'public_id' => 'PAY-DASH-'.$sequence,
        'user_id' => $user->getKey(),
        'amount_minor' => 100_000,
        'currency' => 'UZS',
        'status' => 'paid',
        'is_synthetic' => false,
    ], $overrides));
}

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlansSeeder::class);

    // Pending counts live in a shared Redis DB that other tests write to; pin
    // them to zero so free-game totals depend only on the seeded database rows.
    $this->partialMock(DailyAnalyticsService::class, function ($mock): void {
        $mock->shouldReceive('pendingFreeGamePlaysByDate')->andReturn(['available' => true, 'days' => []]);
    });

    $this->superadmin = User::factory()->create();
    $this->superadmin->assignRole(config('admin.roles.superadmin'));

    $this->staff = User::factory()->admin()->create();
});

it('counts only non-admin users and hides the admin count from non-superadmins', function (): void {
    User::factory()->count(3)->create();

    $asSuperadmin = dashboardService()->users($this->superadmin);

    expect($asSuperadmin['users_total'])->toBe(3)
        ->and($asSuperadmin['admin_users'])->toBe(2);

    expect(dashboardService()->users($this->staff)['admin_users'])->toBeNull();
});

it('excludes soft-deleted users from the eligible population', function (): void {
    User::factory()->count(2)->create();
    User::factory()->create()->delete();

    expect(dashboardService()->users($this->superadmin)['users_total'])->toBe(2);
});

it('classifies each user into exactly one mutually exclusive subscription segment', function (): void {
    $paid = User::factory()->create();
    dashboardSubscribe($paid, 'vip');

    $gifted = User::factory()->create();
    dashboardSubscribe($gifted, 'gift');

    $expired = User::factory()->create();
    dashboardSubscribe($expired, 'plus', 'expired', '-1 day');

    $free = User::factory()->create();
    dashboardSubscribe($free, 'free');

    $never = User::factory()->create();

    $result = dashboardService()->subscriptions($this->superadmin);

    expect($result['active_paid'])->toBe(1)
        ->and($result['gift'])->toBe(1)
        ->and($result['expired'])->toBe(1)
        ->and($result['free'])->toBe(2)
        ->and($result['active_access_total'])->toBe(2)
        ->and($result['eligible_total'])->toBe(5)
        ->and($result['active_paid'] + $result['gift'] + $result['expired'] + $result['free'])
        ->toBe($result['eligible_total']);

    expect(array_sum($result['plans']))->toBe($result['eligible_total']);
    expect($never)->not->toBeNull();
});

it('counts a user with several historical subscriptions only once and prefers the longest current term', function (): void {
    $user = User::factory()->create();
    dashboardSubscribe($user, 'free');
    dashboardSubscribe($user, 'plus', 'expired', '-2 months');
    dashboardSubscribe($user, 'vip');

    $result = dashboardService()->subscriptions($this->superadmin);

    expect($result['active_paid'])->toBe(1)
        ->and($result['eligible_total'])->toBe(1)
        ->and($result['plans']['vip'])->toBe(1)
        ->and($result['plans']['plus'] ?? 0)->toBe(0);
});

it('falls back to ends_at only when the current period is absent', function (): void {
    $current = User::factory()->create();
    Subscription::query()->create([
        'user_id' => $current->getKey(),
        'plan_id' => dashboardPlan('premium')->getKey(),
        'status' => SubscriptionStatus::Active,
        'source' => 'payment',
        'current_period_ends_at' => null,
        'ends_at' => now()->addMonth(),
    ]);

    $lapsed = User::factory()->create();
    Subscription::query()->create([
        'user_id' => $lapsed->getKey(),
        'plan_id' => dashboardPlan('premium')->getKey(),
        'status' => SubscriptionStatus::Active,
        'source' => 'payment',
        'current_period_ends_at' => null,
        'ends_at' => now()->subDay(),
    ]);

    $result = dashboardService()->subscriptions($this->superadmin);

    expect($result['active_paid'])->toBe(1)
        ->and($result['expired'])->toBe(1);
});

it('prefers the longest remaining term when ends_at is null on the current-period row', function (): void {
    $user = User::factory()->create();
    dashboardSubscribe($user, 'free');
    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => dashboardPlan('vip')->getKey(),
        'status' => SubscriptionStatus::Active,
        'source' => 'payment',
        'current_period_ends_at' => now()->addYear(),
        'ends_at' => null,
    ]);

    $result = dashboardService()->subscriptions($this->superadmin);

    expect($result['active_paid'])->toBe(1)
        ->and($result['plans']['vip'])->toBe(1);
});

it('excludes synthetic and refunded payments from confirmed net paid volume', function (): void {
    $user = User::factory()->create();
    dashboardPay($user, ['amount_minor' => 500_000]);
    dashboardPay($user, ['amount_minor' => 900_000, 'is_synthetic' => true]);
    dashboardPay($user, ['amount_minor' => 700_000, 'status' => 'refunded']);
    dashboardPay($user, ['amount_minor' => 300_000, 'status' => 'pending']);

    $sales = dashboardService()->sales($this->superadmin, 'UZS');

    expect($sales['total_amount_minor'])->toBe(500_000)
        ->and($sales['total_count'])->toBe(1);
});

it('excludes soft-deleted payments', function (): void {
    $user = User::factory()->create();
    dashboardPay($user, ['amount_minor' => 500_000]);
    dashboardPay($user, ['amount_minor' => 400_000])->delete();

    expect(dashboardService()->sales($this->superadmin, 'UZS')['total_amount_minor'])->toBe(500_000);
});

it('never sums amounts across currencies', function (): void {
    $user = User::factory()->create();
    dashboardPay($user, ['amount_minor' => 500_000, 'currency' => 'UZS']);
    dashboardPay($user, ['amount_minor' => 100_000, 'currency' => 'USD']);

    expect(dashboardService()->sales($this->superadmin, 'UZS')['total_amount_minor'])->toBe(500_000)
        ->and(dashboardService()->sales($this->superadmin, 'USD')['total_amount_minor'])->toBe(100_000);
});

it('excludes staff payments and staff subscriptions from a non-superadmin actor', function (): void {
    $regular = User::factory()->create();
    dashboardPay($regular, ['amount_minor' => 500_000]);
    dashboardPay($this->superadmin, ['amount_minor' => 900_000]);

    expect(dashboardService()->sales($this->staff, 'UZS')['total_amount_minor'])->toBe(500_000)
        ->and(dashboardService()->sales($this->superadmin, 'UZS')['total_amount_minor'])->toBe(1_400_000);
});

it('uses application timezone and a Monday week start for registrations', function (): void {
    $this->travelTo(now()->parse('2026-07-16 10:00:00', config('app.timezone')));

    User::factory()->create(['created_at' => now()->parse('2026-07-16 00:00:00')]);
    User::factory()->create(['created_at' => now()->parse('2026-07-13 00:00:00')]);
    User::factory()->create(['created_at' => now()->parse('2026-07-12 23:59:59')]);
    User::factory()->create(['created_at' => now()->parse('2026-06-30 12:00:00')]);

    $result = dashboardService()->registrations($this->superadmin);

    expect($result['today'])->toBe(1)
        ->and($result['week'])->toBe(2)
        ->and($result['month'])->toBe(3);
});

/**
 * Regression: the questions KPI originally counted online_quiz_questions and
 * reported 0 while thousands of content_items existed. The game engine and the
 * online quiz are separate products with separate tables.
 */
it('counts game questions from content_items, not from the online quiz', function (): void {
    $owner = User::factory()->create();

    $gameSet = ContentSet::query()->forceCreate([
        'public_id' => 'CS-DASH-1',
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'type' => GameContentService::SET_TYPE,
        'title' => 'Game set',
        'visibility' => 'private',
        'status' => 'draft',
    ]);

    foreach (range(1, 3) as $i) {
        ContentItem::query()->forceCreate([
            'set_id' => $gameSet->getKey(),
            'type' => 'question',
            'prompt' => "Q$i",
        ]);
    }

    // A non-game set and its items must not leak into the KPI.
    $otherSet = ContentSet::query()->forceCreate([
        'public_id' => 'CS-DASH-2',
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'type' => 'something_else',
        'title' => 'Other',
        'visibility' => 'private',
        'status' => 'draft',
    ]);
    ContentItem::query()->forceCreate([
        'set_id' => $otherSet->getKey(),
        'type' => 'question',
        'prompt' => 'Not a game question',
    ]);

    $content = dashboardService()->content($this->superadmin);

    expect($content['questions'])->toBe(3)
        ->and($content['sets'])->toBe(1)
        ->and($content['quiz_questions'])->toBe(0)
        ->and($content['quiz_sets'])->toBe(0);
});

it('drops a soft-deleted game set and its questions from the content KPI', function (): void {
    $owner = User::factory()->create();

    $set = ContentSet::query()->forceCreate([
        'public_id' => 'CS-DASH-3',
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'type' => GameContentService::SET_TYPE,
        'title' => 'Deleted set',
        'visibility' => 'private',
        'status' => 'draft',
    ]);
    ContentItem::query()->forceCreate([
        'set_id' => $set->getKey(),
        'type' => 'question',
        'prompt' => 'Q',
    ]);

    $set->delete();

    $content = dashboardService()->content($this->superadmin);

    expect($content['questions'])->toBe(0)
        ->and($content['sets'])->toBe(0);
});

it('partitions game sets and questions by their primary game', function (): void {
    $owner = User::factory()->create();

    $make = function (string $title, ?string $gameKey, int $items) use ($owner): void {
        static $n = 0;
        $n++;

        $set = ContentSet::query()->forceCreate([
            'public_id' => 'CS-GAME-'.$n,
            'uuid' => (string) Str::uuid(),
            'owner_id' => $owner->getKey(),
            'type' => GameContentService::SET_TYPE,
            'title' => $title,
            'visibility' => 'private',
            'status' => 'published',
            'config' => $gameKey === null ? [] : ['game_key' => $gameKey],
        ]);

        foreach (range(1, $items) as $i) {
            ContentItem::query()->forceCreate([
                'set_id' => $set->getKey(),
                'type' => 'question',
                'prompt' => "Q$i",
            ]);
        }
    };

    $make('Baraban set', 'baraban', 4);
    $make('Jeopardy set', 'jeopardy', 2);
    // A legacy row with no game_key is served as tug_of_war by the hub.
    $make('Legacy set', null, 3);

    $rows = collect(dashboardService()->contentByGame($this->superadmin))->keyBy('key');

    expect($rows['baraban']['sets'])->toBe(1)
        ->and($rows['baraban']['questions'])->toBe(4)
        ->and($rows['jeopardy']['sets'])->toBe(1)
        ->and($rows['jeopardy']['questions'])->toBe(2)
        ->and($rows['tug_of_war']['sets'])->toBe(1)
        ->and($rows['tug_of_war']['questions'])->toBe(3)
        ->and($rows['match_pairs']['sets'])->toBe(0);

    // It is a partition: rows reconcile to the content KPI.
    $content = dashboardService()->content($this->superadmin);
    expect($rows->sum('sets'))->toBe($content['sets'])
        ->and($rows->sum('questions'))->toBe($content['questions']);
});

it('counts only signed-in users for DAU and MAU', function (): void {
    $this->travelTo(now()->parse('2026-07-16 10:00:00', config('app.timezone')));

    $a = User::factory()->create();
    $b = User::factory()->create();

    $activity = function (?User $user, string $date, string $event): void {
        DailyUserActivityStat::query()->create([
            'stat_date' => $date,
            'actor_key' => $user ? 'u:'.$user->getKey() : 'guest',
            'user_id' => $user?->getKey(),
            'event_key' => $event,
            'context_key' => '',
            'total_count' => 1,
        ]);
    };

    $activity($a, '2026-07-16', 'login_success');
    $activity($a, '2026-07-16', 'gameplay_start');
    $activity($b, '2026-07-01', 'login_success');
    $activity(null, '2026-07-16', 'login_failure');

    $engagement = dashboardService()->engagement($this->superadmin);

    expect($engagement['dau'])->toBe(1)
        ->and($engagement['mau'])->toBe(2)
        ->and($engagement['stickiness'])->toBe(50.0);
});

it('normalises every paid plan to a month for MRR and excludes free and gift', function (): void {
    $monthly = User::factory()->create();
    dashboardSubscribe($monthly, 'plus');

    $yearly = User::factory()->create();
    dashboardSubscribe($yearly, 'vip', 'active', '+1 year');

    $gifted = User::factory()->create();
    dashboardSubscribe($gifted, 'gift');

    $free = User::factory()->create();
    dashboardSubscribe($free, 'free');

    $result = dashboardService()->recurringRevenue($this->superadmin, 'UZS');

    // PLUS 48 000/month + VIP 259 000/12 months.
    $expected = 4_800_000 + intdiv(25_900_000, 12);

    expect($result['payers'])->toBe(2)
        ->and($result['mrr_minor'])->toBe($expected)
        ->and($result['arr_minor'])->toBe($expected * 12)
        // Per PAYING user, not per user: the free and gifted accounts above are
        // not in the divisor.
        ->and($result['arppu_minor'])->toBe((int) round($expected / 2));
});

it('counts a user once in MRR when a free subscription runs alongside a paid one', function (): void {
    $user = User::factory()->create();
    dashboardSubscribe($user, 'free');
    dashboardSubscribe($user, 'vip', 'active', '+1 year');

    $result = dashboardService()->recurringRevenue($this->superadmin, 'UZS');

    expect($result['payers'])->toBe(1)
        ->and($result['mrr_minor'])->toBe(intdiv(25_900_000, 12));
});

it('builds a queue only for a domain the actor may see', function (): void {
    // Only admin.access: panel entry, no domain permission.
    $bare = User::factory()->create();
    $bare->givePermissionTo(config('admin.permissions.admin_access'));

    expect(dashboardService()->queues($bare->fresh()))->toBe([]);

    $payments = User::factory()->create();
    $payments->givePermissionTo(config('admin.permissions.admin_access'));
    $payments->givePermissionTo(config('admin.permissions.payments_view'));

    expect(array_column(dashboardService()->queues($payments->fresh()), 'key'))->toBe(['refunds']);

    // The seeded admin role holds withdrawals, support and payments.
    expect(array_column(dashboardService()->queues($this->staff), 'key'))
        ->toBe(['withdrawals', 'support', 'refunds']);
});

it('counts only the tickets waiting on staff in the support queue', function (): void {
    $open = [
        SupportTicket::STATUS_NEW,
        SupportTicket::STATUS_IN_REVIEW,
    ];
    $all = array_merge($open, [
        SupportTicket::STATUS_WAITING_USER,
        SupportTicket::STATUS_ANSWERED,
        SupportTicket::STATUS_RESOLVED,
        SupportTicket::STATUS_CLOSED,
        SupportTicket::STATUS_REJECTED,
    ]);

    foreach ($all as $index => $status) {
        $ticket = SupportTicket::query()->create([
            'public_id' => 'dash-queue-'.$index,
            'user_id' => User::factory()->create()->getKey(),
            'category' => SupportTicket::CATEGORY_TECHNICAL,
            'subject' => 'Queue '.$status,
            'status' => $status,
            'locale' => 'uz',
            'last_message_at' => now(),
        ]);
        $ticket->forceFill(['created_at' => now()->subDays(10 - $index)->subSeconds($index)])->saveQuietly();
    }

    $support = collect(dashboardService()->queues($this->staff))->firstWhere('key', 'support');

    expect($support['count'])->toBe(count($open))
        ->and($support['oldest_days'])->toBe(10);
});

it('rejects an unknown payment period instead of silently broadening the range', function (): void {
    expect(fn () => dashboardService()->paymentDynamics($this->superadmin, "7d' OR 1=1--", 'UZS'))
        ->toThrow(InvalidArgumentException::class);

    expect(dashboardService()->canonicalPeriod("30d' OR 1=1--"))->toBe('7d')
        ->and(dashboardService()->canonicalPeriod('180d'))->toBe('180d');
});

it('falls back to the aggregate scope for an unknown game key', function (): void {
    expect(dashboardService()->canonicalGameKey('colors'))->toBe('colors')
        ->and(dashboardService()->canonicalGameKey("colors'; DROP TABLE users--"))->toBe('all')
        ->and(dashboardService()->canonicalGameRange('weekly'))->toBe('weekly')
        ->and(dashboardService()->canonicalGameRange('../../etc'))->toBe('daily');
});

/**
 * Owner decision: tug-of-war is a dashboard free game in every context, so the
 * legacy free_game tug_of_war history stays comparable with the new demo and
 * content_set plays. Other legacy keys stay out of the selector and the total.
 */
it('counts tug-of-war in the selector and the aggregate but keeps other legacy keys out', function (): void {
    foreach (['colors', 'tug_of_war', 'routing_algorithm'] as $key) {
        DailyGameStat::query()->create([
            'game_context' => DailyAnalyticsService::CONTEXT_FREE_GAME,
            'game_key' => $key,
            'subject_key' => '',
            'stat_date' => now()->subDay()->toDateString(),
            'plays_count' => 5,
        ]);
    }

    expect(dashboardService()->freeGameKeys())
        ->toBe(['colors', 'flags', 'memory', 'mental-arithmetic', 'tug_of_war'])
        ->and(dashboardService()->canonicalGameKey('tug_of_war'))->toBe('tug_of_war')
        ->and(dashboardService()->canonicalGameKey('routing_algorithm'))->toBe('all');

    expect(dashboardService()->freeGames($this->superadmin, 'all', 'daily')['total'])->toBe(10);
});

it('sums tug-of-war plays per date across the legacy, demo and content set contexts', function (): void {
    $this->travelTo(now()->parse('2026-10-09 10:00:00', config('app.timezone')));

    $rows = [
        [DailyAnalyticsService::CONTEXT_FREE_GAME, 'tug_of_war', '', '2026-10-07', 14],
        [DailyAnalyticsService::CONTEXT_DEMO, 'tug_of_war', 'math', '2026-10-08', 7],
        [DailyAnalyticsService::CONTEXT_DEMO, 'tug_of_war', 'english', '2026-10-08', 3],
        [DailyAnalyticsService::CONTEXT_CONTENT_SET, 'tug_of_war', '42', '2026-10-08', 5],
        [DailyAnalyticsService::CONTEXT_FREE_GAME, 'colors', '', '2026-10-08', 4],
        [DailyAnalyticsService::CONTEXT_DEMO, 'colors', 'math', '2026-10-08', 50],
        [DailyAnalyticsService::CONTEXT_PAGE, 'tug_of_war', '', '2026-10-08', 90],
    ];

    foreach ($rows as [$context, $game, $subject, $date, $plays]) {
        DailyGameStat::query()->create([
            'game_context' => $context,
            'game_key' => $game,
            'subject_key' => $subject,
            'stat_date' => $date,
            'plays_count' => $plays,
        ]);
    }

    $this->partialMock(DailyAnalyticsService::class, function ($mock): void {
        $mock->shouldReceive('pendingFreeGamePlaysByDate')
            ->andReturnUsing(fn (array $keys, string $extraGame, array $contexts): array => [
                'available' => true,
                'days' => $extraGame === 'tug_of_war' && $contexts === [
                    DailyAnalyticsService::CONTEXT_FREE_GAME,
                    DailyAnalyticsService::CONTEXT_DEMO,
                    DailyAnalyticsService::CONTEXT_CONTENT_SET,
                ] ? [now(config('app.timezone'))->toDateString() => 6] : [],
            ]);
    });

    $tug = dashboardService()->freeGames($this->superadmin, 'tug_of_war', 'daily');

    expect(array_slice($tug['values'], -3))->toBe([14, 15, 6])
        ->and($tug['total'])->toBe(35)
        ->and($tug['today'])->toBe(6)
        ->and($tug['persisted_through'])->toBe('2026-10-08');

    $all = dashboardService()->freeGames($this->superadmin, 'all', 'daily');

    expect(array_slice($all['values'], -3))->toBe([14, 19, 6])
        ->and($all['total'])->toBe(39);

    expect(dashboardService()->freeGames($this->superadmin, 'colors', 'daily')['total'])->toBe(4);
});

it('groups and zero-fills free game series without exposing identity data', function (): void {
    $this->travelTo(now()->parse('2026-07-16 10:00:00', config('app.timezone')));

    DailyGameStat::query()->create([
        'game_context' => DailyAnalyticsService::CONTEXT_FREE_GAME,
        'game_key' => 'colors',
        'subject_key' => '',
        'stat_date' => '2026-07-15',
        'plays_count' => 4,
    ]);
    DailyGameStat::query()->create([
        'game_context' => DailyAnalyticsService::CONTEXT_FREE_GAME,
        'game_key' => 'flags',
        'subject_key' => '',
        'stat_date' => '2026-07-15',
        'plays_count' => 6,
    ]);
    DailyGameStat::query()->create([
        'game_context' => DailyAnalyticsService::CONTEXT_DEMO,
        'game_key' => 'colors',
        'subject_key' => '',
        'stat_date' => '2026-07-15',
        'plays_count' => 99,
    ]);

    $all = dashboardService()->freeGames($this->superadmin, 'all', 'daily');

    expect($all['values'])->toHaveCount(7)
        ->and($all['total'])->toBe(10)
        ->and($all['peak_value'])->toBe(10)
        ->and($all['last_played_on'])->toBe('2026-07-15')
        ->and(array_sum($all['values']))->toBe(10);

    $colors = dashboardService()->freeGames($this->superadmin, 'colors', 'daily');
    expect($colors['total'])->toBe(4);

    expect(json_encode($all))->not->toContain('actor_key')
        ->and(json_encode($all))->not->toContain('user_id')
        ->and(json_encode($all))->not->toContain('content_set_id');
});

it('builds eight weekly buckets and thirty daily buckets', function (): void {
    expect(dashboardService()->freeGames($this->superadmin, 'all', 'weekly')['values'])->toHaveCount(8)
        ->and(dashboardService()->freeGames($this->superadmin, 'all', 'monthly')['values'])->toHaveCount(30);
});

it('separates cache entries by visibility scope, currency, period and game key', function (): void {
    $regular = User::factory()->create();
    dashboardPay($regular, ['amount_minor' => 500_000]);
    dashboardPay($this->superadmin, ['amount_minor' => 900_000]);

    $staffFirst = dashboardService()->sales($this->staff, 'UZS')['total_amount_minor'];
    $superadminSecond = dashboardService()->sales($this->superadmin, 'UZS')['total_amount_minor'];

    expect($staffFirst)->toBe(500_000)
        ->and($superadminSecond)->toBe(1_400_000);
});

it('reports an empty dashboard without fabricating data', function (): void {
    $subscriptions = dashboardService()->subscriptions($this->superadmin);
    $games = dashboardService()->freeGames($this->superadmin, 'all', 'daily');

    expect($subscriptions['eligible_total'])->toBe(0)
        ->and($subscriptions['active_access_total'])->toBe(0)
        ->and($subscriptions['has_unknown_plans'])->toBeFalse()
        ->and($games['total'])->toBe(0)
        ->and($games['peak_label'])->toBeNull()
        ->and($games['last_played_on'])->toBeNull()
        ->and(dashboardService()->users($this->superadmin)['users_total'])->toBe(0);
});

// ---------------------------------------------------------------------
// Checkout funnel
// ---------------------------------------------------------------------

function dashboardEvent(?User $user, string $date, string $event): void
{
    DailyUserActivityStat::query()->create([
        'stat_date' => $date,
        'actor_key' => $user ? 'u:'.$user->getKey() : 'guest',
        'user_id' => $user?->getKey(),
        'event_key' => $event,
        'context_key' => '',
        'total_count' => 1,
    ]);
}

it('counts each funnel step by membership so the series can only decrease', function (): void {
    $this->travelTo(now()->parse('2026-07-16 10:00:00', config('app.timezone')));

    $paid = User::factory()->create();
    dashboardEvent($paid, '2026-07-10', DailyAnalyticsService::EVENT_CHECKOUT_VIEWED);
    dashboardEvent($paid, '2026-07-10', DailyAnalyticsService::EVENT_CHECKOUT_START);
    dashboardEvent($paid, '2026-07-11', DailyAnalyticsService::EVENT_PAYMENT_SUCCESS);

    $started = User::factory()->create();
    dashboardEvent($started, '2026-07-12', DailyAnalyticsService::EVENT_CHECKOUT_VIEWED);
    dashboardEvent($started, '2026-07-12', DailyAnalyticsService::EVENT_CHECKOUT_START);

    $looked = User::factory()->create();
    dashboardEvent($looked, '2026-07-13', DailyAnalyticsService::EVENT_CHECKOUT_VIEWED);

    $funnel = dashboardService()->funnel($this->superadmin);
    $users = array_column($funnel['steps'], 'users', 'key');

    expect($users[DailyAnalyticsService::EVENT_CHECKOUT_VIEWED])->toBe(3)
        ->and($users[DailyAnalyticsService::EVENT_CHECKOUT_START])->toBe(2)
        ->and($users[DailyAnalyticsService::EVENT_PAYMENT_SUCCESS])->toBe(1)
        ->and($funnel['entered'])->toBe(3);

    $shares = array_column($funnel['steps'], 'share', 'key');
    expect($shares[DailyAnalyticsService::EVENT_CHECKOUT_VIEWED])->toBe(100.0)
        ->and($shares[DailyAnalyticsService::EVENT_PAYMENT_SUCCESS])->toBe(33.3);

    // Step-to-step: 2 of 3 entered, then 1 of those 2.
    $stepShares = array_column($funnel['steps'], 'step_share', 'key');
    expect($stepShares[DailyAnalyticsService::EVENT_CHECKOUT_START])->toBe(66.7)
        ->and($stepShares[DailyAnalyticsService::EVENT_PAYMENT_SUCCESS])->toBe(50.0);
});

it('never lets a funnel step exceed the step before it', function (): void {
    $this->travelTo(now()->parse('2026-07-16 10:00:00', config('app.timezone')));

    // Reached payment without ever hitting the checkout page: membership
    // semantics must not report 0 viewed and 1 paid.
    $direct = User::factory()->create();
    dashboardEvent($direct, '2026-07-14', DailyAnalyticsService::EVENT_PAYMENT_SUCCESS);

    $funnel = dashboardService()->funnel($this->superadmin);
    $users = array_column($funnel['steps'], 'users');

    expect($users)->toBe([0, 0, 0]);

    foreach ($funnel['steps'] as $step) {
        expect($step['share'])->toBeLessThanOrEqual(100.0)
            ->and($step['step_share'])->toBeLessThanOrEqual(100.0);
    }
});

it('excludes guests and events outside the funnel window', function (): void {
    $this->travelTo(now()->parse('2026-07-16 10:00:00', config('app.timezone')));

    dashboardEvent(null, '2026-07-15', DailyAnalyticsService::EVENT_CHECKOUT_VIEWED);

    $stale = User::factory()->create();
    dashboardEvent($stale, '2026-05-01', DailyAnalyticsService::EVENT_CHECKOUT_VIEWED);

    $today = User::factory()->create();
    dashboardEvent($today, '2026-07-16', DailyAnalyticsService::EVENT_CHECKOUT_VIEWED);

    // Today must be inside the window: stat_date is a date cast stored as a
    // datetime, so a bare 'Y-m-d' upper bound would drop it.
    expect(dashboardService()->funnel($this->superadmin)['entered'])->toBe(1);
});

it('keeps admin accounts out of the funnel', function (): void {
    $this->travelTo(now()->parse('2026-07-16 10:00:00', config('app.timezone')));

    dashboardEvent($this->staff, '2026-07-15', DailyAnalyticsService::EVENT_CHECKOUT_VIEWED);

    expect(dashboardService()->funnel($this->superadmin)['entered'])->toBe(0);
});

// ---------------------------------------------------------------------
// Top payers
// ---------------------------------------------------------------------

it('reports each payer\'s confirmed volume and payment count in one currency', function (): void {
    $big = User::factory()->create(['name' => 'Big spender']);
    dashboardPay($big, ['amount_minor' => 5_000_000]);
    dashboardPay($big, ['amount_minor' => 1_000_000]);

    $small = User::factory()->create(['name' => 'Small spender']);
    dashboardPay($small, ['amount_minor' => 2_000_000]);

    $rows = dashboardService()->topPayersQuery('UZS')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->name)->toBe('Big spender')
        ->and((int) $rows[0]->total_minor)->toBe(6_000_000)
        ->and((int) $rows[0]->payments_count)->toBe(2)
        ->and($rows[1]->name)->toBe('Small spender')
        ->and((int) $rows[1]->total_minor)->toBe(2_000_000);
});

it('ranks payers by the number of confirmed payments before their volume', function (): void {
    $frequent = User::factory()->create(['name' => 'Frequent payer']);
    foreach (range(1, 5) as $ignored) {
        dashboardPay($frequent, ['amount_minor' => 20_000]);
    }

    $large = User::factory()->create(['name' => 'Large payer']);
    dashboardPay($large, ['amount_minor' => 250_000]);
    dashboardPay($large, ['amount_minor' => 250_000]);

    $rows = dashboardService()->topPayersQuery('UZS')->get();

    expect($rows->pluck('name')->all())->toBe(['Frequent payer', 'Large payer'])
        ->and((int) $rows[0]->payments_count)->toBe(5)
        ->and((int) $rows[0]->total_minor)->toBe(100_000);
});

it('breaks a payment-count tie by volume and then by the latest payment', function (): void {
    $older = User::factory()->create(['name' => 'Older payer']);
    dashboardPay($older, ['amount_minor' => 50_000, 'paid_at' => '2026-10-01 10:00:00']);

    $newer = User::factory()->create(['name' => 'Newer payer']);
    dashboardPay($newer, ['amount_minor' => 50_000, 'paid_at' => '2026-10-05 10:00:00']);

    $richer = User::factory()->create(['name' => 'Richer payer']);
    dashboardPay($richer, ['amount_minor' => 90_000, 'paid_at' => '2026-09-01 10:00:00']);

    expect(dashboardService()->topPayersQuery('UZS')->get()->pluck('name')->all())
        ->toBe(['Richer payer', 'Newer payer', 'Older payer']);
});

it('neither counts nor dates a paid row that retained no money', function (): void {
    $payer = User::factory()->create(['name' => 'Payer']);
    dashboardPay($payer, ['amount_minor' => 30_000, 'paid_at' => '2026-10-01 10:00:00']);
    dashboardPay($payer, ['amount_minor' => 0, 'paid_at' => '2026-10-10 10:00:00']);

    $zeroOnly = User::factory()->create(['name' => 'Zero only']);
    dashboardPay($zeroOnly, ['amount_minor' => 0]);

    $rows = dashboardService()->topPayersQuery('UZS')->get();

    expect($rows->pluck('name')->all())->toBe(['Payer'])
        ->and((int) $rows[0]->payments_count)->toBe(1)
        ->and(substr((string) $rows[0]->last_paid_at, 0, 10))->toBe('2026-10-01');
});

it('dates a payer by paid_at rather than the row creation time', function (): void {
    $payer = User::factory()->create();
    $this->travelTo(now()->parse('2026-10-12 09:00:00'));
    dashboardPay($payer, ['amount_minor' => 30_000, 'paid_at' => '2026-10-03 10:00:00']);

    expect(substr((string) dashboardService()->topPayersQuery('UZS')->first()->last_paid_at, 0, 10))->toBe('2026-10-03');
});

it('excludes synthetic, unpaid, foreign-currency and admin rows from top payers', function (): void {
    $real = User::factory()->create();
    dashboardPay($real, ['amount_minor' => 1_000_000]);
    dashboardPay($real, ['amount_minor' => 9_000_000, 'is_synthetic' => true]);
    dashboardPay($real, ['amount_minor' => 9_000_000, 'status' => 'refunded']);
    dashboardPay($real, ['amount_minor' => 9_000_000, 'status' => 'pending']);
    dashboardPay($real, ['amount_minor' => 9_000_000, 'currency' => 'USD']);

    dashboardPay($this->staff, ['amount_minor' => 8_000_000]);

    $rows = dashboardService()->topPayersQuery('UZS')->get();

    expect($rows)->toHaveCount(1)
        ->and((int) $rows[0]->total_minor)->toBe(1_000_000);
});

it('honours the top payer limit', function (): void {
    foreach (range(1, 4) as $index) {
        dashboardPay(User::factory()->create(), ['amount_minor' => $index * 100_000]);
    }

    expect(dashboardService()->topPayersQuery('UZS', 2)->get())->toHaveCount(2);
});

it('reports yesterday as a closed window that never overlaps today', function (): void {
    $this->travelTo(now()->parse('2026-07-16 10:00:00', config('app.timezone')));

    User::factory()->create(['created_at' => now()->parse('2026-07-16 00:00:00')]);
    User::factory()->create(['created_at' => now()->parse('2026-07-15 23:59:59')]);
    User::factory()->create(['created_at' => now()->parse('2026-07-15 00:00:00')]);
    User::factory()->create(['created_at' => now()->parse('2026-07-14 23:59:59')]);

    $result = dashboardService()->registrations($this->superadmin);

    expect($result['today'])->toBe(1)
        ->and($result['yesterday'])->toBe(2);
});

it('buckets the registration trend by day for short periods and by month for long ones', function (): void {
    $this->travelTo(now()->parse('2026-07-16 10:00:00', config('app.timezone')));

    User::factory()->create(['created_at' => now()->parse('2026-07-16 09:00:00')]);
    User::factory()->create(['created_at' => now()->parse('2026-07-15 09:00:00')]);
    User::factory()->create(['created_at' => now()->parse('2026-06-02 09:00:00')]);

    $week = dashboardService()->registrationDynamics($this->superadmin, '7d');
    $quarter = dashboardService()->registrationDynamics($this->superadmin, '90d');

    expect($week['bucket'])->toBe('day')
        ->and($week['labels'])->toHaveCount(7)
        ->and($week['total'])->toBe(2)
        ->and($quarter['bucket'])->toBe('month')
        ->and($quarter['labels'])->toHaveCount(3)
        ->and($quarter['total'])->toBe(3);
});

it('refuses a registration trend period outside the allowlist', function (): void {
    expect(fn () => dashboardService()->registrationDynamics($this->superadmin, '42d'))
        ->toThrow(InvalidArgumentException::class);
});

/**
 * Regression: the monthly ranges close on the first day of the current month,
 * so the window was cut at that day's end and every payment made since the 1st
 * was missing from the 3, 6, 9 and 12-month charts.
 */
it('includes the whole current month in a month-bucketed payment trend', function (): void {
    $this->travelTo(now()->parse('2026-07-16 10:00:00', config('app.timezone')));

    $payer = User::factory()->create();
    dashboardPay($payer, ['created_at' => now()->parse('2026-07-16 09:00:00'), 'amount_minor' => 500_000]);
    dashboardPay($payer, ['created_at' => now()->parse('2026-06-10 09:00:00'), 'amount_minor' => 300_000]);

    $quarter = dashboardService()->paymentDynamics($this->superadmin, '90d', 'UZS');

    expect($quarter['bucket'])->toBe('month')
        ->and($quarter['total_count'])->toBe(2)
        ->and($quarter['total_amount'])->toEqual(8000);
});

it('reports pricing reach and refused checkout reasons beside the funnel', function (): void {
    $this->travelTo(now()->parse('2026-07-16 10:00:00', config('app.timezone')));

    $member = User::factory()->create();
    dashboardEvent($member, '2026-07-14', DailyAnalyticsService::EVENT_PRICING_VIEWED);
    dashboardEvent($member, '2026-07-15', DailyAnalyticsService::EVENT_PRICING_VIEWED);
    dashboardEvent($this->staff, '2026-07-15', DailyAnalyticsService::EVENT_PRICING_VIEWED);

    DailyUserActivityStat::query()->create([
        'stat_date' => '2026-07-15',
        'actor_key' => 'u:999999',
        'user_id' => null,
        'event_key' => DailyAnalyticsService::EVENT_PRICING_VIEWED,
        'context_key' => '',
        'total_count' => 100,
    ]);

    foreach (['2026-07-14' => 4, '2026-07-15' => 3, '2026-05-01' => 50] as $date => $views) {
        DailyUserActivityStat::query()->create([
            'stat_date' => $date,
            'actor_key' => 'guest',
            'user_id' => null,
            'event_key' => DailyAnalyticsService::EVENT_PRICING_VIEWED,
            'context_key' => '',
            'total_count' => $views,
        ]);
    }

    foreach ([
        [$member, 'submit:accept_renewal_terms', 2],
        [User::factory()->create(), 'submit:accept_renewal_terms', 1],
        [$member, 'card_request:card_number', 1],
        [$this->staff, 'submit:payment_method', 9],
    ] as [$user, $context, $total]) {
        DailyUserActivityStat::query()->create([
            'stat_date' => '2026-07-15',
            'actor_key' => 'u:'.$user->getKey(),
            'user_id' => $user->getKey(),
            'event_key' => DailyAnalyticsService::EVENT_CHECKOUT_REJECTED,
            'context_key' => $context,
            'total_count' => $total,
        ]);
    }

    $funnel = dashboardService()->funnel($this->superadmin);

    expect($funnel['pricing'])->toBe(['members' => 1, 'guest_views' => 7])
        ->and($funnel['counted_since'])->toBe('2026-05-01')
        ->and($funnel['rejections'])->toBe([
            'submit:accept_renewal_terms' => 3,
            'card_request:card_number' => 1,
        ]);
});

it('reports no counting start before any pricing or refusal row exists', function (): void {
    $this->travelTo(now()->parse('2026-07-16 10:00:00', config('app.timezone')));

    dashboardEvent(User::factory()->create(), '2026-07-15', DailyAnalyticsService::EVENT_CHECKOUT_VIEWED);

    expect(dashboardService()->funnel($this->superadmin)['counted_since'])->toBeNull();
});
