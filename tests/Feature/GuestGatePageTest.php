<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    keepBrowserSession($this);
    guestQuotaConfig();
});

function gatePageSpendTheDay(Tests\TestCase $t): void
{
    foreach ([1, 2, 3] as $attempt) {
        guestQuotaStartArcadeRound($t)->assertOk();
    }
}

function gatePagePublicSet(string $game): App\Models\ContentSet
{
    $set = GameSetFactory::create(User::factory()->create(), $game, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);

    Auth::logout();

    return $set;
}

it('seals the arcade page and carries the dialog for a guest whose day is spent', function () {
    gatePageSpendTheDay($this);

    $page = $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();
    $html = (string) $page->getContent();

    expect($html)->toContain('data-guest-gate-dialog')
        ->and($html)->toContain('role="dialog"')
        ->and($html)->toContain('aria-modal="true"')
        ->and($html)->toContain('data-guest-gate-seal')
        ->and($html)->toContain('data-guest-gate-dismiss')
        ->and($html)->toContain('data-guest-gate-play')
        // The four standalone play surfaces load their own stylesheet, never Tailwind, so
        // the dialog's own sheet has to reach the page it is rendered on.
        ->and($html)->toMatch('/<link[^>]+guest-gate[^>]+\.css/');
});

it('renders no dialog for the control arm or for a signed-in player', function () {
    guestQuotaConfig(['edugames.guest_round_quota.experiment.shares' => ['soft' => 0, 'hard' => 0]]);
    gatePageSpendTheDay($this);

    // The seal attribute is static markup on the stage; the dialog is what must be absent.
    expect((string) $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->getContent())
        ->not->toContain('data-guest-gate-dialog');

    guestQuotaConfig();

    $this->actingAs(User::factory()->create());

    expect((string) $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->getContent())
        ->not->toContain('data-guest-gate-dialog');
});

it('carries the dialog and the seal on the page-counted rail', function () {
    $set = gatePagePublicSet(GameContentService::GAME_JEOPARDY);

    foreach ([1, 2, 3] as $attempt) {
        $boot = guestQuotaPlayBoot($this, $set->uuid, 'jeopardy');

        $this->withHeaders(guestQuotaTrustedHeaders())
            ->postJson($boot['url'], ['game' => $boot['game'], 'play_token' => $boot['token']])
            ->assertOk();
    }

    $html = (string) $this->withHeader('User-Agent', 'Mozilla/5.0 Quota Test')
        ->get('/uz/games/jeopardy/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-guest-gate-dialog')
        ->and($html)->toContain('data-guest-gate-seal')
        ->and($html)->toMatch('/<link[^>]+guest-gate[^>]+\.css/');
});

it('carries the dialog, the seal and the marked play control on the tug-of-war rail', function () {
    $set = gatePagePublicSet(GameContentService::GAME_TUG_OF_WAR);

    gatePageSpendTheDay($this);

    $html = (string) $this->withHeader('User-Agent', 'Mozilla/5.0 Quota Test')
        ->get('/uz/games/tug-of-war/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-guest-gate-dialog')
        ->and($html)->toContain('data-guest-gate-seal')
        ->and($html)->toContain('data-guest-gate-play');
});

it('renders the dialog copy in the reader locale', function () {
    gatePageSpendTheDay($this);

    $german = (string) $this->withHeader('User-Agent', 'Pest Test Browser')->get('/de/games/flags')->getContent();

    expect($german)->toContain('Die kostenlosen Spiele für heute sind aufgebraucht')
        ->and($german)->toContain('Mit Google fortfahren')
        ->and($german)->toContain('/de/games/continue/register');
});
