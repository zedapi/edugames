<?php

require_once __DIR__.'/Support.php';

use App\Filament\Resources\ChessArenas\ChessArenaResource;
use App\Filament\Resources\ChessArenas\Pages\CreateChessArena;
use App\Filament\Resources\ChessArenas\Pages\EditChessArena;
use App\Filament\Resources\ChessArenas\Pages\ListChessArenas;
use App\Filament\Resources\ChessReports\Pages\ListChessReports;
use App\Models\ChessArena;
use App\Models\ChessArenaPlayer;
use App\Models\ChessBlock;
use App\Models\ChessGame;
use App\Models\ChessLessonProgress;
use App\Models\ChessRating;
use App\Models\ChessReport;
use App\Models\DailyGameStat;
use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Profile\AccountDeletionService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    chessEnable();
    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel('admin');
    $this->superadmin = User::factory()->create();
    $this->superadmin->assignRole(config('admin.roles.superadmin'));
});

function chessArenaFormData(array $overrides = []): array
{
    return [
        'title' => 'Juma arenasi',
        'time_control' => '5+3',
        'starts_at' => now()->addHour()->format('Y-m-d H:i:s'),
        'ends_at' => now()->addHour()->addMinutes(60)->format('Y-m-d H:i:s'),
        ...$overrides,
    ];
}

it('creates an arena with a public id and the author', function (): void {
    Livewire::actingAs($this->superadmin, 'admin')
        ->test(CreateChessArena::class)
        ->fillForm(chessArenaFormData())
        ->call('create')
        ->assertHasNoFormErrors();

    $arena = ChessArena::query()->sole();

    expect($arena->title)->toBe('Juma arenasi')
        ->and($arena->created_by)->toBe($this->superadmin->getKey())
        ->and($arena->public_id)->toMatch('/^[0-9a-f-]{36}$/');
});

it('refuses an arena that starts in less than five minutes', function (): void {
    Livewire::actingAs($this->superadmin, 'admin')
        ->test(CreateChessArena::class)
        ->fillForm(chessArenaFormData([
            'starts_at' => now()->addMinutes(4)->format('Y-m-d H:i:s'),
            'ends_at' => now()->addMinutes(64)->format('Y-m-d H:i:s'),
        ]))
        ->call('create')
        ->assertHasFormErrors(['starts_at']);

    expect(ChessArena::query()->count())->toBe(0);
});

it('accepts an arena that starts in exactly five minutes', function (): void {
    Livewire::actingAs($this->superadmin, 'admin')
        ->test(CreateChessArena::class)
        ->fillForm(chessArenaFormData([
            'starts_at' => now()->addMinutes(6)->format('Y-m-d H:i:s'),
            'ends_at' => now()->addMinutes(66)->format('Y-m-d H:i:s'),
        ]))
        ->call('create')
        ->assertHasNoFormErrors();
});

it('refuses an arena shorter than 20 or longer than 180 minutes and accepts the borders', function (int $minutes, bool $valid): void {
    $start = now()->addHour();

    $component = Livewire::actingAs($this->superadmin, 'admin')
        ->test(CreateChessArena::class)
        ->fillForm(chessArenaFormData([
            'starts_at' => $start->format('Y-m-d H:i:s'),
            'ends_at' => $start->copy()->addMinutes($minutes)->format('Y-m-d H:i:s'),
        ]))
        ->call('create');

    $valid ? $component->assertHasNoFormErrors() : $component->assertHasFormErrors(['ends_at']);
    expect(ChessArena::query()->count())->toBe($valid ? 1 : 0);
})->with([
    '19 minutes' => [19, false],
    '20 minutes' => [20, true],
    '180 minutes' => [180, true],
    '181 minutes' => [181, false],
]);

it('refuses a control outside the three arena controls', function (): void {
    Livewire::actingAs($this->superadmin, 'admin')
        ->test(CreateChessArena::class)
        ->fillForm(chessArenaFormData(['time_control' => '15+10']))
        ->call('create')
        ->assertHasFormErrors(['time_control']);
});

it('edits an arena that has not started and refuses one that has', function (): void {
    $upcoming = chessArena(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)]);
    $started = chessArena();

    $this->actingAs($this->superadmin, 'admin');

    expect(ChessArenaResource::canEdit($upcoming))->toBeTrue()
        ->and(ChessArenaResource::canEdit($started))->toBeFalse();

    Livewire::actingAs($this->superadmin, 'admin')
        ->test(EditChessArena::class, ['record' => $upcoming->getKey()])
        ->fillForm(['title' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($upcoming->fresh()->title)->toBe('Renamed');

    Livewire::actingAs($this->superadmin, 'admin')
        ->test(EditChessArena::class, ['record' => $started->getKey()])
        ->assertForbidden();
});

