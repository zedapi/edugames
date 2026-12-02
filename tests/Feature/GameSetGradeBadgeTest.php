<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Closure::bind(fn () => ContentSet::$gradeCache = null, null, ContentSet::class)();
    Closure::bind(fn () => App\Models\OnlineQuizSubject::$gradeCache = null, null, App\Models\OnlineQuizSubject::class)();
    $this->owner = User::factory()->create();
});

function badgeGrade(?int $number, string $name): EducationGrade
{
    return EducationGrade::query()->create([
        'number' => $number,
        'code' => 'grade-'.Str::random(6),
        'name' => $name,
        'is_active' => true,
        'sort_order' => $number ?? 99,
    ]);
}

/**
 * @param  list<int>  $gradeIds
 */
function badgeSet(User $owner, string $title, array $gradeIds = []): ContentSet
{
    return ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'grade_id' => $gradeIds[0] ?? null,
        'title' => $title,
        'type' => GameContentService::SET_TYPE,
        'visibility' => 'public',
        'status' => 'published',
        'language' => 'uz',
        'items_count' => 1,
        'config' => array_filter([
            'game_key' => GameContentService::GAME_TUG_OF_WAR,
            'grade_ids' => $gradeIds,
        ]),
    ]);
}

it('formats the grade chip from grade numbers, collapsing contiguous runs', function (array $numbers, string $locale, string $expected): void {
    $ids = array_map(fn (int $number): int => (int) badgeGrade($number, $number.'-sinf')->getKey(), $numbers);

    expect(badgeSet($this->owner, 'Set', $ids)->gradeBadge($locale))->toBe($expected);
})->with([
    'single uz' => [[5], 'uz', '5-sinf'],
    'single ru' => [[5], 'ru', '5 класс'],
    'single en' => [[5], 'en', 'Grade 5'],
    'run uz' => [[5, 6, 7], 'uz', '5–7-sinf'],
    'run en' => [[5, 6, 7], 'en', 'Grades 5–7'],
    'gap ru' => [[3, 4, 7], 'ru', '3–4, 7 классы'],
    'grade zero' => [[0], 'uz', '0-sinf'],
    'single de' => [[5], 'de', 'Klasse 5'],
    'run de' => [[5, 6, 7], 'de', 'Klassen 5–7'],
    'single es' => [[5], 'es', '5.º grado'],
    'run es' => [[5, 6, 7], 'es', 'Grados 5–7'],
]);

it('renders no chip for a grade whose number is unknown rather than calling it grade zero', function (): void {
    $unknown = badgeGrade(null, 'Noma\'lum');

    expect(badgeSet($this->owner, 'Set', [(int) $unknown->getKey()])->gradeBadge('uz'))->toBeNull()
        ->and(badgeSet($this->owner, 'No grade')->gradeBadge('uz'))->toBeNull();
});

it('shows the grade chip on public hub cards in the page locale', function (string $locale, string $expected): void {
    $grade = badgeGrade(5, '5-sinf');
    badgeSet($this->owner, 'Graded set', [(int) $grade->getKey()]);

    $this->get('/'.$locale.'/games/tug-of-war?tab=public')
        ->assertOk()
        ->assertSee('Graded set')
        ->assertSee($expected);
})->with([
    'uz' => ['uz', '5-sinf'],
    'ru' => ['ru', '5 класс'],
    'en' => ['en', 'Grade 5'],
]);

it('shows the same localized grade on the set page as on its card', function (): void {
    $grade = badgeGrade(7, '7-sinf');
    $set = badgeSet($this->owner, 'Graded set', [(int) $grade->getKey()]);
    $set->forceFill(['language' => 'ru'])->save();

    $this->get('/ru/games/'.$set->uuid)
        ->assertOk()
        ->assertSee('7 класс</span>', false)
        ->assertDontSee('7-sinf</span>', false);
});

it('keeps the hub query count independent of how many cards carry a grade', function (): void {
    $grades = collect(range(1, 6))->map(fn (int $number): int => (int) badgeGrade($number, $number.'-sinf')->getKey());

    $count = function (): int {
        Closure::bind(fn () => ContentSet::$gradeCache = null, null, ContentSet::class)();
        cache()->flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/uz/games/tug-of-war?tab=public')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    badgeSet($this->owner, 'Set 1', [$grades[0]]);
    $one = $count();

    foreach (range(2, 6) as $index) {
        badgeSet($this->owner, 'Set '.$index, [$grades[$index - 1]]);
    }

    expect($count())->toBe($one);
});

it('shows the same grade chip on online quiz subject cards', function (string $locale, string $expected): void {
    $five = badgeGrade(5, '5-sinf');
    $six = badgeGrade(6, '6-sinf');

    App\Models\OnlineQuizSubject::query()->create([
        'user_id' => $this->owner->getKey(),
        'name' => 'Graded quiz',
        'slug' => 'graded-quiz',
        'language' => 'uz',
        'visibility' => 'private',
        'grade_id' => $five->getKey(),
        'config' => ['grade_ids' => [(int) $five->getKey(), (int) $six->getKey()]],
    ]);

    $this->actingAs($this->owner)
        ->get('/'.$locale.'/games/online-quiz?visibility=private')
        ->assertOk()
        ->assertSee('Graded quiz')
        ->assertSee($expected.'</span>', false);
})->with([
    'uz' => ['uz', '5–6-sinf'],
    'ru' => ['ru', '5–6 классы'],
    'en' => ['en', 'Grades 5–6'],
]);

it('renders no online quiz grade chip for a grade with no number', function (): void {
    $unknown = badgeGrade(null, 'Noma\'lum');
    $subject = App\Models\OnlineQuizSubject::query()->create([
        'user_id' => $this->owner->getKey(),
        'name' => 'Ungraded quiz',
        'slug' => 'ungraded-quiz',
        'language' => 'uz',
        'visibility' => 'private',
        'grade_id' => $unknown->getKey(),
    ]);

    expect($subject->gradeBadge('uz'))->toBeNull();
});
