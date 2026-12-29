<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

function playControlsSet(string $gameKey): array
{
    $owner = User::factory()->create();

    return [$owner, GameSetFactory::create($owner, $gameKey)];
}

it('drives the match-pairs home control from script, not a hard link', function (): void {
    [$owner, $set] = playControlsSet(GameContentService::GAME_MATCH_PAIRS);

    $html = $this->actingAs($owner)
        ->get('/uz/games/match-pairs/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)->toContain('id="mpHomeBtn"')
        ->and($html)->toContain('<button type="button" id="mpHomeBtn"')
        ->and($html)->toContain('id="mpViewControlsPanel"')
        ->and(substr_count($html, 'class="game-bg-picker'))->toBe(1);
});

it('gives grouping a scripted home control with a fallback url', function (): void {
    [$owner, $set] = playControlsSet(GameContentService::GAME_GROUPING);

    $html = $this->actingAs($owner)
        ->get('/uz/games/grouping/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-home-url="/uz"')
        ->and($html)->toContain('data-home')
        ->and($html)->toContain('data-view-controls')
        ->and($html)->toContain('data-view-panel');
});

it('gives tickets a scripted home control and a square notched card', function (): void {
    [$owner, $set] = playControlsSet(GameContentService::GAME_TICKETS);

    $html = $this->actingAs($owner)
        ->get('/uz/games/tickets/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)->toContain('goHome()')
        ->and($html)->toContain('aspect-square')
        ->and($html)->toContain('tk-card__perf')
        ->and($html)->toContain(':data-tone="tone(ticket.number)"')
        ->and($html)->toContain('class="view-controls view-controls--card is-collapsed"')
        ->and($html)->toContain('id="tkViewPanel"')
        ->and($html)->toContain('class="tk-grid"')
        ->and($html)->toContain(':data-opened="isOpened(ticket.id) ? \'true\' : \'false\'"');
});

it('renders the tickets play board outside the dashboard shell', function (): void {
    [$owner, $set] = playControlsSet(GameContentService::GAME_TICKETS);

    $html = $this->actingAs($owner)
        ->get('/uz/games/tickets/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain('app-shell-content')
        ->and($html)->not->toContain('mobile-bottom-nav')
        ->and($html)->not->toContain('class="app-sidebar')
        ->and($html)->toContain('scope: "page"')
        ->and($html)->toContain('class="tk-play"');
});

it('renders the grouping play board outside the dashboard shell', function (): void {
    [$owner, $set] = playControlsSet(GameContentService::GAME_GROUPING);

    $html = $this->actingAs($owner)
        ->get('/uz/games/grouping/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain('app-shell-content')
        ->and($html)->not->toContain('mobile-bottom-nav')
        ->and($html)->not->toContain('class="app-sidebar')
        ->and($html)->toContain('class="game-play-topbar"')
        ->and($html)->toContain('scope: "page"');
});

it('renders the mental-arithmetic play screen outside the dashboard shell', function (): void {
    $html = $this->get('/uz/games/mental-arithmetic')
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain('app-shell-content')
        ->and($html)->not->toContain('mobile-bottom-nav')
        ->and($html)->not->toContain('class="app-sidebar')
        ->and($html)->toContain('class="game-play-topbar"')
        ->and($html)->toContain('class="free-game-shell"');
});

it('keeps the third party recaptcha script off the mental-arithmetic screen', function (): void {
    config()->set('edugames.recaptcha.enabled', true);
    config()->set('edugames.recaptcha.site_key', 'test-site-key');

    $html = $this->get('/uz/games/mental-arithmetic')
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain('recaptcha/api.js');
});

it('keeps the third party recaptcha script off the standalone play screens', function (): void {
    config()->set('edugames.recaptcha.enabled', true);
    config()->set('edugames.recaptcha.site_key', 'test-site-key');

    foreach ([GameContentService::GAME_GROUPING => 'grouping', GameContentService::GAME_TICKETS => 'tickets'] as $gameKey => $path) {
        [$owner, $set] = playControlsSet($gameKey);

        $html = $this->actingAs($owner)
            ->get('/uz/games/'.$path.'/'.$set->uuid)
            ->assertOk()
            ->getContent();

        expect($html)->not->toContain('recaptcha/api.js');
    }
});

it('offers baraban no fullscreen retry affordance of its own', function (): void {
    [$owner, $set] = playControlsSet(GameContentService::GAME_BARABAN);

    $html = $this->actingAs($owner)
        ->get('/uz/games/baraban/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain('fullscreenRetryBtn')
        ->and($html)->not->toContain('baraban-view-btn--retry')
        ->and($html)->toContain('id="fullscreenBtn"')
        ->and($html)->toContain('id="spinButton"');
});

it('draws the baraban view controls with the shared icon component', function (): void {
    [$owner, $set] = playControlsSet(GameContentService::GAME_BARABAN);

    $html = $this->actingAs($owner)
        ->get('/uz/games/baraban/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain('<circle cx="12" cy="12" r="2.8" />')
        ->and($html)->not->toContain('baraban-view-controls')
        ->and($html)->not->toContain('baraban-fullscreen-icon--')
        ->and($html)->toContain('class="view-controls')
        ->and($html)->toContain('class="view-controls-panel"')
        ->and($html)->toContain('id="fullscreenBtn" role="switch"')
        ->and($html)->toContain('game-settings__tile--screen');
});

it('ships baraban the wording and icons for a question wheel', function (): void {
    [$owner, $set] = playControlsSet(GameContentService::GAME_BARABAN);

    $html = $this->actingAs($owner)
        ->get('/uz/games/baraban/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)->toContain('winnerModalStudentIcon')
        ->and($html)->toContain('winnerModalQuestionIcon')
        ->and($html)->toContain('questionModalStudentIcon')
        ->and($html)->toContain('questionModalQuestionIcon')
        ->and($html)->toContain(__('baraban.winner_title_question'))
        ->and($html)->toContain(__('baraban.question_waiting_question'))
        ->and($html)->toContain(trim((string) json_encode(__('baraban.tab_groups_locked'), \App\Support\Json::SCRIPT), '"'));
});

it('caps a jeopardy game at six teams', function (): void {
    [$owner, $set] = playControlsSet(GameContentService::GAME_JEOPARDY);

    $response = $this->actingAs($owner)
        ->get('/uz/games/jeopardy/'.$set->uuid)
        ->assertOk();

    expect((int) $response->viewData('gameConfig')['maxTeams'])->toBe(6);
});

it('keeps the jeopardy board on its own fixed design', function (): void {
    [$owner, $set] = playControlsSet(GameContentService::GAME_JEOPARDY);

    $html = $this->actingAs($owner)
        ->get('/uz/games/jeopardy/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain("localStorage.getItem('edugames:theme')")
        ->and($html)->not->toContain('data-game-bg')
        ->and($html)->not->toContain('game-bg-picker')
        ->and($html)->toContain('game-play-topbar--dark');
});

it('boots the tug play screen with the shared theme', function (): void {
    [$tugOwner, $tugSet] = playControlsSet(GameContentService::GAME_TUG_OF_WAR);

    $tug = $this->actingAs($tugOwner)
        ->get('/uz/games/tug-of-war/'.$tugSet->uuid)
        ->assertOk()
        ->getContent();

    expect($tug)->toContain("localStorage.getItem('edugames:theme')")
        ->and($tug)->toContain('data-game-bg-picker');
});

it('lays the background choices inside the settings card of tug of war, the wheel and tickets', function (string $gameKey, string $path): void {
    [$owner, $set] = playControlsSet($gameKey);

    $html = $this->actingAs($owner)
        ->get('/uz/games/'.$path.'/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)->toContain('game-bg-picker--inline')
        ->and($html)->toContain('data-settings-page aria-expanded="false" aria-controls="gameBgPage"')
        ->and($html)->toContain('data-game-bg-value="classroom"')
        ->and($html)->not->toContain('id="gameBgPanel"')
        ->and(preg_match('/<button[^>]*data-game-bg-toggle/s', $html))->toBe(0);
})->with([
    'tug of war' => [GameContentService::GAME_TUG_OF_WAR, 'tug-of-war'],
    'wheel' => [GameContentService::GAME_BARABAN, 'baraban'],
    'tickets' => [GameContentService::GAME_TICKETS, 'tickets'],
]);

it('opens the jeopardy builder preview above the question modal', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_JEOPARDY);

    $html = $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid.'/edit')
        ->assertOk()
        ->getContent();

    expect($html)->toContain('z-[100190]')
        ->and($html)->toContain('qb-image-frame')
        ->and($html)->toContain('qb-modal-head');
});
