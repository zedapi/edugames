<?php

use App\Models\DailyGuestExperimentStat;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\GuestPlayExperiment;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'edugames.guest_round_quota.counting_enabled' => true,
        'edugames.guest_round_quota.gate_enabled' => true,
        'edugames.guest_round_quota.experiment.id' => 'metrics-test',
        'edugames.guest_round_quota.experiment.salt' => 'metrics-test-salt',
        'edugames.guest_round_quota.experiment.shares' => ['soft' => 500, 'hard' => 500],
    ]);

    $experiment = app(GuestPlayExperiment::class);
    $date = CarbonImmutable::today();

    // The counter hash is one key for the whole day and is not namespaced by
    // experiment, so a wholesale delete would wipe a concurrent suite's counters.
    $fields = array_filter(
        (array) Redis::hKeys($experiment->counterKey($date)),
        fn (string $field): bool => str_starts_with($field, $experiment->id().'|'),
    );

    if ($fields !== []) {
        Redis::hDel($experiment->counterKey($date), ...$fields);
    }

    foreach ([GuestPlayExperiment::CONTROL, GuestPlayExperiment::SOFT, GuestPlayExperiment::HARD] as $variant) {
        foreach ([GuestPlayExperiment::SKETCH_BUCKETED, GuestPlayExperiment::SKETCH_EXPOSED] as $sketch) {
            // The previous day's sketch is read by the return-rate backfill, so a stale
            // one left by an earlier run would answer for guests this run never wrote.
            Redis::del($experiment->sketchKey($date->subDay(), $variant, $sketch));
            Redis::del($experiment->sketchKey($date, $variant, $sketch));
            Redis::del(sprintf('guest-exp-hll-cumulative:%s:%s:%s', $experiment->id(), $variant, $sketch));
        }
    }
});

it('does not fold or create empty rows when counting is disabled', function (): void {
    config()->set('edugames.guest_round_quota.counting_enabled', false);

    $fold = new ReflectionMethod(DailyAnalyticsService::class, 'flushGuestExperiments');
    $fold->setAccessible(true);

    expect($fold->invoke(app(DailyAnalyticsService::class), CarbonImmutable::today()))->toBe(0)
        ->and(DailyGuestExperimentStat::query()->count())->toBe(0);
});

it('folds guest experiment counters and sketches idempotently', function (): void {
    $experiment = app(GuestPlayExperiment::class);
    $date = CarbonImmutable::today();

    $experiment->record(GuestPlayExperiment::CONTROL, GuestPlayExperiment::COUNTER_ROUND_STARTS, 4);
    $experiment->record(GuestPlayExperiment::SOFT, GuestPlayExperiment::COUNTER_MODAL_DELIVERED, 2);
    $experiment->addVisitor(GuestPlayExperiment::CONTROL, GuestPlayExperiment::SKETCH_BUCKETED, 'control-guest');
    $experiment->addVisitor(GuestPlayExperiment::SOFT, GuestPlayExperiment::SKETCH_BUCKETED, 'soft-guest');
    $experiment->addVisitor(GuestPlayExperiment::SOFT, GuestPlayExperiment::SKETCH_EXPOSED, 'soft-guest');
    $experiment->addVisitor(GuestPlayExperiment::SOFT, GuestPlayExperiment::SKETCH_EXPOSED, 'soft-guest');

    $analytics = app(DailyAnalyticsService::class);
    $first = $analytics->flush($date);

    expect($first['guest_experiments'])->toBe(3)
        ->and(DailyGuestExperimentStat::query()->count())->toBe(3);

    $control = DailyGuestExperimentStat::query()
        ->where('stat_date', $date)
        ->where('variant', GuestPlayExperiment::CONTROL)
        ->firstOrFail();
    $soft = DailyGuestExperimentStat::query()
        ->where('stat_date', $date)
        ->where('variant', GuestPlayExperiment::SOFT)
        ->firstOrFail();

    expect($control->guests_count)->toBe(1)
        ->and($control->round_starts)->toBe(4)
        ->and($soft->guests_count)->toBe(1)
        ->and($soft->exposed_count)->toBe(1)
        ->and($soft->modal_delivered)->toBe(2);

    $analytics->flush($date);

    expect(DailyGuestExperimentStat::query()->count())->toBe(3)
        ->and($control->fresh()->round_starts)->toBe(4)
        ->and(Redis::exists('guest-exp-hll-cumulative:metrics-test:control:bucketed'))->toBe(1);
});

it('fills yesterday\'s return rate from the two days the same guests appear in', function (): void {
    $experiment = app(GuestPlayExperiment::class);
    $analytics = app(DailyAnalyticsService::class);
    $today = CarbonImmutable::today();
    $yesterday = $today->subDay();

    // Two guests yesterday, one of whom comes back today, plus a guest who appears
    // only today: the returned count is the intersection, never the union.
    $experiment->record(GuestPlayExperiment::CONTROL, GuestPlayExperiment::COUNTER_ROUND_STARTS);
    $experiment->addVisitor(GuestPlayExperiment::CONTROL, GuestPlayExperiment::SKETCH_BUCKETED, 'returning-guest');
    $experiment->addVisitor(GuestPlayExperiment::CONTROL, GuestPlayExperiment::SKETCH_BUCKETED, 'one-day-guest');

    Redis::rename(
        $experiment->sketchKey($today, GuestPlayExperiment::CONTROL, GuestPlayExperiment::SKETCH_BUCKETED),
        $experiment->sketchKey($yesterday, GuestPlayExperiment::CONTROL, GuestPlayExperiment::SKETCH_BUCKETED),
    );

    $analytics->flush($yesterday);

    $experiment->addVisitor(GuestPlayExperiment::CONTROL, GuestPlayExperiment::SKETCH_BUCKETED, 'returning-guest');
    $experiment->addVisitor(GuestPlayExperiment::CONTROL, GuestPlayExperiment::SKETCH_BUCKETED, 'today-only-guest');

    $analytics->flush($today);

    $row = DailyGuestExperimentStat::query()
        ->where('stat_date', $yesterday)
        ->where('variant', GuestPlayExperiment::CONTROL)
        ->firstOrFail();

    expect($row->guests_count)->toBe(2)
        ->and($row->returned_next_day)->toBe(1);
});

it('folds the exposed registrations and keeps the larger value on a re-fold', function (): void {
    $experiment = app(GuestPlayExperiment::class);
    $analytics = app(DailyAnalyticsService::class);
    $date = CarbonImmutable::today();

    $experiment->record(GuestPlayExperiment::SOFT, GuestPlayExperiment::COUNTER_REGISTRATIONS, 5);
    $experiment->record(GuestPlayExperiment::SOFT, GuestPlayExperiment::COUNTER_REGISTRATIONS_EXPOSED, 3);

    $analytics->flush($date);

    $soft = fn (): DailyGuestExperimentStat => DailyGuestExperimentStat::query()
        ->where('stat_date', $date)
        ->where('variant', GuestPlayExperiment::SOFT)
        ->firstOrFail();

    expect($soft()->registrations)->toBe(5)
        ->and($soft()->registrations_exposed)->toBe(3);

    Redis::hSet($experiment->counterKey($date), 'metrics-test|soft|registrations_exposed', 1);
    $analytics->flush($date);

    expect($soft()->registrations_exposed)->toBe(3);

    Redis::hSet($experiment->counterKey($date), 'metrics-test|soft|registrations_exposed', 4);
    $analytics->flush($date);

    expect($soft()->registrations_exposed)->toBe(4);
});
