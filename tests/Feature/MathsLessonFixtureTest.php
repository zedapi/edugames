<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/maths-fixture-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->root.'/uz/topics', 0755, true);
    File::copy(resource_path('data/maths/uz/index.json'), $this->root.'/uz/index.json');
    config()->set('edugames.maths.content_path', $this->root.'/uz');
});

afterEach(function (): void {
    File::deleteDirectory($this->root);
});

function mathsFixtureLessons(string $root, bool $published, bool $pictures = true): void
{
    foreach (File::files(resource_path('data/maths/uz/topics')) as $file) {
        $lesson = json_decode((string) file_get_contents($file->getPathname()), true);
        $lesson['published'] = $published;
        file_put_contents($root.'/uz/topics/'.$file->getFilename(), json_encode($lesson, JSON_UNESCAPED_UNICODE));
    }

    File::delete($root.'/pictures.json');

    if ($pictures) {
        File::copy(resource_path('data/maths/pictures.json'), $root.'/pictures.json');
    }

    app()->forgetScopedInstances();
}

function mathsFixtureSet(string $source, array $grades, int $questions, string $id, string $game = GameContentService::GAME_TUG_OF_WAR): void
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

it('keeps the maths lesson fixture equal to the rendered lessons', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $render = fn (string $slug): string => (string) $this->get('/uz/matematika/'.$slug)->assertOk()->getContent();
    $lessons = [];

    mathsFixtureLessons($this->root, true, false);
    $lessons['no-picture'] = $render('qoldiqli-bolish');

    mathsFixtureSet('math-uz-g3-remainder', [3], 30, '01J00000000000000000000003');
    mathsFixtureSet('math-uz-picture-board-charts', [3, 4, 5], 20, '01J00000000000000000000004', GameContentService::GAME_JEOPARDY);

    mathsFixtureLessons($this->root, true);
    $lessons['remainder'] = $render('qoldiqli-bolish');
    $lessons['charts'] = $render('jadval-va-diagramma');
    $shell = $lessons['remainder'];

    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create(['email_verified_at' => now()]);
    $admin->givePermissionTo(config('admin.permissions.content_manage'));
    $this->actingAs($admin);
    mathsFixtureLessons($this->root, false);
    $lessons['draft'] = $render('qoldiqli-bolish');

    $page = '<div class="maths-page">';
    $frame = str_replace(
        '<div class="app-shell ',
        '<div x-data x-init="$store.sidebar.init(); window.__syncAppChromeMetrics?.();" class="app-shell ',
        mathsFixtureCut($shell, '<div class="app-shell '),
    );
    $pages = array_map(fn (string $html): string => mathsFixtureClean(mathsFixtureCut($html, $page)), $lessons);
    $fixture = [
        'entries' => ['resources/css/app.css', 'resources/css/maths.css', 'resources/js/app.js'],
        'scene' => mathsFixtureClean(mathsFixtureTheme($shell)),
    ];

    foreach ($pages as $key => $markup) {
        $fixture[$key] = mathsFixtureClean(mathsFixtureConsent($shell))
            .str_replace(mathsFixtureCut($shell, $page), mathsFixtureCut($lessons[$key], $page), $frame);
        $fixture[$key] = mathsFixtureClean($fixture[$key]);
    }

    $path = base_path('tests/browser/support/maths-lesson.fixture.json');

    if (getenv('MATHS_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    $stored = json_decode((string) file_get_contents($path), true);

    foreach ($pages as $key => $markup) {
        expect($markup)->not->toBe('')
            ->and(mathsFixtureCut((string) ($stored[$key] ?? ''), $page))->toBe($markup)
            ->and((string) ($stored[$key] ?? ''))->toContain('app-sidebar')
            ->toContain('app-header')
            ->toContain('mobile-bottom-nav')
            ->toContain('id="cookieConsentBanner"');
    }

    expect($stored['entries'] ?? null)->toBe($fixture['entries'])
        ->and($pages['remainder'])->toContain('remainder-groups-v1.webp')
        ->toContain('scene-tug-v1.webp')
        ->not->toContain('maths-draft')
        ->and($pages['charts'])->toContain('maths-table')
        ->toContain('/uz/games/jeopardy/')
        ->toContain('chart-fruit-v1.webp')
        ->toContain('scene-quiz-v1.webp')
        ->and($pages['draft'])->toContain('maths-draft')
        ->and($pages['no-picture'])->not->toContain('<img')
        ->toContain(e(__('maths.game.general')));
});
