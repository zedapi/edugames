<?php

use App\Exceptions\LiveBroadcastRefused;
use App\Filament\Pages\LiveBroadcast;
use App\Models\AdminAuditLog;
use App\Models\LiveChannel;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\Live\LiveBroadcastService;
use App\Services\Live\LiveShow;
use App\Services\Live\LiveShowMoment;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

uses(RefreshDatabase::class);

require_once __DIR__.'/Support.php';

beforeEach(function (): void {
    liveEnable();
    config()->set('live.show_locales', ['uz']);
    $this->admin = liveAdmin();
    $this->actingAs($this->admin, 'admin');
    Filament::setCurrentPanel('admin');
    $this->live = app(LiveBroadcastService::class);
});

function liveFixture(string $name): array
{
    return json_decode((string) file_get_contents(__DIR__.'/fixtures/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
}

function livePlan(array $overrides = []): array
{
    return [...liveFixture('show-report')['plan'], ...$overrides];
}

function liveEmptyPlan(): array
{
    return collect(liveFixture('show-plans'))->firstWhere('plan.format', 'none')['plan'];
}

function liveShowFiles(array $approved): string
{
    $root = sys_get_temp_dir().'/live-show-'.bin2hex(random_bytes(8));
    $manifest = [];
    File::ensureDirectoryExists($root.'/realtime/live/show/questions');

    foreach ($approved as $locale => $struck) {
        $digest = '';

        foreach (["show/questions/{$locale}.json", "stage/show/words/{$locale}.json", "stage/show/art/qr-{$locale}.svg"] as $file) {
            File::ensureDirectoryExists(dirname($root.'/realtime/live/'.$file));
            File::copy(base_path('realtime/live/'.$file), $root.'/realtime/live/'.$file);
            $digest .= hash_file('sha256', $root.'/realtime/live/'.$file, true);
        }

        $manifest[$locale] = ['digest' => hash('sha256', $digest.json_encode($struck)), 'struck' => $struck];
    }

    File::put($root.'/realtime/live/show/questions/approved.json', json_encode($manifest));
    config()->set('live.show_root', $root);

    return $root;
}

function liveShowService(array $state = [], ?Closure $control = null): void
{
    liveGame(null, control: $control, state: liveSigned(['version' => 2, 'sound_switches' => true, 'show' => ['uz', 'en'], ...$state]));
}

function liveStartShow(int $minutes = 45, string $locale = 'uz'): LiveSession
{
    LiveSession::query()->active()->get()->each(function (LiveSession $session): void {
        $session->release();
        $session->save();
    });
    LiveChannel::query()->exists() || liveChannel();
    liveShowService();

    return app(LiveBroadcastService::class)->start(test()->admin, $locale, $minutes, 'show');
}

function liveShowReport(LiveSession $session, ?array $plan, array $overrides = []): TestResponse
{
    $session = $session->fresh();

    return test()->postJson('/api/live/internal/report', liveReport($session, ['show' => ['plan' => $plan], ...$overrides]), liveHeaders());
}

function liveShowRefusal(Closure $action): ?string
{
    try {
        $action();
    } catch (LiveBroadcastRefused $refusal) {
        return $refusal->reason;
    }

    return null;
}

function livePlayedShow(string $startsAt, array $plan, array $overrides = []): LiveSession
{
    $session = liveStartShow();
    $session->update([
        'starts_at' => Carbon::parse($startsAt, 'Asia/Tashkent')->setTimezone(config('app.timezone')),
        'show_plan' => $plan, 'show_counted_at' => now(), 'active_slot' => null, 'phase' => 'ended', ...$overrides,
    ]);

    return $session;
}

it('starts the tournament only with a service that has its questions', function (array $state, ?string $refusal): void {
    liveChannel();
    liveShowService($state);

    expect(liveShowRefusal(fn () => $this->live->start($this->admin, 'uz', 45, 'show')))->toBe($refusal)
        ->and(LiveSession::query()->count())->toBe($refusal === null ? 1 : 0)
        ->and(AdminAuditLog::query()->where('action', 'live.started')->sole()->context)
        ->toMatchArray(['source' => 'show', 'locale' => 'uz', 'minutes' => 45, 'result' => $refusal === null ? 'started' : 'refused']);
})->with([
    'ready' => [[], null],
    'ready without the tools of a real match' => [['sound' => false, 'game' => false], null],
    'without the field' => [['show' => null], 'service_old'],
    'the field of another kind' => [['show' => true], 'service_old'],
    'without this language' => [['show' => ['en']], 'service_old'],
    'another version' => [['version' => 1], 'service_old'],
]);

it('refuses the tournament when the service is silent, old or not approved', function (): void {
    liveChannel();
    $start = fn (string $locale = 'uz', int $minutes = 45): ?string => liveShowRefusal(fn () => $this->live->start($this->admin, $locale, $minutes, 'show'));

    liveGame(null, state: Http::failedConnection());
    expect($start())->toBe('service_unreachable');
    liveGame(null, state: fn () => Http::response('', 403), health: fn () => Http::response(['ok' => true]));
    expect($start())->toBe('service_old');

    liveShowService();
    expect($start('en'))->toBe('invalid_locale')->and($start(minutes: 60))->toBe('invalid_duration');
    config()->set('live.show_locales', []);
    expect($start())->toBe('show_locked');
    config()->set('live.show_locales', ['xx']);
    expect($start('xx'))->toBe('show_locked')->and(LiveSession::query()->count())->toBe(0);
});

it('refuses a start that comes together with a kind that does not offer what was chosen', function (array $chosen, ?string $refusal): void {
    liveChannel();
    liveShowService(['sound' => true, 'game' => true]);
    config()->set('live.show_locales', ['uz']);

    $page = Livewire::test(LiveBroadcast::class)->mountAction('start')->update(
        calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
        updates: $chosen,
    );

    expect(LiveSession::query()->count())->toBe(0);
    $page->assertActionMounted('start');

    if ($refusal === null) {
        $page->assertHasActionErrors(['locale', 'minutes']);

        return;
    }

    $page->assertNotified(__('admin.live_broadcast.refusals.'.$refusal))
        ->assertSet('mountedActions.0.data.locale', 'uz')
        ->assertSet('mountedActions.0.data.minutes', 30)
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $session = LiveSession::query()->sole();
    expect([$session->source, $session->locale, (int) $session->starts_at->diffInMinutes($session->ends_at)])->toBe(['show', 'uz', 30]);
})->with([
    'length' => [['mountedActions.0.data.minutes' => '60', 'mountedActions.0.data.source' => 'show'], 'invalid_duration'],
    'language' => [['mountedActions.0.data.locale' => 'ru', 'mountedActions.0.data.source' => 'show'], 'invalid_locale'],
    'all three as one change' => [['mountedActions.0.data' => ['source' => 'show', 'locale' => 'ru', 'minutes' => '60']], null],
]);

it('has its own durations for each kind', function (string $source, int $minutes, bool $isOffered): void {
    liveChannel();
    liveShowService(['sound' => true, 'game' => true]);

    expect(liveShowRefusal(fn () => $this->live->start($this->admin, 'uz', $minutes, $source)))->toBe($isOffered ? null : 'invalid_duration');
})->with([
    ['show', 15, true], ['show', 30, true], ['show', 45, true], ['show', 60, false],
    ['room', 60, true], ['room', 45, false], ['demo', 60, true], ['demo', 45, false],
]);

it('takes the approved languages from the settings', function (): void {
    $read = function (?string $value): array {
        $kept = [$_ENV, $_SERVER, getenv('LIVE_SHOW_LOCALES')];
        unset($_ENV['LIVE_SHOW_LOCALES'], $_SERVER['LIVE_SHOW_LOCALES']);
        putenv('LIVE_SHOW_LOCALES'.($value === null ? '' : '='.$value));

        try {
            return (require config_path('live.php'))['show_locales'];
        } finally {
            [$_ENV, $_SERVER, $process] = $kept;
            putenv('LIVE_SHOW_LOCALES'.($process === false ? '' : '='.$process));
        }
    };

    expect($read(null))->toBe([])->and($read(''))->toBe([])->and($read(' uz, en ,'))->toBe(['uz', 'en']);
});

it('orders the tournament in the shape of the contract', function (): void {
    $order = liveFixture('show-order');
    $session = liveStartShow();
    $session->forceFill([
        'id' => 7, 'revision' => 3, 'effects_on' => false, 'ends_at' => Carbon::createFromTimestampMs($order['ends_at'], config('app.timezone')),
        'show_setup' => array_intersect_key($order['show'], array_flip(['seed', 'points', 'cursor'])), 'show_plan' => livePlan(),
        'first_frame_at' => Carbon::createFromTimestampMs($order['show']['first_frame_at'] + 987, config('app.timezone')),
    ])->save();

    $stored = LiveSession::query()->sole()->order();
    expect($stored)->toEqual($order)
        ->and($stored['show']['first_frame_at'])->toBeInt()
        ->and($stored['picture_revision'])->toBeInt();
});

it('draws the tournament once, at the start', function (): void {
    $first = liveStartShow();
    $order = $this->live->desired()['session'];

    expect($order['show']['seed'])->toMatch('/\A[0-9a-f]{32}\z/')
        ->and(array_keys($order['show']['points']))->toBe(LiveShow::CHARACTERS)
        ->and($order['show'])->toMatchArray(['points' => array_fill_keys(LiveShow::CHARACTERS, 0), 'cursor' => ['easy' => 0, 'medium' => 0], 'first_frame_at' => null, 'plan' => null]);

    liveShowReport($first, livePlan())->assertOk();
    $this->live->hide($this->admin);
    $this->live->setSound($this->admin, 'music', false);
    $later = $this->live->desired()['session'];
    expect(array_intersect_key($later['show'], ['seed' => 1, 'points' => 1, 'cursor' => 1]))
        ->toBe(array_intersect_key($order['show'], ['seed' => 1, 'points' => 1, 'cursor' => 1]))
        ->and(liveStartShow()->show_setup['seed'])->not->toBe($order['show']['seed']);
});

it('gives two administrators who start at once one tournament', function (): void {
    liveChannel();
    $second = liveAdmin();
    $asked = 0;
    liveGame(null, state: function (Request $request) use (&$asked, $second) {
        if (++$asked === 1) {
            app(LiveBroadcastService::class)->start($second, 'uz', 30, 'show');
        }

        return liveSigned(['version' => 2, 'show' => ['uz']])($request);
    });

    expect(liveShowRefusal(fn () => $this->live->start($this->admin, 'uz', 45, 'show')))->toBe('already_active')
        ->and(LiveSession::query()->sole()->started_by)->toBe($second->id);
});

it('stores the plan and the first frame once', function (): void {
    $session = liveStartShow();
    $this->travelTo($session->starts_at->copy()->addSeconds(20));
    $firstFrame = now()->getTimestampMs();
    liveShowReport($session, null, ['phase' => 'starting', 'first_frame_at' => null])->assertOk();
    expect($session->fresh()->show_plan)->toBeNull();

    liveShowReport($session, livePlan(), ['first_frame_at' => $firstFrame + 640])->assertOk();
    liveShowReport($session, livePlan(['version' => '1-ffffffffffff', 'champion' => 'steady', 'finalist' => 'sage']), ['first_frame_at' => $firstFrame + 90000])->assertOk();
    liveShowReport($session, null)->assertOk();

    expect($session->fresh()->show_plan)->toEqual(livePlan())
        ->and($this->live->desired()['session']['show'])->toMatchArray(['plan' => '1-0123456789ab', 'first_frame_at' => intdiv($firstFrame, 1000) * 1000]);
});

it('takes a plan only for the tournament that is wanted', function (): void {
    $over = liveStartShow();
    $session = liveStartShow();
    test()->postJson('/api/live/internal/report', liveReport($over, ['show' => ['plan' => livePlan()]]), liveHeaders())->assertStatus(409);
    expect($over->fresh()->show_plan)->toBeNull()->and($session->fresh()->show_plan)->toBeNull();

    $firstFrame = now()->getTimestampMs();
    $this->travel(600)->seconds();
    foreach (['demo', 'room'] as $source) {
        $session->update(['source' => $source]);
        liveShowReport($session, livePlan(), ['first_frame_at' => $firstFrame])->assertOk();
        expect($session->fresh()->only(['show_plan', 'show_counted_at']))->toBe(['show_plan' => null, 'show_counted_at' => null], $source);
    }
});

it('refuses a plan that is not one', function (array $change, string $field): void {
    $session = liveStartShow();
    $plan = livePlan();
    foreach ($change as $key => $value) {
        data_set($plan, $key, $value);
    }

    $answer = liveShowReport($session, $plan)->assertStatus(422);
    expect($answer->json('fields'))->toContain('show.plan'.($field === '' ? '' : '.'.$field))
        ->and($session->fresh()->only(['show_plan', 'first_frame_at', 'last_report_at']))->toBe(['show_plan' => null, 'first_frame_at' => null, 'last_report_at' => null]);
})->with([
    'version' => [['version' => '2-0123456789ab'], 'version'],
    'version, a list' => [['version' => ['x']], 'version'],
    'format' => [['format' => 'league'], 'format'],
    'format, a list' => [['format' => ['groups']], 'format'],
    'rounds as text' => [['rounds' => '9'], 'rounds'],
    'used, one number' => [['used' => [10]], 'used'],
    'used, more than a thousand' => [['used' => [1001, 0]], 'used.0'],
    'used, below zero' => [['used' => [10, -1]], 'used.1'],
    'used, not a list' => [['used' => ['easy' => 1, 'medium' => 2]], 'used'],
    'a match too few' => [['matches' => array_slice(livePlan()['matches'], 1)], 'matches'],
    'matches of another format' => [['format' => 'groups'], 'matches'],
    'sixteen matches' => [['format' => 'groups', 'matches' => array_fill(0, 16, livePlan()['matches'][0])], 'matches'],
    'no matches' => [['matches' => null], 'matches'],
    'a match as text' => [['matches.1' => 'x'], 'matches.1'],
    'a match with one value more' => [['matches.1.6' => 1], 'matches.1'],
    'an unknown stage' => [['matches.0.1' => 'c'], 'matches.0.1'],
    'an unknown player' => [['matches.0.2' => 'Temurbek'], 'matches.0.2'],
    'a player against itself' => [['matches.0.3' => 'sage'], 'matches.0.3'],
    'a start below zero' => [['matches.0.0' => -5], 'matches.0.0'],
    'a score with a fraction' => [['matches.0.5' => 1.5], 'matches.0.5'],
    'an unknown champion' => [['champion' => 'admin'], 'champion'],
    'no champion' => [['champion' => null], 'champion'],
    'one player on two places' => [['finalist' => 'sage'], 'finalist'],
    'a half-finalist who is the champion' => [['half' => ['sage', 'hasty']], 'half.0'],
    'a half-finalist who is the finalist' => [['half' => ['swift', 'steady']], 'half.1'],
    'a half-finalist twice' => [['half' => ['swift', 'swift']], 'half.0'],
    'a half-finalist as a list' => [['half' => [['swift'], 'hasty']], 'half.0'],
    'three half-finalists' => [['half' => ['swift', 'hasty', 'lucky']], 'half'],
    'no final second' => [['final_second' => null], 'final_second'],
    'no end' => [['end_second' => null], 'end_second'],
    'a start as text' => [['matches.0.0' => '90'], 'matches.0.0'],
    'the final second as text' => [['final_second' => '500'], 'final_second'],
    'the end as text' => [['end_second' => '576'], 'end_second'],
    'an end after more than a day' => [['end_second' => 86401], 'end_second'],
    'starts that fall' => [['matches.1.0' => 80], 'matches'],
    'two starts at once' => [['matches.2.0' => 230], 'matches'],
    'a final result at the start of the final' => [['final_second' => 370], 'final_second'],
    'an end before the final result' => [['end_second' => 499], 'end_second'],
    'all seconds zero' => [['matches.0.0' => 0, 'matches.1.0' => 0, 'matches.2.0' => 0, 'final_second' => 0, 'end_second' => 0], 'matches'],
    'more than 2 KB' => [['note' => str_repeat('a', 2048)], ''],
]);

it('refuses seconds of any other type', function (): void {
    $session = liveStartShow();

    foreach (['matches.0.0', 'matches.2.0', 'matches.2', 'final_second', 'end_second'] as $place) {
        foreach ([null, 'x', '', [], [1], ['a' => 1], true, 1.5, 1e300, PHP_INT_MAX] as $value) {
            $plan = livePlan();
            data_set($plan, $place, $value);
            liveShowReport($session, $plan)->assertStatus(422);
        }
    }
});

it('takes a plan at the edge of its limits', function (): void {
    liveShowReport(liveStartShow(), livePlan(['final_second' => 371, 'end_second' => 371]))->assertOk();
    liveShowReport(liveStartShow(), livePlan(['end_second' => 86400]))->assertOk();
    liveShowReport(liveStartShow(), [...liveEmptyPlan(), 'end_second' => 0])->assertOk();
});

it('refuses a tournament without a match that names a champion', function (): void {
    $session = liveStartShow();

    foreach (['champion' => 'sage', 'finalist' => 'sage', 'half' => ['sage', 'swift'], 'final_second' => 5] as $field => $value) {
        expect(liveShowReport($session, [...liveEmptyPlan(), $field => $value])->assertStatus(422)->json('fields'))->toContain('show.plan.'.$field);
    }
});

it('takes every real plan of the engine as it is and knows its time table', function (array $programme): void {
    ['plan' => $plan, 'turns' => $turns] = $programme;
    $session = liveStartShow();
    liveShowReport($session, $plan)->assertOk();
    expect($session->fresh()->show_plan)->toEqual($plan);

    for ($second = 0; $second < $plan['end_second']; $second++) {
        $moment = LiveShowMoment::at($plan, $second);
        $before = collect($turns)->last(fn (array $turn): bool => $turn[0] <= $second * 1000);
        $after = collect($turns)->last(fn (array $turn): bool => $turn[0] <= $second * 1000 + 999);
        $isIn = fn (array $turn): bool => in_array($moment->situation, [$turn[1], 'short'], true) && ($moment->match['number'] ?? $turn[2]) === $turn[2];

        expect($isIn($before) || $isIn($after))->toBeTrue('second '.$second)
            ->and($moment->situation !== 'closing' || $before[1] === 'closing')->toBeTrue('final result, second '.$second)
            ->and(($moment->match['number'] ?? 1) - $before[2] <= ($before[1] === 'playing' ? 0 : 1))->toBeTrue('pair, second '.$second);
    }
    expect(LiveShowMoment::at($plan, $plan['end_second'])->situation)->toBe('over');
})->with(fn (): array => array_map(fn (array $programme): array => [$programme], liveFixture('show-plans')));

it('knows the lengths that the service plays', function (): void {
    $source = (string) file_get_contents(base_path('realtime/live/show/timeline.cjs'));

    foreach (['PAIR' => LiveShowMoment::PAIR_SECONDS, 'RESULT' => LiveShowMoment::RESULT_SECONDS, 'TABLE' => LiveShowMoment::TABLE_SECONDS, 'LONG_TABLE' => LiveShowMoment::LONG_TABLE_SECONDS] as $name => $seconds) {
        expect($source)->toContain('const '.$name.'_MS = '.($seconds * 1000).';');
    }
});

it('counts the result once the final has been on air', function (): void {
    $session = liveStartShow();
    $start = $session->starts_at->copy()->addSeconds(20);
    $this->travelTo($start->copy()->addMilliseconds(900));
    liveShowReport($session, livePlan())->assertOk();

    $this->travelTo($start->copy()->addSeconds(499)->addMilliseconds(950));
    liveShowReport($session, null)->assertOk();
    expect($session->fresh()->show_counted_at)->toBeNull();

    $this->travelTo($start->copy()->addSeconds(500));
    liveShowReport($session, null)->assertOk();
    $counted = $session->fresh()->show_counted_at;
    expect($counted?->getTimestamp())->toBe($start->getTimestamp() + 500);

    $this->travel(10)->seconds();
    liveShowReport($session, null)->assertOk();
    expect($session->fresh()->show_counted_at?->equalTo($counted))->toBeTrue();
});

it('counts a hidden tournament and one whose first report came after the final', function (): void {
    $session = liveStartShow();
    $firstFrame = now()->getTimestampMs();
    $this->live->hide($this->admin);
    $this->travel(600)->seconds();
    liveShowReport($session, livePlan(), ['first_frame_at' => $firstFrame, 'shown' => 'card'])->assertOk();

    expect($session->fresh()->show_counted_at)->not->toBeNull();
});

it('counts a final that is over when the stop comes before the next report', function (int $reported, int $stopped, bool $isCounted, array $report = []): void {
    $session = liveStartShow();
    $start = $session->starts_at->copy();
    $this->travelTo($start->copy()->addSeconds($reported));
    liveShowReport($session, livePlan(), ['first_frame_at' => $start->getTimestampMs(), ...$report])->assertOk();
    expect($session->fresh()->show_counted_at)->toBeNull();

    $this->travelTo($start->copy()->addSeconds($stopped));
    $this->live->stop($this->admin);
    $this->travel(5)->seconds();
    $this->live->stop($this->admin);
    liveShowReport($session, null, ['phase' => 'stopping'])->assertOk();

    expect($session->fresh()->show_counted_at?->getTimestamp())->toBe($isCounted ? $start->getTimestamp() + $stopped : null)
        ->and($session->fresh()->desired)->toBe('off');
})->with([
    'one second after the final' => [498, 501, true],
    'one second before the final' => [498, 499, false],
    'the last report is just fresh' => [499, 509, true],
    'the last report is stale' => [499, 510, false],
    'the last report was not live' => [498, 501, false, ['phase' => 'starting']],
]);

it('does not count what was not played to the end', function (Closure $change, array $report, ?array $plan = null): void {
    $session = liveStartShow();
    liveShowReport($session, $plan ?? livePlan())->assertOk();
    $change($this->live, $this->admin);
    $this->travel(600)->seconds();
    liveShowReport($session, null, $report)->assertOk();

    expect($session->fresh()->show_counted_at)->toBeNull();
})->with([
    'stopped' => [fn (LiveBroadcastService $live, User $admin) => $live->stop($admin), ['phase' => 'stopping']],
    'stopped, the report is behind' => [fn (LiveBroadcastService $live, User $admin) => $live->stop($admin), ['phase' => 'live']],
    'the picture does not go out' => [fn () => null, ['phase' => 'starting']],
    'ended' => [fn () => null, ['phase' => 'ended']],
    'without a champion' => [fn () => null, ['phase' => 'live'], fn () => liveEmptyPlan()],
]);

it('adds up the points of the month', function (): void {
    livePlayedShow('2026-12-05 10:00', livePlan());
    livePlayedShow('2026-12-06 10:00', livePlan(['format' => 'knockout8', 'champion' => 'lucky', 'finalist' => 'sage', 'half' => ['counter', 'hasty']]));
    livePlayedShow('2026-12-07 10:00', livePlan(['format' => 'groups', 'champion' => 'sage', 'finalist' => 'lucky', 'half' => ['counter', 'swift']]), ['locale' => 'en']);
    livePlayedShow('2026-12-08 10:00', livePlan(), ['show_counted_at' => null]);

    expect(LiveShow::pointsOfTheMonth(Carbon::parse('2026-12-28 12:00', 'Asia/Tashkent')))->toBe([
        'sage' => 3 + 3 + 5, 'counter' => 2, 'steady' => 1, 'watcher' => 0, 'stubborn' => 0, 'lucky' => 5 + 3, 'swift' => 1, 'hasty' => 1,
    ]);
});

it('gives a tournament to the month in Tashkent in which it began', function (string $timezone): void {
    config()->set('app.timezone', $timezone);
    $before = date_default_timezone_get();
    date_default_timezone_set($timezone);

    try {
        livePlayedShow('2026-11-30 23:50', livePlan(), ['show_counted_at' => Carbon::parse('2026-12-01 00:20', 'Asia/Tashkent')->setTimezone($timezone)]);
        $points = fn (string $moment): int => LiveShow::pointsOfTheMonth(Carbon::parse($moment, 'Asia/Tashkent')->setTimezone($timezone))['sage'];

        expect([$points('2026-11-30 23:59'), $points('2026-12-01 00:00'), $points('2026-10-31 23:59')])->toBe([3, 0, 0]);
        livePlayedShow('2026-12-01 00:00', livePlan());
        expect([$points('2026-11-30 23:59'), $points('2026-12-01 00:00')])->toBe([3, 3]);

        $this->travelTo(Carbon::parse('2026-12-31 23:50', 'Asia/Tashkent'));
        expect(liveStartShow()->show_setup['points']['sage'])->toBe(3);
        $this->travelTo(Carbon::parse('2027-01-01 00:00:01', 'Asia/Tashkent'));
        expect(liveStartShow()->show_setup['points']['sage'])->toBe(0);
    } finally {
        date_default_timezone_set($before);
    }
})->with(['Asia/Tashkent', 'UTC']);

it('goes on in the question file of the language', function (): void {
    $root = liveShowFiles(['uz' => [], 'en' => []]);
    config()->set('live.show_locales', ['uz', 'en']);
    $play = function (string $locale, ?array $used): array {
        $session = liveStartShow(locale: $locale);
        $used === null || liveShowReport($session, livePlan(['used' => $used]))->assertOk();

        return array_values($session->show_setup['cursor']);
    };

    expect($play('uz', [46, 43]))->toBe([0, 0])
        ->and($play('uz', [10, 8]))->toBe([46, 43])
        ->and($play('en', [5, 5]))->toBe([0, 0])
        ->and($play('uz', null))->toBe([56, 51])
        ->and($play('uz', [1, 2]))->toBe([56, 51])
        ->and($play('uz', null))->toBe([57, 53])
        ->and($play('en', null))->toBe([5, 5]);
    File::deleteDirectory($root);
});

it('takes more used places than the matches could have asked for', function (): void {
    liveShowReport(liveStartShow(), livePlan(['used' => [1000, 91]]))->assertOk();

    expect(array_values(liveStartShow()->show_setup['cursor']))->toBe([1000, 91]);
});

it('keeps a plan that arrives while a command is under way', function (): void {
    $session = liveStartShow();
    liveShowService(control: function (Request $request) use ($session) {
        liveShowReport($session, livePlan(), ['revision' => 1])->assertOk();

        return liveSigned(['applied' => true, 'shown' => 'card', 'sound' => null])($request);
    });

    $result = $this->live->hide($this->admin);

    expect($result->isConfirmed())->toBeTrue()
        ->and($session->fresh()->show_plan)->toEqual(livePlan())
        ->and($session->fresh()->only(['hidden', 'revision', 'picture_revision']))->toBe(['hidden' => true, 'revision' => 2, 'picture_revision' => 2]);
});

it('switches the sound without a new picture', function (): void {
    $session = liveStartShow();
    liveShowReport($session, livePlan(), ['sound' => ['music' => true, 'effects' => true]])->assertOk();
    expect($session->fresh()->isSoundOnAir())->toBeTrue();
    $order = null;
    liveShowService(control: function (Request $request) use (&$order) {
        $order = $request->data()['session'];

        return liveSigned(['applied' => true, 'shown' => 'game', 'sound' => ['music' => false, 'effects' => true]])($request);
    });

    $result = $this->live->setSound($this->admin, 'music', false);

    expect($order)->toMatchArray(['revision' => 2, 'picture_revision' => 1, 'sound' => ['music' => false, 'effects' => true]])
        ->and($result->isConfirmed())->toBeTrue()
        ->and($result->isSoundOnAir())->toBeTrue()
        ->and(AdminAuditLog::query()->where('action', 'live.sound_saved')->sole()->context)->toMatchArray(['music' => false, 'effects' => true, 'result' => 'saved']);

    $session->update(['source' => 'demo']);
    expect(liveShowRefusal(fn () => $this->live->setSound($this->admin, 'music', true)))->toBe('not_room');
});

it('confirms the tournament by its picture, not by the sound', function (array $stored, bool $isConfirmed): void {
    $session = liveStartShow();
    $session->update(['phase' => 'live', 'revision' => 5, 'picture_revision' => 4, ...$stored]);

    expect($session->fresh()->isConfirmed())->toBe($isConfirmed);
})->with([
    'shown' => [['confirmed_revision' => 4, 'game_revision' => 4, 'shown' => 'game'], true],
    'the proof of an earlier picture' => [['confirmed_revision' => 5, 'game_revision' => 3, 'shown' => 'card'], false],
    'a later order that only changed the sound' => [['confirmed_revision' => 5, 'game_revision' => 5, 'shown' => 'game'], true],
    'not acknowledged' => [['confirmed_revision' => 3, 'game_revision' => 3, 'shown' => 'game'], false],
    'hidden' => [['hidden' => true, 'confirmed_revision' => 4, 'shown' => 'card'], true],
    'hidden, still seen' => [['hidden' => true, 'confirmed_revision' => 4, 'shown' => 'game'], false],
    'only the sound changed since the start' => [['revision' => 2, 'picture_revision' => 1, 'confirmed_revision' => 1, 'shown' => 'card'], true],
    'the old bot show asks for its last order' => [['source' => 'demo', 'confirmed_revision' => 4, 'game_revision' => 4, 'shown' => 'game'], false],
]);

it('knows when the tournament has no sound on air', function (array $stored, bool $isSilent): void {
    $session = liveStartShow();
    $session->update(['phase' => 'live', 'last_report_at' => now(), 'confirmed_revision' => 1, 'shown' => 'game', ...$stored]);

    expect($session->fresh()->isSilent())->toBe($isSilent);
})->with([
    'on air' => [[], false],
    'the break picture in place of the stage' => [['shown' => 'card'], true],
    'hidden' => [['hidden' => true, 'shown' => 'card'], true],
    'starting' => [['phase' => 'starting'], true],
]);

it('refuses what belongs to a real match', function (): void {
    liveStartShow();

    foreach ([fn () => $this->live->putOnAir($this->admin, LIVE_TEST_ROOM, LIVE_TEST_PEOPLE), fn () => $this->live->takeOffAir($this->admin), fn () => $this->live->saveCaption($this->admin, 'Final')] as $action) {
        expect(liveShowRefusal($action))->toBe('not_room');
    }
});

it('locks the tournament in the form until its questions are approved', function (): void {
    config()->set('live.show_locales', []);
    liveChannel();
    liveShowService();

    Livewire::test(LiveBroadcast::class)
        ->mountAction('start')
        ->assertMountedActionModalSee([__('admin.live_broadcast.sources.show'), __('admin.live_broadcast.refusals.show_locked')])
        ->setActionData(['source' => 'show', 'locale' => 'uz', 'minutes' => 30])
        ->callMountedAction()
        ->assertHasActionErrors(['source']);
    expect(LiveSession::query()->count())->toBe(0)->and(liveCallsTo('/state'))->toBe(0);
});

it('neither offers nor starts a configured language whose questions were not approved', function (): void {
    config()->set('live.show_locales', ['uz', 'en']);
    liveChannel();
    liveShowService();

    expect(LiveShow::locales())->toBe(['uz']);
    Livewire::test(LiveBroadcast::class)
        ->mountAction('start')
        ->setActionData(['source' => 'show', 'locale' => 'en', 'minutes' => 30])
        ->callMountedAction()
        ->assertHasActionErrors(['locale']);
    expect(liveShowRefusal(fn () => $this->live->start($this->admin, 'en', 45, 'show')))->toBe('invalid_locale')
        ->and(LiveSession::query()->count())->toBe(0)
        ->and(liveCallsTo('/state'))->toBe(0)
        ->and(liveShowRefusal(fn () => $this->live->start($this->admin, 'uz', 45, 'show')))->toBeNull();
});

it('refuses the tournament when its files are not the approved ones', function (string $file, ?string $content): void {
    $root = liveShowFiles(['en' => ['0123456789ab', 'ba9876543210']]);
    config()->set('live.show_locales', ['en']);
    liveChannel();
    liveShowService();
    expect(LiveShow::locales())->toBe(['en']);

    $path = $root.'/realtime/live/'.$file;
    $content === null ? File::delete($path) : File::append($path, $content);

    expect(LiveShow::locales())->toBe([])
        ->and(liveShowRefusal(fn () => $this->live->start($this->admin, 'en', 45, 'show')))->toBe('show_locked')
        ->and(LiveSession::query()->count())->toBe(0)
        ->and(liveCallsTo('/state'))->toBe(0);
    File::deleteDirectory($root);
})->with([
    'questions changed' => ['show/questions/en.json', ' '],
    'words changed' => ['stage/show/words/en.json', ' '],
    'code changed' => ['stage/show/art/qr-en.svg', ' '],
    'questions gone' => ['show/questions/en.json', null],
    'record gone' => ['show/questions/approved.json', null],
    'record damaged' => ['show/questions/approved.json', '}'],
]);

it('takes no approval from a record of another shape', function (mixed $approval): void {
    $root = liveShowFiles(['en' => []]);
    config()->set('live.show_locales', ['en']);
    $record = $root.'/realtime/live/show/questions/approved.json';
    $approved = json_decode(File::get($record), true)['en'];
    File::put($record, json_encode(['en' => $approval($approved)]));

    expect(LiveShow::locales())->toBe([]);
    File::deleteDirectory($root);
})->with([
    'the digest alone' => [fn () => fn (array $approved): string => $approved['digest']],
    'without the struck list' => [fn () => fn (array $approved): array => ['digest' => $approved['digest']]],
    'another struck list' => [fn () => fn (array $approved): array => [...$approved, 'struck' => ['0123456789ab']]],
    'without the digest' => [fn () => fn (array $approved): array => ['struck' => []]],
]);

it('offers the languages and durations of the chosen kind', function (): void {
    $root = liveShowFiles(['en' => []]);
    config()->set('live.show_locales', ['en']);
    liveChannel();
    liveShowService();

    $page = Livewire::test(LiveBroadcast::class)->mountAction('start')->setActionData(['minutes' => 60]);
    $form = fn (): string => html_entity_decode(strip_tags((string) $page->instance()->getSchema('mountedActionSchema0')?->toHtml()), ENT_QUOTES);
    expect($form())->toContain(__('admin.live_broadcast.source_help.show'))->toContain('60 daqiqa')->not->toContain('turnir taxminan');

    $question = fn (): string => (string) $page->instance()->getMountedAction()->getModalDescription();
    expect($question())->toContain('Tanlangan vaqt tugagach')->not->toContain('Turnir tugagach');

    $page->setActionData(['source' => 'show'])->assertActionDataSet(['locale' => 'en', 'minutes' => 30]);
    expect($question())->toContain('Turnir tugagach')->not->toContain('Tanlangan vaqt tugagach');
    expect($form())->toContain('15 daqiqa (turnir taxminan 11 daqiqa)', '30 daqiqa (turnir taxminan 24 daqiqa)', '45 daqiqa (turnir taxminan 42 daqiqa)', __('admin.live_broadcast.show.locale_help'))
        ->not->toContain(__('admin.live_broadcast.refusals.show_locked'));

    $page->setActionData(['minutes' => 60, 'locale' => 'uz'])->callMountedAction()->assertHasActionErrors(['minutes', 'locale']);
    $page->setActionData(['minutes' => 45, 'locale' => 'en'])->callMountedAction()->assertHasNoActionErrors();
    expect(LiveSession::query()->sole()->only(['source', 'locale']))->toBe(['source' => 'show', 'locale' => 'en'])
        ->and(LiveSession::query()->sole()->starts_at->diffInMinutes(LiveSession::query()->sole()->ends_at))->toBe(45.0);
    File::deleteDirectory($root);
});

it('tells where the tournament stands and no result before its time', function (): void {
    $this->freezeSecond();
    $session = liveStartShow();
    $start = now()->copy();
    $see = function (int $second, array $seen, array $unseen = [], array $report = []) use ($session, $start): void {
        test()->travelTo($start->copy()->addSeconds($second));
        liveShowReport($session, livePlan(), ['first_frame_at' => $start->getTimestampMs(), ...$report])->assertOk();
        $page = Livewire::test(LiveBroadcast::class);
        $page->assertSeeText($seen);
        foreach (['21 : 17', '19 : 18', ...$unseen] as $text) {
            $page->assertDontSeeText($text);
        }
    };

    Livewire::test(LiveBroadcast::class)->assertSeeText('Turnir hali boshlanmadi')->assertDontSeeText('Haqiqiy');
    $see(81, ['Turnir ochilmoqda', "Birinchi o'yingacha", '0:01'], ['Donishmand', 'Sabrli']);
    $see(82, ["Yarim final: 1-o'yin, jami 3 ta", 'Donishmand va Chaqqon', "O'yin tugashiga", '2:04'], ['Sabrli', 'Shoshqaloq', 'Final:']);
    $see(206, ["Yarim final: 1-o'yin tugadi", "Keyingi o'yingacha", '0:16'], ['Sabrli', 'Shoshqaloq']);
    $see(345, ["Yarim final: 2-o'yin, jami 3 ta", 'Sabrli va Shoshqaloq'], ['Donishmand']);
    $see(346, ["Yarim final: 2-o'yin tugadi"], ['Donishmand', 'Final:']);
    $see(499, ["Final: 3-o'yin, jami 3 ta", 'Donishmand va Sabrli', '0:01'], ["oy hisobiga qo'shildi"]);
    $see(500, ['Final tugadi', "Turnir natijasi oy hisobiga qo'shildi.", '1:16'], ['Donishmand', 'Sabrli']);
    $see(540, ['Efir tugashiga', '0:36', "Avval final natijasi, keyin oy natijalari ko'rsatiladi."]);
    $see(576, ['Turnir tugadi']);
    expect(LiveShowMoment::at(liveEmptyPlan(), 100)->secondsLeft)->toBe(30);
});

it('does not tell the tournament while the broadcast closes', function (): void {
    $session = liveStartShow();
    liveShowReport($session, livePlan())->assertOk();
    $title = __('admin.live_broadcast.show.title');
    Livewire::test(LiveBroadcast::class)->assertSeeText($title);

    $this->live->stop($this->admin);
    liveShowReport($session, null, ['phase' => 'stopping'])->assertOk();
    expect($session->fresh()->isActive())->toBeTrue();
    Livewire::test(LiveBroadcast::class)->assertDontSeeText([$title, 'Donishmand']);
});

it('has one end on both clocks of the page', function (): void {
    $session = liveStartShow(15);
    $start = $session->starts_at->copy();
    $left = function (float $second) use ($start): string {
        test()->travelTo($start->copy()->addMilliseconds((int) ($second * 1000)));
        $page = Livewire::test(LiveBroadcast::class);

        return $page->instance()->getSchema('content')->getComponent(fn ($part): bool => $part instanceof TextEntry && $part->getName() === 'time_left')->getState();
    };
    expect($left(10))->toBe('00:14:50');

    $this->travelTo($start->copy()->addSeconds(20));
    liveShowReport($session, livePlan(), ['first_frame_at' => $start->getTimestampMs() + 20000])->assertOk();
    expect($left(20))->toBe('00:09:36')
        ->and($left(556.4))->toBe('00:00:40')
        ->and(LiveShowMoment::of($session->fresh())->secondsLeft)->toBe(40)
        ->and($left(700))->toBe('00:00:00');

    $session->fresh()->update(['ends_at' => $start->copy()->addSeconds(300)]);
    expect($left(200))->toBe('00:01:40');
    $session->fresh()->update(['source' => 'demo', 'ends_at' => $start->copy()->addSeconds(900)]);
    expect($left(200))->toBe('00:11:40');
});

it('offers every duration with the length that the engine fills', function (): void {
    expect(array_keys(LiveShow::LENGTHS))->toBe(config('live.durations.show'));

    foreach (liveFixture('show-plans') as ['minutes' => $minutes, 'plan' => $plan]) {
        $plan['matches'] === [] || expect($plan['end_second'] / 60)->toEqualWithDelta(LiveShow::LENGTHS[$minutes], 2);
    }
});

it('speaks of the tournament where a match could be meant, and only then', function (): void {
    $session = liveStartShow();
    liveShowReport($session, livePlan(), ['reason' => 'picture_lost'])->assertOk();
    $own = ['Turnirni yashirish', 'Turnir tasviri uzilib-uzilib'];
    $others = ["O'yinni yashirish", "O'yin tasviri uzilib-uzilib"];

    $page = Livewire::test(LiveBroadcast::class)->assertSeeText($own)->assertDontSeeText($others)->callAction('hide');
    $page->assertNotified('Turnir yashirilgani hali tasdiqlanmadi')->assertSeeText('Turnir yashirilmoqda, hali tasdiqlanmadi.');
    liveShowReport($session, null, ['shown' => 'card'])->assertOk();
    Livewire::test(LiveBroadcast::class)->assertSeeText("Turnirni ko'rsatish")->mountAction('resume')->assertMountedActionModalSee("Turnir yana ko'rsatilsinmi?");

    $session->fresh()->update(['source' => 'demo', 'hidden' => false, 'reason' => 'picture_lost']);
    Livewire::test(LiveBroadcast::class)->assertSeeText($others)->assertDontSeeText($own);
});

it('says when viewers do not see the tournament', function (): void {
    $session = liveStartShow();
    liveShowReport($session, livePlan())->assertOk();
    $this->travel(100)->seconds();
    liveShowReport($session, null, ['shown' => 'card', 'reason' => 'picture_lost'])->assertOk();
    Livewire::test(LiveBroadcast::class)->assertSeeText(['Donishmand va Chaqqon', __('admin.live_broadcast.match.sees.card'), __('admin.live_broadcast.match.situations.not_reaching.help')])
        ->assertDontSeeText(__('admin.live_broadcast.show.situations.playing.help'));

    $this->live->hide($this->admin);
    liveShowReport($session, null, ['shown' => 'card'])->assertOk();
    Livewire::test(LiveBroadcast::class)->assertSeeText(['Donishmand va Chaqqon', __('admin.live_broadcast.show.goes_on')])
        ->mountAction('resume')->assertMountedActionModalSee(__('admin.live_broadcast.confirm.resume_show'));

    $this->travel(30)->seconds();
    Livewire::test(LiveBroadcast::class)->assertSeeText("Turnir holati noma'lum")->assertDontSeeText('Donishmand');
});

it('warns that a stop before the end of the final does not count', function (): void {
    $session = liveStartShow();
    liveShowReport($session, livePlan())->assertOk();
    $dialog = fn () => Livewire::test(LiveBroadcast::class)->mountAction('stop');

    $dialog()->assertMountedActionModalSee(__('admin.live_broadcast.confirm.stop_show'));
    $this->travel(500)->seconds();
    liveShowReport($session, null)->assertOk();
    $dialog()->assertMountedActionModalSee(__('admin.live_broadcast.confirm.stop_body'))->assertMountedActionModalDontSee(__('admin.live_broadcast.confirm.stop_show'));
});

it('names the end of the programme', function (): void {
    $session = liveStartShow();
    liveShowReport($session, livePlan())->assertOk();
    $this->travel(580)->seconds();
    liveShowReport($session, null)->assertOk();
    liveShowReport($session, null, ['phase' => 'ended', 'reason' => 'show_done'])->assertOk();

    expect($session->fresh()->isActive())->toBeFalse();
    Livewire::test(LiveBroadcast::class)->assertSeeText(__('admin.live_broadcast.reasons.show_done'))->assertDontSeeText(__('admin.live_broadcast.show.title'));
});

it('says when a tournament was cut off before its result', function (Closure $plan, int $second, string $reason, bool $isCut): void {
    $session = liveStartShow();
    liveShowReport($session, $plan())->assertOk();
    $this->travel($second)->seconds();
    liveShowReport($session, null, ['reason' => $reason])->assertOk();
    Livewire::test(LiveBroadcast::class)->assertDontSeeText('oxirigacha yetmay');

    liveShowReport($session, null, ['phase' => 'ended', 'reason' => $reason])->assertOk();
    $text = __('admin.live_broadcast.reasons.'.$reason);
    $page = Livewire::test(LiveBroadcast::class);
    $isCut
        ? $page->assertSeeText("Turnir oxirigacha yetmay tugadi, natijasi oy hisobiga qo'shilmadi")->assertDontSeeText($text)
        : $page->assertSeeText($text)->assertDontSeeText('oxirigacha yetmay');
})->with([
    'before the final result' => [fn () => livePlan(), 300, 'show_done', true],
    'after the final result' => [fn () => livePlan(), 580, 'show_done', false],
    'a programme without a match' => [fn () => liveEmptyPlan(), 130, 'show_done', false],
    'another reason' => [fn () => livePlan(), 300, 'encoder_exit', false],
]);

it('has the sound switches and no match section on the page of the tournament', function (): void {
    $session = liveStartShow();
    liveShowReport($session, livePlan())->assertOk();
    liveShowService();

    Livewire::test(LiveBroadcast::class)
        ->assertSeeHtml(['id="live-sound-music"', 'id="live-sound-effects"'])
        ->assertSeeText(__('admin.live_broadcast.sound.help_show'))
        ->assertDontSeeText([__('admin.live_broadcast.sound.help'), __('admin.live_broadcast.match.title')])
        ->assertDontSeeHtml('id="live-caption"')
        ->call('setSound', 'effects', false);
    expect($session->fresh()->only(['effects_on', 'picture_revision']))->toBe(['effects_on' => false, 'picture_revision' => 1]);

    liveGame(null, state: Http::failedConnection());
    Livewire::test(LiveBroadcast::class)
        ->assertSeeText(__('admin.live_broadcast.refusals.sound_silent'))
        ->assertDontSeeText([__('admin.live_broadcast.sound.help_show'), __('admin.live_broadcast.sound.help')])
        ->assertDontSeeHtml('live-sound-help');
});

it('calls the characters and the stages as the picture does', function (string $locale): void {
    $words = json_decode((string) file_get_contents(base_path('realtime/live/stage/show/words/'.$locale.'.json')), true, flags: JSON_THROW_ON_ERROR);
    $show = trans('admin.live_broadcast.show', [], $locale);

    expect($show['characters'])->toBe(array_map(fn (array $character): string => $character['name'], $words['characters']))
        ->and(array_keys($show['characters']))->toBe(LiveShow::CHARACTERS)
        ->and($show['stages'])->toBe($words['stages'])
        ->and(array_keys($show['stages']))->toBe(LiveShow::STAGES);
    foreach (LiveShowMoment::SITUATIONS as $situation) {
        expect($show['situations'][$situation])->toHaveKeys(['title', 'help']);
    }
    foreach (['sources.show', 'source_help.show', 'reasons.show_done', 'reasons.show_cut', 'confirm.start_show', 'refusals.show_locked', 'confirm.stop_show', 'confirm.resume_show', 'sound.help_show'] as $key) {
        expect(Lang::hasForLocale('admin.live_broadcast.'.$key, $locale))->toBeTrue($key);
    }
})->with(['uz', 'en']);

it('runs the migration of the tournament again on a half changed table', function (): void {
    $migration = require database_path('migrations/2026_12_28_200000_add_show_to_live_sessions_table.php');
    $columns = ['show_setup', 'show_plan', 'show_counted_at'];
    $migration->up();
    DB::statement('alter table live_sessions drop column show_plan');
    $migration->up();

    expect(Schema::hasColumns('live_sessions', $columns))->toBeTrue()
        ->and(liveSession()->fresh()->only($columns))->toBe(['show_setup' => null, 'show_plan' => null, 'show_counted_at' => null]);
    $migration->down();
    expect(array_intersect($columns, Schema::getColumnListing('live_sessions')))->toBe([]);
});
