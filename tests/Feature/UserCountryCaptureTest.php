<?php

use App\Filament\Widgets\Dashboard\CountryActivityWidget;
use App\Models\DailyActiveCountryStat;
use App\Models\DailyUserActivityStat;
use App\Models\DailyUserCountryStat;
use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Auth\IpLocationService;
use App\Services\Games\GameHubCacheService;
use App\Services\Profile\AccountDeletionService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\Support\FakeAnalyticsRedis;

uses(RefreshDatabase::class);

const UC_UZ_IP = '203.0.113.9';

const UC_KZ_IP = '198.51.100.7';

const UC_UNRESOLVED_IP = '192.0.2.44';

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->actor = User::factory()->create();
    $this->actor->assignRole(config('admin.roles.superadmin'));

    $this->redis = FakeAnalyticsRedis::install();
    $this->mock(IpLocationService::class, function ($mock): void {
        $mock->shouldReceive('details')->andReturnUsing(fn (string $ip): array => [
            'country_code' => [UC_UZ_IP => 'UZ', UC_KZ_IP => 'KZ'][$ip] ?? null,
        ]);
    });

    ucAt('2026-10-20 10:00:00');
});

function ucAt(string $time): CarbonImmutable
{
    $moment = CarbonImmutable::parse($time, config('app.timezone'));
    test()->travelTo($moment);

    return $moment;
}

function ucDay(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date, config('app.timezone'))->startOfDay();
}

function ucRecord(User $user, string $ip = UC_UZ_IP, int $times = 1, string $event = DailyAnalyticsService::EVENT_GAMEPLAY_START): void
{
    request()->server->set('REMOTE_ADDR', $ip);
    app(DailyAnalyticsService::class)->recordUserEvent($event, $user, null, $times);
}

function ucCountryKey(string $date): string
{
    return 'analytics:user-country:'.str_replace('-', '', $date);
}

function ucSeedSince(string $firstCaptureDate): void
{
    DailyUserCountryStat::query()->create([
        'stat_date' => ucDay($firstCaptureDate),
        'user_id' => User::factory()->create()->getKey(),
        'country_code' => 'TJ',
        'events_count' => 1,
    ]);
}

/**
 * @return array<string, int>
 */
function ucAggregate(string $date): array
{
    return DailyActiveCountryStat::query()
        ->whereBetween('stat_date', [ucDay($date), ucDay($date)->endOfDay()])
        ->pluck('users_count', 'country_code')
        ->map(fn (mixed $count): int => (int) $count)
        ->sortKeys()
        ->all();
}

function ucActivity(string $range): array
{
    Cache::flush();

    return app(AdminDashboardAnalyticsService::class)->countryActivity(test()->actor, $range);
}

it('captures the request country in the same pipeline as the activity write', function (): void {
    $user = User::factory()->create();

    ucRecord($user, times: 3);

    expect($this->redis->pipelines)->toBe(1)
        ->and($this->redis->hashes[ucCountryKey('2026-10-20')] ?? [])->toBe([$user->getKey().'|UZ' => 3])
        ->and($this->redis->hashes['analytics:user-activity:20261020'] ?? [])->toHaveCount(1);
});

it('never captures a country for a non-activity event', function (string $event): void {
    $user = User::factory()->create();

    ucRecord($user, event: $event);

    expect($this->redis->hashes)->not->toHaveKey(ucCountryKey('2026-10-20'))
        ->and($this->redis->hashes['analytics:user-activity:20261020'] ?? [])->toHaveCount(1);
})->with(DailyAnalyticsService::NON_ACTIVITY_EVENTS);

it('skips the capture while an admin impersonates the account', function (): void {
    $user = User::factory()->create();
    $session = app('session')->driver();
    $session->start();
    $session->put(AdminImpersonationService::SESSION_IMPERSONATOR_ID, $this->actor->getKey());
    request()->setLaravelSession($session);

    ucRecord($user);

    expect($this->redis->hashes)->not->toHaveKey(ucCountryKey('2026-10-20'))
        ->and($this->redis->hashes['analytics:user-activity:20261020'] ?? [])->toHaveCount(1);
});

it('skips the capture when the address resolves to no country', function (): void {
    ucRecord(User::factory()->create(), UC_UNRESOLVED_IP);

    expect($this->redis->hashes)->not->toHaveKey(ucCountryKey('2026-10-20'));
});

