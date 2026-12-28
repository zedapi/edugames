<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\ListedLesson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/maths-fixture-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->root.'/uz/topics', 0755, true);
    config()->set('edugames.maths.content_path', $this->root.'/uz');
});

afterEach(function (): void {
    File::deleteDirectory($this->root);
});

/**
 * @param  array<string, array{0: string, 1: array<string, mixed>}>  $more
 */
function mathsFixtureLessons(string $root, bool $published, bool $pictures = true, array $more = []): void
{
    $slugs = ['qoldiqli-bolish', 'jadval-va-diagramma'];
    $topics = [...array_map(fn (string $slug): array => [$slug, []], array_combine($slugs, $slugs)), ...$more];

    foreach ($topics as $slug => [$source, $values]) {
        $lesson = json_decode((string) file_get_contents(resource_path('data/maths/uz/topics/'.$source.'.json')), true);
        file_put_contents($root.'/uz/topics/'.$slug.'.json', json_encode(array_replace($lesson, ['slug' => $slug, 'published' => $published], $values), JSON_UNESCAPED_UNICODE));
    }

    file_put_contents($root.'/uz/index.json', json_encode(['published' => $published, 'topics' => array_keys($topics)]));
    File::delete($root.'/pictures.json');

    if ($pictures) {
        File::copy(resource_path('data/maths/pictures.json'), $root.'/pictures.json');
    }

    app()->forgetScopedInstances();
}

function mathsFixtureSet(string $source, array $grades, int $questions, string $id, string $game = GameContentService::GAME_TUG_OF_WAR, int $plays = 0): void
{
    $owner = User::query()->find((int) config('edugames.official_sets.owner_id'))
        ?? User::factory()->create(['id' => (int) config('edugames.official_sets.owner_id')]);
    $gradeIds = array_map(fn (int $grade): int => (int) EducationGrade::query()->firstOrCreate(['number' => $grade], ['code' => 'g'.$grade, 'name' => $grade.'-sinf'])->getKey(), $grades);
    $subjectId = EducationSubject::query()->updateOrCreate(['slug' => 'matematika'], ['code' => 'matematika', 'name' => 'Matematika'])->getKey();

    ContentSet::query()->create([
        'public_id' => $id,
        'uuid' => '00000000-0000-4000-8000-0000000000'.substr($id, -2),
        'owner_id' => $owner->getKey(),
        'subject_id' => $subjectId,
        'type' => GameContentService::SET_TYPE,
        'title' => $source,
        'slug' => $source,
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'items_count' => $questions,
        'plays_count' => $plays,
        'config' => [
            'game_key' => $game,
            'official_source' => $source,
            'grade_ids' => $gradeIds,
        ],
    ]);
}

function mathsFixtureCut(string $html, string $opening): string
{
    $start = strpos($html, $opening);

    if ($start === false) {
        return '';
    }

    $depth = 0;
    $cursor = $start;

    while (preg_match('#<div[\s>]|</div>#', $html, $match, PREG_OFFSET_CAPTURE, $cursor) === 1) {
        $depth += str_starts_with($match[0][0], '</') ? -1 : 1;
        $cursor = $match[0][1] + strlen($match[0][0]);

        if ($depth === 0) {
            return substr($html, $start, $cursor - $start);
        }
    }

    return '';
}

function mathsFixtureClean(string $markup): string
{
    $url = url('/');
    $markup = (string) preg_replace('/ nonce="[^"]*"/', ' nonce="harness"', $markup);
    $markup = (string) preg_replace('/(name="_token" value=")[^"]*"/', '$1harness"', $markup);

    return str_replace([$url.'/', str_replace('/', '\\/', $url).'\\/'], ['/', '\\/'], $markup);
}

function mathsFixtureConsent(string $html): string
{
    $marker = strpos($html, 'id="cookieConsentBanner"');

    if ($marker === false) {
        return '';
    }

    $start = (int) strrpos(substr($html, 0, $marker), '<div');
    $tail = (int) strpos($html, '--app-cookie-consent-reserve', $marker);
    $end = (int) strpos($html, '</script>', $tail);

    return substr($html, $start, $end + 9 - $start);
}

function mathsFixtureTheme(string $html): string
{
    preg_match_all('#<script\b[^>]*>(?:(?!</script>).)*?</script>#s', $html, $scripts);

    foreach ($scripts[0] as $script) {
        if (str_contains($script, 'edugames:theme')) {
            return $script;
        }
    }

    return '';
}

