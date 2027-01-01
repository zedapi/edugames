<?php

use App\Models\Lesson;
use App\Models\User;
use App\Services\Lessons\LessonAccess;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarkedLesson;
use Tests\Support\SceneLesson;

uses(RefreshDatabase::class);

function lessonFixtureClean(string $markup): string
{
    $url = url('/');
    $markup = (string) preg_replace('/ nonce="[^"]*"/', ' nonce="harness"', $markup);
    $markup = (string) preg_replace('/(data-lesson-rating=")[^"]+"/', '$1harness"', $markup);

    return str_replace([$url.'/', str_replace('/', '\\/', $url).'\\/'], ['/', '\\/'], $markup);
}

function lessonFixturePart(string $html, string $from, string $till): string
{
    $start = strpos($html, $from);
    $end = $start === false ? false : strpos($html, $till, $start);

    return $end === false ? '' : lessonFixtureClean(substr($html, (int) $start, $end + strlen($till) - (int) $start));
}

it('keeps the presenter fixture equal to the rendered lessons', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    config()->set('edugames.lessons.enabled', true);
    config()->set('edugames.lessons.open_slides', 4);
    $full = false;
    app()->instance(LessonAccess::class, new class($full) extends LessonAccess
    {
        public function __construct(public bool &$full) {}

        public function hasFull(?User $user): bool
        {
            return $this->full;
        }
    });
    $render = fn (string $slug): string => (string) $this->get("/uz/lessons/{$slug}/present")->assertOk()->getContent();
    $pages = [];

    $sums = MarkedLesson::store(MarkedLesson::sums());
    MarkedLesson::store(MarkedLesson::words());
    $pages['cut'] = $render('belgili-sonlar');
    $full = true;
    $pages['sums'] = $render('belgili-sonlar');
    $pages['words'] = $render('belgili-sozlar');
    MarkedLesson::store(SceneLesson::document());
    $pages['scenes'] = $render(SceneLesson::SLUG);
    MarkedLesson::store(SceneLesson::tools());
    $pages['tools'] = $render(SceneLesson::TOOLS_SLUG);
    MarkedLesson::store(SceneLesson::second());
    $pages['parts'] = $render(SceneLesson::SECOND_SLUG);
    config()->set('edugames.lessons.rating_enabled', true);
    $pages['rated'] = $render('belgili-sonlar');
    config()->set('edugames.lessons.rating_enabled', false);
    $sums->update(['document' => MarkedLesson::crowded()]);
    $pages['crowded'] = $render('belgili-sonlar');

    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create(['email_verified_at' => now()]);
    $admin->givePermissionTo(config('admin.permissions.content_manage'));
    $sums->update(['document' => MarkedLesson::sums(), 'status' => Lesson::STATUS_DRAFT]);
    $pages['draft'] = $this->actingAs($admin)->get('/uz/lessons/belgili-sonlar/present')->assertOk()->getContent();

    $markup = array_map(
        fn (string $html): string => lessonFixturePart($html, '<main id="main-content"', '</main>').lessonFixturePart($html, '<article class="lesson-plan">', '</article>'),
        $pages,
    );
    $marker = (int) strpos($pages['sums'], 'id="cookieConsentBanner"');
    $start = (int) strrpos(substr($pages['sums'], 0, $marker), '<div');
    $end = (int) strpos($pages['sums'], '</script>', (int) strpos($pages['sums'], '--app-cookie-consent-reserve', $marker));
    $fixture = [
        'entries' => ['resources/css/lessons.css', 'resources/js/lessons/present.js'],
        'notice' => lessonFixtureClean(substr($pages['sums'], $start, $end + 9 - $start)),
        ...$markup,
    ];
    $path = base_path('tests/browser/support/lesson-present.fixture.json');

    if (getenv('LESSON_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    $stored = json_decode((string) file_get_contents($path), true);

    foreach ($markup as $name => $page) {
        expect($page)->toContain('data-lesson-deck')
            ->and($stored[$name] ?? null)->toBe($page);
    }

    expect($stored['entries'])->toBe($fixture['entries'])
        ->and($stored['notice'])->toContain('id="cookieConsentBanner"')
        ->and($markup['draft'])->toContain('lesson-draft')->not->toContain('data-lesson-event')
        ->and($markup['sums'])->toContain('data-lesson-event')->not->toContain('data-lesson-rating')
        ->and($markup['rated'])->toContain('data-lesson-rating')
        ->and($markup['cut'])->toContain('data-kind="lock"')->not->toContain('lesson-plan">');

    foreach (['cover', 'think', 'goals', 'explain', 'rule', 'steps', 'passage', 'sort', 'quiz', 'mistake', 'practice', 'task', 'game', 'finish'] as $kind) {
        expect($markup['sums'].$markup['words'])->toContain("data-kind=\"{$kind}\"");
    }

    foreach (['build', 'cards'] as $kind) {
        expect($markup['scenes'])->toContain("data-kind=\"{$kind}\"");
    }
});