it('captures a session-less request with a public address and never throws into the caller', function (): void {
    $user = User::factory()->create();

    expect(request()->hasSession())->toBeFalse();
    ucRecord($user);
    expect($this->redis->hashes[ucCountryKey('2026-10-20')] ?? [])->toBe([$user->getKey().'|UZ' => 1]);

    $this->mock(IpLocationService::class, fn ($mock) => $mock->shouldReceive('details')->andThrow(new RuntimeException('mmdb gone')));
    ucRecord($user, UC_KZ_IP);

    expect($this->redis->hashes[ucCountryKey('2026-10-20')])->toBe([$user->getKey().'|UZ' => 1])
        ->and($this->redis->hashes['analytics:user-activity:20261020'][array_key_first($this->redis->hashes['analytics:user-activity:20261020'])])->toBe(2);
});

it('bootstraps from empty tables: capture, first flush, since, aggregate and widget', function (): void {
    $a = User::factory()->create();
    $b = User::factory()->create();

    expect(DailyUserCountryStat::query()->count())->toBe(0)
        ->and(DailyActiveCountryStat::query()->count())->toBe(0);

    ucRecord($a, times: 3);
    ucRecord($b, UC_KZ_IP);

    ucAt('2026-10-21 00:10:00');
    $result = app(DailyAnalyticsService::class)->flushRecent();

    expect($result['user_countries'])->toBe(2)
        ->and(DailyUserCountryStat::query()->count())->toBe(2)
        ->and(DailyActiveCountryStat::query()->count())->toBe(0)
        ->and(app(DailyAnalyticsService::class)->userCountrySince()?->toDateString())->toBe('2026-10-21')
        ->and(ucActivity('yesterday')['has_data'])->toBeFalse();

    ucRecord($a);

    ucAt('2026-10-22 00:10:00');
    app(DailyAnalyticsService::class)->flushRecent();

    expect(ucAggregate('2026-10-20'))->toBe([])
        ->and(ucAggregate('2026-10-21'))->toBe(['' => 0, 'UZ' => 1]);

    $yesterday = ucActivity('yesterday');

    expect($yesterday['has_data'])->toBeTrue()
        ->and($yesterday['complete'])->toBeTrue()
        ->and($yesterday['rows'])->toBe([['code' => 'UZ', 'users' => 1]])
        ->and($yesterday['total'])->toBe(1)
        ->and($yesterday['as_of'])->toBeNull();

    $this->actingAs($this->actor, 'admin');
    Cache::flush();
    Livewire::test(CountryActivityWidget::class)
        ->call('setRange', 'yesterday')
        ->assertSee('O\'zbekiston')
        ->assertDontSee(__('admin.country_activity.no_data'));
});

it('writes no aggregate before since and rebuilds it unchanged from persisted rows once the hash expired', function (): void {
    ucSeedSince('2026-10-19');
    $user = User::factory()->create();
    ucRecord($user, times: 2);

    ucAt('2026-10-21 00:10:00');
    app(DailyAnalyticsService::class)->flushRecent();

    expect(ucAggregate('2026-10-19'))->toBe([])
        ->and(ucAggregate('2026-10-20'))->toBe(['' => 0, 'UZ' => 1]);

    $firstCompletion = DailyActiveCountryStat::query()->where('country_code', 'UZ')->value('completed_at');

    $this->redis->forget(ucCountryKey('2026-10-20'));
    $this->redis->forget('analytics:user-activity:20261020');
    ucAt('2026-10-21 00:15:00');
    app(DailyAnalyticsService::class)->flush(ucDay('2026-10-20'));

    expect(ucAggregate('2026-10-20'))->toBe(['' => 0, 'UZ' => 1])
        ->and((string) DailyActiveCountryStat::query()->where('country_code', 'UZ')->value('completed_at'))
        ->not->toBe((string) $firstCompletion);
});

