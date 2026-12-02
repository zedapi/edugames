<?php

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Cache::flush();
});

/**
 * O-140: the free grant never expires, but `grant()` still writes a one-month period end.
 * The dashboard reads the plan, not that date: no days-left figure, no "valid until", no
 * progress bar — while a paid period keeps all three. The grant is aged 20 days so its
 * stored period end is a real, near date the old card would have counted down to.
 */
it('shows no countdown on the free grant and keeps it on a paid plan', function (string $planCode, bool $countdown): void {
    $user = User::factory()->create(['locale' => 'uz']);
    app(FreeSubscriptionService::class)->ensure($user);

    $subscription = Subscription::query()->where('user_id', $user->getKey())->sole();
    $subscription->forceFill([
        'plan_id' => Plan::query()->where('code', $planCode)->value('id'),
        'current_period_starts_at' => now()->subDays(20),
        'current_period_ends_at' => now()->addDays(10),
        'ends_at' => now()->addDays(10),
    ])->save();

    $response = $this->actingAs($user->fresh())->get('/uz/dashboard')->assertOk();
    $card = $response->viewData('dashboardSubscriptionCard');
    $daysLeft = collect($response->viewData('dashboardOverviewCards'))->firstWhere('icon', 'calendar');

    if ($countdown) {
        expect($card['hasActive'])->toBeTrue()
            ->and($daysLeft['value'])->toBe(__('dashboard.days_count', ['count' => 10], 'uz'));

        return;
    }

    expect($card['hasActive'])->toBeFalse()
        ->and($card['validUntilText'])->toBe(__('dashboard.no_expiry', [], 'uz'))
        ->and($daysLeft['value'])->toBe(__('dashboard.no_expiry', [], 'uz'));
})->with([
    'free grant' => [FreeSubscriptionService::PLAN_CODE, false],
    'paid plan' => ['plus', true],
]);

/**
 * `2026-09-25-qa.md` QA-01: the sidebar card on every app page is the sibling surface O-140 did
 * not reach. The free grant shows no days left, no "until" date and no renew prompt there either,
 * while a paid plan ending in three days keeps all three.
 */
it('shows no countdown for the free grant in the sidebar and keeps it for a paid plan', function (string $planCode, bool $countdown): void {
    $user = User::factory()->create(['locale' => 'uz']);
    app(FreeSubscriptionService::class)->ensure($user);

    $ends = now()->addDays(3);
    Subscription::query()->where('user_id', $user->getKey())->sole()->forceFill([
        'plan_id' => Plan::query()->where('code', $planCode)->value('id'),
        'current_period_starts_at' => now()->subDays(27),
        'current_period_ends_at' => $ends,
        'ends_at' => $ends,
    ])->save();

    $html = $this->actingAs($user->fresh())->get('/uz/dashboard')->assertOk()->getContent();
    $start = strpos($html, 'data-sidebar-subscription');
    $card = substr($html, (int) $start, (int) strpos($html, '</aside>', (int) $start) - (int) $start);

    expect($start)->not->toBeFalse();

    $countdownMarks = [
        __('billing.active_until', ['date' => $ends->format('d.m.Y')], 'uz'),
        __('billing.renew_subscription', [], 'uz'),
        '3 '.__('billing.days_short', [], 'uz'),
    ];

    foreach ($countdownMarks as $mark) {
        expect(str_contains($card, $mark))->toBe($countdown);
    }

    expect(str_contains($card, __('dashboard.no_expiry', [], 'uz')))->toBe(! $countdown);
})->with([
    'free grant' => [FreeSubscriptionService::PLAN_CODE, false],
    'paid plan' => ['plus', true],
]);

/**
 * The grant's stored window elapses with nothing written to the row, and it is re-opened by the
 * next gated action; until then the sidebar must not call a grant that never expires "expired".
 */
it('never shows an elapsed free window as expired in the sidebar', function (): void {
    $user = User::factory()->create(['locale' => 'uz']);
    app(FreeSubscriptionService::class)->ensure($user);

    Subscription::query()->where('user_id', $user->getKey())->sole()->forceFill([
        'current_period_starts_at' => now()->subDays(40),
        'current_period_ends_at' => now()->subDays(10),
        'ends_at' => now()->subDays(10),
    ])->save();

    $html = $this->actingAs($user->fresh())->get('/uz/games')->getContent();
    $start = (int) strpos($html, 'data-sidebar-subscription');
    $card = substr($html, $start, (int) strpos($html, '</aside>', $start) - $start);

    expect($start)->toBeGreaterThan(0)
        ->and($card)->not->toContain(__('billing.statuses.expired', [], 'uz'))
        ->and($card)->toContain(__('dashboard.no_expiry', [], 'uz'));
});
