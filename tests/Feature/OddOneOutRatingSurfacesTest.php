<?php

use App\Models\ContentSet;
use App\Models\FreeGameRanking;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    // The boards are read from Redis first and that database outlives each case, so drop the three keys.
    foreach (['easy', 'medium', 'hard'] as $level) {
        rescue(fn () => Redis::del('free-games:odd-one-out-'.$level.':leaders'), null, false);
    }
});

function ooratSet(?string $level, ?string $source): ContentSet
{
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_ODD_ONE_OUT, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'questions' => array_map(fn (int $i): array => [
            'type' => 'test',
            'prompt' => sprintf('Qaysi biri ortiqcha %02d?', $i),
            'correct_option' => $i % 4,
            'options' => [
                ['text' => sprintf('Alpha %02d', $i)],
                ['text' => sprintf('Bravo %02d', $i)],
                ['text' => sprintf('Charlie %02d', $i)],
                ['text' => sprintf('Delta %02d', $i)],
            ],
        ], range(1, 10)),
    ]);

    $config = (array) $set->config;

    if ($source !== null) {
        $config['official_source'] = $source;
    }

    if ($level !== null) {
        $config['official_level'] = $level;
    }

    $set->forceFill(['config' => $config])->save();
    Auth::logout();

    return $set->refresh();
}

function ooratFlat(string $html): string
{
    return preg_replace('/\s+/', ' ', $html) ?? $html;
}

function ooratRow(string $slug, string $username, int $score, int $seconds, int $level = 1): void
{
    FreeGameRanking::query()->create([
        'game_slug' => $slug,
        'identity_key' => 'g:'.sha1($slug.'|'.$username),
        'username' => $username,
        'level' => $level,
        'score' => $score,
        'duration_seconds' => $seconds,
    ]);
}

it('renders the three level boards with the house empty state on the hub', function (): void {
    $response = $this->get('/uz/games/odd-one-out')->assertOk();

    foreach (['easy', 'medium', 'hard'] as $level) {
        $response->assertSee('data-board="'.$level.'"', false)
            ->assertSee('id="odd-one-out-board-panel-'.$level.'"', false);
    }

    $html = ooratFlat($response->getContent());

    expect(substr_count($html, 'data-board-rows="0"'))->toBe(3)
        ->and(substr_count($html, e(__('games.free_games.common.leaderboard_empty', [], 'uz'))))->toBe(3);
});

it('shows the top five of each level and names an anonymous player', function (): void {
    foreach (range(1, 7) as $i) {
        ooratRow('odd-one-out-easy', 'Easy Player '.$i, 10 - $i, 30 + $i);
    }

    ooratRow('odd-one-out-hard', 'user-42', 6, 90, 3);

    $response = $this->get('/uz/games/odd-one-out')->assertOk();
    $html = ooratFlat($response->getContent());

    expect($html)->toContain('data-board="easy" data-board-rows="5"')
        ->and($html)->toContain('data-board="medium" data-board-rows="0"')
        ->and($html)->toContain('data-board="hard" data-board-rows="1"');

    $response->assertSee('Easy Player 1')
        ->assertSee('Easy Player 5')
        ->assertDontSee('Easy Player 6')
        ->assertDontSee('user-42')
        ->assertSee(e(__('games.free_games.common.leaderboard_anonymous', [], 'uz')), false);
});

it('serves the boards from a sixty second memo, the empty result included', function (): void {
    $this->get('/uz/games/odd-one-out')->assertOk();

    ooratRow('odd-one-out-easy', 'Late Player', 9, 20);

    $queries = 0;
    DB::listen(function ($query) use (&$queries): void {
        if (str_contains($query->sql, 'free_game_rankings')) {
            $queries++;
        }
    });

    $this->get('/uz/games/odd-one-out')
        ->assertOk()
        ->assertDontSee('Late Player');

    expect($queries)->toBe(0);

    Cache::flush();

    $this->get('/uz/games/odd-one-out')->assertSee('Late Player');
});

it('tells the play page whether the set is ranked', function (): void {
    $bank = ooratSet('medium', 'test-source');
    $teacher = ooratSet(null, null);

    $this->get('/uz/games/odd-one-out/'.$bank->uuid)
        ->assertOk()
        ->assertSee('rankable: true', false)
        ->assertSee('data-rank-form', false)
        ->assertDontSee('data-unranked', false);

    $this->get('/uz/games/odd-one-out/'.$teacher->uuid)
        ->assertOk()
        ->assertSee('rankable: false', false)
        ->assertSee('data-unranked', false)
        ->assertDontSee('data-rank-form', false);
});

it('offers no saving on the play page of an official set that has a level and is unranked', function (string $locale, string $notice): void {
    $set = ooratSet('easy', 'test-source');
    $set->forceFill(['language' => $locale, 'config' => [...(array) $set->config, 'official_ranked' => false]])->save();

    $html = $this->get('/'.$locale.'/games/odd-one-out/'.$set->uuid)
        ->assertOk()
        ->assertSee('rankable: false', false)
        ->assertDontSee('rankable: true', false)
        ->assertDontSee('data-rank-form', false)
        ->assertDontSee('data-rank-submit', false)
        ->getContent();

    expect(preg_match('/<p[^>]*data-unranked[^>]*>(.*?)<\/p>/su', $html, $line))->toBe(1)
        ->and(trim(html_entity_decode(strip_tags($line[1]), ENT_QUOTES)))->toBe($notice);
})->with([
    'uz' => ['uz', "Bu to'plamdagi bosqichlar reytingga kirmaydi. Reytingga kiradigan to'plamlar Ortiqchasini top sahifasida."],
    'ru' => ['ru', 'Раунды этого набора не входят в рейтинг. Наборы с рейтингом есть на странице игры «Найди лишнее».'],
]);