it('fails the day and writes no aggregate when the activity hash cannot be read', function (): void {
    ucSeedSince('2026-10-19');
    ucRecord(User::factory()->create());
    $this->redis->failOn('hGetAll', 'analytics:user-activity:');

    expect(fn () => app(DailyAnalyticsService::class)->flush(ucDay('2026-10-20')))
        ->toThrow(RuntimeException::class, 'Redis is down');

    expect(ucAggregate('2026-10-20'))->toBe([])
        ->and(DailyUserCountryStat::query()->whereBetween('stat_date', [ucDay('2026-10-20'), ucDay('2026-10-20')->endOfDay()])->count())->toBe(0);
});

it('clears the flushed flag and logs and reports no user data when step 4 fails', function (): void {
    Exceptions::fake();
    Log::spy();
    ucRecord(User::factory()->create());
    Cache::put('analytics:flushed:20261020', true, 600);
    $this->redis->failOn('hGetAll', 'analytics:user-country:', 'secret-user-4242|UZ');

    app(DailyAnalyticsService::class)->flushRecent(ucDay('2026-10-20'), 1);

    expect(Cache::has('analytics:flushed:20261020'))->toBeFalse();

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'analytics.user_countries_step_failed: RuntimeException'
        && $e->getPrevious() === null);
    Exceptions::assertNotReported(fn (Throwable $e): bool => str_contains($e->getMessage(), 'secret-user'));

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => $message === 'analytics.flush_day_failed'
            && ! str_contains((string) json_encode($context), 'secret-user'))
        ->once();
});

it('writes no per-user row for a user erased before the flush', function (): void {
    ucSeedSince('2026-10-19');
    $user = User::factory()->create();
    ucRecord($user);
    $user->forceFill(['self_erased_at' => now()])->save();
    $user->delete();

    app(DailyAnalyticsService::class)->flush(ucDay('2026-10-20'));

    expect(DailyUserCountryStat::query()->where('user_id', $user->getKey())->count())->toBe(0)
        ->and(ucAggregate('2026-10-20'))->toBe(['' => 0]);
});

it('keeps a same-day flush incomplete after midnight until the nightly flush refreshes completed_at', function (): void {
    ucSeedSince('2026-10-19');
    $user = User::factory()->create();
    ucAt('2026-10-20 23:00:00');
    ucRecord($user);

    app(DailyAnalyticsService::class)->flush(ucDay('2026-10-20'));

    expect(ucAggregate('2026-10-20'))->toBe(['' => 0, 'UZ' => 1])
        ->and(ucActivity('today')['complete'])->toBeFalse();

    ucAt('2026-10-21 00:05:00');
    $early = ucActivity('yesterday');

    expect($early['complete'])->toBeFalse()
        ->and($early['as_of'])->not->toBeNull()
        ->and($early['total'])->toBe(1);

    ucAt('2026-10-21 00:10:00');
    app(DailyAnalyticsService::class)->flushRecent();

    ucAt('2026-10-21 00:12:00');
    $settled = ucActivity('yesterday');

    expect(ucAggregate('2026-10-20'))->toBe(['' => 0, 'UZ' => 1])
        ->and($settled['complete'])->toBeTrue()
        ->and($settled['as_of'])->toBeNull()
        ->and($settled['rows'])->toBe([['code' => 'UZ', 'users' => 1]]);
});

it('marks a day without activity complete with a single unknown zero row', function (): void {
    ucSeedSince('2026-10-19');

    ucAt('2026-10-21 00:10:00');
    app(DailyAnalyticsService::class)->flushRecent();
    $yesterday = ucActivity('yesterday');

    expect(ucAggregate('2026-10-20'))->toBe(['' => 0])
        ->and($yesterday['complete'])->toBeTrue()
        ->and($yesterday['available'])->toBeTrue()
        ->and($yesterday['total'])->toBe(0);
});

it('reads a partially flushed day live and marks it incomplete', function (): void {
    ucSeedSince('2026-10-19');
    ucRecord(User::factory()->create());

    ucAt('2026-10-21 00:10:00');
    $this->redis->failOn('hGetAll', 'analytics:user-country:');
    app(DailyAnalyticsService::class)->flushRecent();
    $this->redis->clearFailures();

    $yesterday = ucActivity('yesterday');

    expect(ucAggregate('2026-10-20'))->toBe([])
        ->and($yesterday['complete'])->toBeFalse()
        ->and($yesterday['rows'])->toBe([['code' => 'UZ', 'users' => 1]]);
});