it('cancels a running arena from the list and refuses to cancel a finished one', function (): void {
    $running = chessArena();
    $finished = chessArena(['starts_at' => now()->subHours(3), 'ends_at' => now()->subHours(2)]);

    Livewire::actingAs($this->superadmin, 'admin')
        ->test(ListChessArenas::class)
        ->callTableAction('cancel', $running)
        ->assertHasNoTableActionErrors();

    expect($running->fresh()->cancelled_at)->not->toBeNull()
        ->and($running->fresh()->status())->toBe('cancelled')
        ->and($finished->fresh()->cancelled_at)->toBeNull();

    Livewire::actingAs($this->superadmin, 'admin')
        ->test(ListChessArenas::class)
        ->assertTableActionHidden('cancel', $finished);
});

it('keeps the arena pages and the report list away from an admin without games.manage', function (): void {
    $support = User::factory()->admin()->create();
    $support->syncRoles([]);
    $support->givePermissionTo(config('admin.permissions.support_view'));

    Livewire::actingAs($support, 'admin')->test(ListChessArenas::class)->assertForbidden();
    Livewire::actingAs($support, 'admin')->test(ListChessReports::class)->assertForbidden();
});

it('lets an admin with games.manage read the reports, read-only', function (): void {
    $manager = User::factory()->admin()->create();
    $manager->syncRoles([]);
    $manager->givePermissionTo(config('admin.permissions.games_manage'));
    chessUser(11, 'malika.sh');
    chessUser(12, 'jasur_07');
    chessStore();
    $game = ChessGame::query()->firstOrFail();
    $report = ChessReport::query()->create([
        'chess_game_id' => $game->getKey(),
        'reporter_user_id' => 11,
        'reported_user_id' => 12,
        'reason' => 'cheating',
        'created_at' => now(),
    ]);

    Livewire::actingAs($manager, 'admin')
        ->test(ListChessReports::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$report]);

    expect(Illuminate\Support\Facades\Gate::forUser($manager)->allows('update', $report))->toBeFalse()
        ->and(Illuminate\Support\Facades\Gate::forUser($manager)->allows('delete', $report))->toBeFalse();
});

it('shows a persisted chess play in the admin statistics and in all games', function (): void {
    $this->partialMock(DailyAnalyticsService::class, function ($mock): void {
        $mock->shouldReceive('pendingFreeGamePlaysByDate')->andReturn(['available' => true, 'days' => []]);
    });
    DailyGameStat::query()->create([
        'game_context' => DailyAnalyticsService::CONTEXT_FREE_GAME,
        'game_key' => 'chess',
        'subject_key' => '',
        'stat_date' => now()->subDay()->toDateString(),
        'plays_count' => 7,
    ]);
    $service = app(AdminDashboardAnalyticsService::class);

    expect($service->freeGameKeys())->toContain('chess')
        ->and($service->canonicalGameKey('chess'))->toBe('chess')
        ->and($service->freeGames($this->superadmin, 'chess', 'daily')['total'])->toBe(7)
        ->and($service->freeGames($this->superadmin, 'all', 'daily')['total'])->toBe(7);
});

it('reads a chess play as zero in the admin statistics when the flag is off', function (): void {
    config()->set('chess.enabled', false);
    $this->partialMock(DailyAnalyticsService::class, function ($mock): void {
        $mock->shouldReceive('pendingFreeGamePlaysByDate')->andReturn(['available' => true, 'days' => []]);
    });
    DailyGameStat::query()->create([
        'game_context' => DailyAnalyticsService::CONTEXT_FREE_GAME,
        'game_key' => 'chess',
        'subject_key' => '',
        'stat_date' => now()->subDay()->toDateString(),
        'plays_count' => 7,
    ]);

    expect(app(AdminDashboardAnalyticsService::class)->freeGames($this->superadmin, 'all', 'daily')['total'])->toBe(0);
});