it('keeps the maths lesson fixture equal to the rendered pages', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $this->travelTo(CarbonImmutable::parse('2026-12-28 12:00:00'));
    config()->set('edugames.lessons.enabled', true);

    $render = function (string $path = ''): string {
        app()->forgetScopedInstances();

        return (string) $this->get('/uz/matematika'.$path)->assertOk()->getContent();
    };
    $pages = [];

    mathsFixtureLessons($this->root, true, false);
    $pages['no-picture'] = $render('/qoldiqli-bolish');

    mathsFixtureSet('math-uz-g3-remainder', [3], 30, '01J00000000000000000000003', plays: 1235);
    mathsFixtureSet('math-uz-picture-board-charts', [3, 4, 5], 20, '01J00000000000000000000004', GameContentService::GAME_JEOPARDY, 18);

    mathsFixtureLessons($this->root, true);
    $pages['remainder'] = $render('/qoldiqli-bolish');
    $pages['charts'] = $render('/jadval-va-diagramma');
    $pages['list'] = $render();
    $pages['list-grade'] = $render('?grade=3');
    $pages['list-empty'] = $render('?grade=5');
    $shell = $pages['remainder'];

    ListedLesson::create('sinov', ['article' => 'qoldiqli-bolish']);
    $pages['with-lesson'] = $render('/qoldiqli-bolish');

    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create(['email_verified_at' => now()]);
    $admin->givePermissionTo(config('admin.permissions.content_manage'));
    $this->actingAs($admin);
    mathsFixtureLessons($this->root, true, more: [
        'uzun' => ['qoldiqli-bolish', [
            'heading' => 'Amallar tartibi: qavsli va qavssiz ifodalarda qaysi amal birinchi bajarilishini bilamiz',
            'grades' => [5],
            'quarter' => null,
            'published' => false,
        ]],
        'rasmsiz' => ['jadval-va-diagramma', ['heading' => 'Perimetr', 'grades' => [2], 'cover' => ['file' => 'absent-cover-v1.webp']]],
        'toplamsiz' => ['qoldiqli-bolish', ['heading' => 'Kasrlar', 'grades' => [4], 'games' => [['source' => 'math-uz-absent', 'questions' => 30]]]],
    ]);
    $pages['list-mixed'] = $render();
    $pages['middle'] = $render('/jadval-va-diagramma');
    mathsFixtureLessons($this->root, false);
    $pages['draft'] = $render('/qoldiqli-bolish');
    $pages['list-draft'] = $render();

    $cut = fn (string $html): string => mathsFixtureCut($html, '<div class="dashboard-page maths-page">') ?: mathsFixtureCut($html, '<div class="dashboard-page">');
    $frame = str_replace(
        ['<div class="app-shell ', $cut($shell)],
        ['<div x-data x-init="$store.sidebar.init(); window.__syncAppChromeMetrics?.();" class="app-shell ', '__PAGE__'],
        mathsFixtureCut($shell, '<div class="app-shell '),
    );
    $fixture = [
        'entries' => ['resources/css/app.css', 'resources/css/maths.css', 'resources/js/app.js'],
        'scene' => mathsFixtureClean(mathsFixtureTheme($shell)),
        'frame' => mathsFixtureClean(mathsFixtureConsent($shell).$frame),
        'pages' => array_map(fn (string $html): string => mathsFixtureClean($cut($html)), $pages),
    ];
    $path = base_path('tests/browser/support/maths-lesson.fixture.json');

    if (getenv('MATHS_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    $stored = json_decode((string) file_get_contents($path), true);
    $pages = $fixture['pages'];

    expect($stored['pages'])->toBe($pages)
        ->and($stored['entries'])->toBe($fixture['entries'])
        ->and($stored['scene'])->toBe($fixture['scene'])
        ->and($stored['frame'])->toContain('__PAGE__')->toContain('app-sidebar')->toContain('app-header')->toContain('mobile-bottom-nav')
        ->toContain('id="cookieConsentBanner"')
        ->and(array_filter($pages, fn (string $markup): bool => $markup === ''))->toBe([])
        ->and($pages['remainder'])->toContain('remainder-groups-v1.webp')
        ->toContain('scene-tug-v1.webp')
        ->not->toContain('data-maths-draft')
        ->not->toContain('/uz/lessons/sinov')
        ->and($pages['with-lesson'])->toContain('/uz/lessons/sinov')
        ->and($pages['charts'])->toContain('maths-table')
        ->toContain('/uz/games/jeopardy/')
        ->toContain('chart-fruit-v1.webp')
        ->toContain('scene-quiz-v1.webp')
        ->and($pages['draft'])->toContain('data-maths-draft')
        ->and($pages['no-picture'])->not->toContain('<img')
        ->toContain(e(__('maths.game.general')))
        ->and($pages['list-draft'])->toContain('data-maths-draft')
        ->and($pages['list'])->not->toContain('data-maths-draft')
        ->and($pages['list-empty'])->toContain(e(__('maths.empty')))->not->toContain('data-maths-card');
});