it('folds per-user counters with max rather than sum', function (): void {
    $user = User::factory()->create();
    $analytics = app(DailyAnalyticsService::class);
    $events = fn (): int => (int) DailyUserCountryStat::query()->where('user_id', $user->getKey())->value('events_count');

    ucRecord($user, times: 3);
    $analytics->flush(ucDay('2026-10-20'));
    $analytics->flush(ucDay('2026-10-20'));
    expect($events())->toBe(3);

    ucRecord($user, times: 2);
    $analytics->flush(ucDay('2026-10-20'));
    expect($events())->toBe(5);
});

it('moves a user who changed country in the aggregate and puts unresolved users under the empty code', function (): void {
    ucSeedSince('2026-10-19');
    $mover = User::factory()->create();
    $unresolved = User::factory()->create();

    ucRecord($mover, UC_UZ_IP, 2);
    ucRecord($unresolved, UC_UNRESOLVED_IP);
    app(DailyAnalyticsService::class)->flush(ucDay('2026-10-20'));

    expect(ucAggregate('2026-10-20'))->toBe(['' => 1, 'UZ' => 1]);

    ucRecord($mover, UC_KZ_IP, 5);
    app(DailyAnalyticsService::class)->flush(ucDay('2026-10-20'));

    expect(ucAggregate('2026-10-20'))->toBe(['' => 1, 'KZ' => 1, 'UZ' => 0]);
});

it('leaves no country row after self-erasure and a re-flush', function (): void {
    ucSeedSince('2026-10-19');
    $user = User::factory()->create();
    ucRecord($user);
    app(DailyAnalyticsService::class)->flush(ucDay('2026-10-20'));

    expect(DailyUserCountryStat::query()->where('user_id', $user->getKey())->count())->toBe(1);

    app(AccountDeletionService::class)->delete($user);
    app(DailyAnalyticsService::class)->flush(ucDay('2026-10-20'));

    expect(DailyUserCountryStat::query()->where('user_id', $user->getKey())->count())->toBe(0)
        ->and($this->redis->hashes[ucCountryKey('2026-10-20')] ?? [])->toBe([])
        ->and(ucAggregate('2026-10-20'))->toBe(['' => 0, 'UZ' => 0]);
});

it('clears only the erased user\'s live fields across nine days', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $today = ucDay('2026-10-20');

    for ($offset = 0; $offset <= 9; $offset++) {
        $key = ucCountryKey($today->subDays($offset)->toDateString());
        $this->redis->hashes[$key] = [$user->getKey().'|UZ' => 1, $other->getKey().'|KZ' => 1];
    }

    app(AccountDeletionService::class)->delete($user);

    for ($offset = 0; $offset <= 8; $offset++) {
        expect($this->redis->hashes[ucCountryKey($today->subDays($offset)->toDateString())])
            ->toBe([$other->getKey().'|KZ' => 1]);
    }

    expect($this->redis->hashes[ucCountryKey($today->subDays(9)->toDateString())])->toHaveKey($user->getKey().'|UZ');
});

it('completes the erasure when Redis cannot clear the live fields', function (): void {
    Exceptions::fake();
    $user = User::factory()->create();
    $this->redis->failOn('hKeys', 'analytics:user-country:');

    app(AccountDeletionService::class)->delete($user);

    $this->assertSoftDeleted('users', ['id' => $user->getKey()]);
    expect(User::withTrashed()->find($user->getKey())?->self_erased_at)->not->toBeNull();
    Exceptions::assertReported(RuntimeException::class);
});

it('prunes per-user rows past a retention that never drops below 365 days', function (): void {
    config(['edugames.analytics.user_country_retention_days' => 30]);
    $user = User::factory()->create();
    $today = now()->startOfDay();

    foreach ([366, 365, 30] as $age) {
        DailyUserCountryStat::query()->create([
            'stat_date' => $today->copy()->subDays($age),
            'user_id' => $user->getKey(),
            'country_code' => 'UZ',
            'events_count' => 1,
        ]);
    }

    DailyActiveCountryStat::query()->create([
        'stat_date' => $today->copy()->subDays(400),
        'country_code' => 'UZ',
        'users_count' => 1,
        'completed_at' => now(),
    ]);

    $this->artisan('analytics:prune-user-country-stats')
        ->expectsOutputToContain('rows=1')
        ->assertSuccessful();
    expect(DailyUserCountryStat::query()->count())->toBe(3);

    $this->artisan('analytics:prune-user-country-stats --apply')->assertSuccessful();

    expect(DailyUserCountryStat::query()->count())->toBe(2)
        ->and(DailyActiveCountryStat::query()->count())->toBe(1);
});