it('deletes a live account, leaves the opponent the stored win and erases every row of the account', function (): void {
    $analytics = Mockery::mock(DailyAnalyticsService::class)->shouldIgnoreMissing();
    app()->instance(DailyAnalyticsService::class, $analytics);
    $leaver = chessUser(11, 'malika.sh');
    chessUser(12, 'jasur_07');
    $arena = chessArena();
    chessStore(['mode' => 'arena', 'arena_id' => $arena->public_id, 'white_user_id' => 12, 'black_user_id' => 11, 'ended_at' => now()->getTimestampMs()]);
    ChessLessonProgress::query()->create(['user_id' => 11, 'lesson' => 'rook', 'completed_at' => now()]);
    ChessBlock::query()->create(['user_id' => 11, 'blocked_user_id' => 12, 'created_at' => now()]);
    ChessBlock::query()->create(['user_id' => 12, 'blocked_user_id' => 11, 'created_at' => now()]);
    ChessReport::query()->create(['chess_game_id' => ChessGame::query()->value('id'), 'reporter_user_id' => 12, 'reported_user_id' => 11, 'reason' => 'other', 'created_at' => now()]);

    app(AccountDeletionService::class)->delete($leaver);

    $game = ChessGame::query()->sole();

    expect($game->white_user_id)->toBe(12)
        ->and($game->black_user_id)->toBeNull()
        ->and($game->result)->toBe('white')
        ->and(ChessRating::query()->where('user_id', 11)->exists())->toBeFalse()
        ->and(ChessArenaPlayer::query()->where('user_id', 11)->exists())->toBeFalse()
        ->and(ChessLessonProgress::query()->where('user_id', 11)->exists())->toBeFalse()
        ->and(ChessBlock::query()->count())->toBe(0)
        ->and(ChessReport::query()->count())->toBe(0)
        ->and(ChessRating::query()->where('user_id', 12)->value('games'))->toBe(1)
        ->and(ChessArenaPlayer::query()->where('user_id', 12)->value('points'))->toBe(2);

    $late = chessStore([
        'id' => (string) Illuminate\Support\Str::uuid(),
        'mode' => 'arena',
        'arena_id' => $arena->public_id,
        'white_user_id' => 12,
        'black_user_id' => 11,
        'ended_at' => now()->getTimestampMs(),
    ]);

    expect($late['note'])->toBe('opponent_deleted')
        ->and(ChessRating::query()->where('user_id', 11)->exists())->toBeFalse()
        ->and(ChessArenaPlayer::query()->where('user_id', 11)->exists())->toBeFalse();
});

it('erases the deleted account from the rejected chess results and keeps every other entry', function (): void {
    $leaver = chessUser(11, 'malika.sh');
    $entry = fn (int $white, int $black): string => json_encode(['payload' => chessResultPayload(['white_user_id' => $white, 'black_user_id' => $black]), 'detail' => null]);
    $redis = Mockery::mock();
    $redis->shouldReceive('hgetall')->once()->with('chess:v1:results:rejected')->andReturn([
        'g-white' => $entry(11, 12),
        'g-black' => $entry(12, 11),
        'g-other' => $entry(12, 13),
        'g-broken' => 'not json',
    ]);
    $redis->shouldReceive('hdel')->once()->with('chess:v1:results:rejected', 'g-white', 'g-black');
    Illuminate\Support\Facades\Redis::shouldReceive('connection')->with('chess')->andReturn($redis);

    app(AccountDeletionService::class)->delete($leaver);

    expect(User::query()->find(11))->toBeNull();
});

it('deletes the account even when the rejected chess results cannot be reached', function (): void {
    $leaver = chessUser(11, 'malika.sh');
    Illuminate\Support\Facades\Redis::shouldReceive('connection')->with('chess')->andThrow(new RuntimeException('redis down'));

    app(AccountDeletionService::class)->delete($leaver);

    expect(User::query()->find(11))->toBeNull();
});

it('reads the rejected chess results under the raw key the chess server writes', function (): void {
    $source = file_get_contents(base_path('realtime/lib/chess/store.cjs'));
    preg_match('/rejected:\s*"([^"]+)"/', (string) $source, $matches);

    expect($matches[1] ?? null)->toBe('chess:v1:results:rejected')
        ->and(config('database.redis.chess.options.prefix'))->toBe('');
});

it('allows the chess socket origin in the connect-src while the flag is on and only then', function (): void {
    config()->set('chess.socket_url', 'https://chess.edugames.test');
    app()->detectEnvironment(fn (): string => 'production');

    $policy = fn (): string => (string) app(App\Http\Middleware\SetSecurityHeaders::class)->handle(
        Illuminate\Http\Request::create('/uz/login'),
        fn (): Illuminate\Http\Response => new Illuminate\Http\Response,
    )->headers->get('Content-Security-Policy');

    expect($policy())->toContain('wss://chess.edugames.test');

    config()->set('chess.enabled', false);

    expect($policy())->not->toContain('chess.edugames.test');

    app()->detectEnvironment(fn (): string => 'testing');
});

it('allows the local chess server port in the connect-src for a local environment', function (): void {
    config()->set('chess.host', '127.0.0.1');
    config()->set('chess.port', 3300);

    $csp = (string) $this->get('/uz/login')->headers->get('Content-Security-Policy');

    expect($csp)->toContain('ws://127.0.0.1:3300')->toContain('http://localhost:3300');
});

it('adds chess to the catalogue and to the search index once the flag is on', function (): void {
    config()->set('games.catalog.chess', [
        'guest_playable' => false,
        'label' => 'chess.meta.title',
        'description' => 'chess.meta.description',
        'image' => 'images/games/chess.webp',
        'route_name' => 'games.chess.hub',
    ]);

    app(App\Services\Search\SearchDocumentIndexer::class)->indexStaticDocuments();

    $url = App\Models\SearchDocument::query()->where('document_key', 'static_game:uz:chess')->value('url');

    expect($url)->toBe('/uz/games/chess');
});
