<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

function fixtureSubtree(string $html, string $selector): string
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();

    $node = str_starts_with($selector, '#')
        ? $document->getElementById(substr($selector, 1))
        : $document->getElementsByTagName($selector)->item(0);

    return $node === null ? '' : (string) $document->saveHTML($node);
}

function normalisedMarkup(string $html): string
{
    return trim((string) preg_replace('/\s+/', ' ', $html));
}

function assertFixtureMatches(string $relative, string $rendered): void
{
    $path = base_path($relative);

    expect($rendered)->not->toBe('');

    if ((bool) env('BROWSER_FIXTURE_WRITE')) {
        File::put($path, $rendered."\n");
    }

    expect(normalisedMarkup(File::get($path)))->toBe(normalisedMarkup($rendered));
}

it('keeps the colours result fixture equal to the dialog the view renders', function (): void {
    assertFixtureMatches(
        'tests/browser/support/colors-result.fixture.html',
        fixtureSubtree($this->get('/uz/games/colors')->assertOk()->getContent(), '#modal'),
    );
});

it('keeps the pagination fixture equal to the control the view renders', function (): void {
    $paginator = new LengthAwarePaginator(range(1, 12), 223 * 12, 12, 120, ['path' => '/uz/games/tug-of-war']);

    assertFixtureMatches(
        'tests/browser/support/pagination.fixture.html',
        fixtureSubtree(
            View::make('vendor.pagination.edugames', ['paginator' => $paginator, 'elements' => []])->render(),
            'nav',
        ),
    );
});

it('keeps the set card fixture equal to the card the hubs render', function (): void {
    $this->seed(EducationSeeder::class);
    $owner = User::factory()->create(['name' => 'Sayyora Abdulazizovna']);
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, ['title' => "Takrorlash to'plami"]);
    auth()->logout();

    $rendered = View::make('pages.games.partials.hub-set-card', [
        'set' => $set->fresh(),
        'gameKey' => GameContentService::GAME_TUG_OF_WAR,
        'gameTypeLabel' => __('games.tug_of_war_hub_title'),
        'playRouteName' => 'games.tug-of-war.play',
        'playText' => __('games.play_tug_of_war'),
        'panelScope' => 'public',
        'countTransKey' => 'games.questions_count',
        'requiresAuthToPlay' => false,
        'launchAttribute' => null,
    ])->render();

    assertFixtureMatches(
        'tests/browser/support/set-card.fixture.html',
        str_replace($set->uuid, 'fixture-set-uuid', fixtureSubtree($rendered, 'article')),
    );
});