it('refuses to roll the migration back', function (): void {
    $migration = require base_path('database/migrations/2026_10_17_100000_create_user_country_activity_tables.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'forward-only');
});

it('leaves non-activity events out of DAU, MAU, the aggregate and the widget', function (string $event): void {
    $today = ucDay('2026-10-20');
    $user = User::factory()->create();
    ucSeedSince('2026-10-10');

    foreach ([3, 1, 0] as $age) {
        DailyUserActivityStat::query()->create([
            'stat_date' => $today->subDays($age),
            'actor_key' => 'u:'.$user->getKey(),
            'user_id' => $user->getKey(),
            'event_key' => $event,
            'context_key' => '',
            'total_count' => 1,
        ]);
    }

    DailyUserCountryStat::query()->create([
        'stat_date' => $today->subDay(),
        'user_id' => $user->getKey(),
        'country_code' => 'UZ',
        'events_count' => 1,
    ]);
    ucRecord($user, event: $event);
    app(DailyAnalyticsService::class)->flush($today->subDay());

    $engagement = app(AdminDashboardAnalyticsService::class)->engagement($this->actor);

    expect($engagement['dau'])->toBe(0)
        ->and($engagement['mau'])->toBe(0)
        ->and(ucAggregate('2026-10-19'))->toBe(['' => 0])
        ->and(ucActivity('today')['total'])->toBe(0)
        ->and(ucActivity('7d')['total'])->toBe(0);
})->with(DailyAnalyticsService::NON_ACTIVITY_EVENTS);

it('counts an admin-soft-deleted user as active and drops a self-erased one', function (): void {
    $today = ucDay('2026-10-20');
    $softDeleted = User::factory()->create();
    $erased = User::factory()->create();

    foreach ([$softDeleted, $erased] as $user) {
        DailyUserActivityStat::query()->create([
            'stat_date' => $today->subDays(2),
            'actor_key' => 'u:'.$user->getKey(),
            'user_id' => $user->getKey(),
            'event_key' => DailyAnalyticsService::EVENT_GAMEPLAY_START,
            'context_key' => '',
            'total_count' => 1,
        ]);
        ucRecord($user);
    }

    $softDeleted->delete();
    $erased->forceFill(['self_erased_at' => now()])->save();
    $erased->delete();

    $engagement = app(AdminDashboardAnalyticsService::class)->engagement($this->actor);

    expect($engagement['dau'])->toBe(1)
        ->and($engagement['mau'])->toBe(1)
        ->and(app(DailyAnalyticsService::class)->activeUserIdsByDay([$today->subDays(2)])[$today->subDays(2)->toDateString()])
        ->toBe([$softDeleted->getKey()]);
});

it('never throws into the caller when the request itself fails during the capture', function (): void {
    $user = User::factory()->create();
    app()->instance('request', new class extends Request
    {
        public function ip(): ?string
        {
            throw new RuntimeException('proxy header parse failed');
        }
    });

    app(DailyAnalyticsService::class)->recordUserEvent(DailyAnalyticsService::EVENT_GAMEPLAY_START, $user);

    expect($this->redis->hashes)->not->toHaveKey(ucCountryKey('2026-10-20'))
        ->and($this->redis->hashes['analytics:user-activity:20261020'] ?? [])->toHaveCount(1);
});

it('clears the live fields even when a later post-commit erasure step fails', function (): void {
    $user = User::factory()->create();
    $this->redis->hashes[ucCountryKey('2026-10-20')] = [$user->getKey().'|UZ' => 1];
    $this->mock(GameHubCacheService::class, fn ($mock) => $mock->shouldReceive('invalidateForMutation')->andThrow(new RuntimeException('cache down')));

    expect(fn () => app(AccountDeletionService::class)->delete($user))->toThrow(RuntimeException::class, 'cache down');

    $this->assertSoftDeleted('users', ['id' => $user->getKey()]);
    expect($this->redis->hashes[ucCountryKey('2026-10-20')])->toBe([]);
});
