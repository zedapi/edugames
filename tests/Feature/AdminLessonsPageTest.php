<?php

use App\Filament\Resources\Lessons\LessonResource;
use App\Filament\Resources\Lessons\Pages\ListLessons;
use App\Models\AdminAuditLog;
use App\Models\EducationSubject;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Lessons\LessonRatings;
use App\Services\Lessons\LessonValidator;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\Support\InventedLesson;
use Tests\Support\StoredLesson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    config()->set('edugames.lessons.enabled', true);
    app()->setLocale('uz');
    $this->root = null;
});

afterEach(fn () => $this->root === null ?: File::deleteDirectory($this->root));

function lessonStaff(string ...$permissions): User
{
    $user = User::factory()->create(['locale' => 'uz']);
    $user->givePermissionTo([config('admin.permissions.admin_access'), ...$permissions]);

    return $user->fresh();
}

function lessonPanel(?User $user = null): User
{
    $user ??= lessonStaff(config('admin.permissions.content_manage'));
    test()->actingAs($user, 'admin');
    Filament::setCurrentPanel('admin');

    return $user;
}

it('opens for a content administrator and refuses another one', function (): void {
    StoredLesson::create();

    $this->actingAs(lessonStaff(config('admin.permissions.content_manage')), 'admin')->get('/admin/lessons')
        ->assertOk()->assertSee('Darslar')->assertSee('Sinov darsi');
    $this->actingAs(lessonStaff(config('admin.permissions.payments_view')), 'admin')->get('/admin/lessons')->assertForbidden();
});

it('refuses a reader of the site', function (): void {
    $this->actingAs(User::factory()->create())->get('/admin/lessons')->assertRedirect();
});

it('stands in the menu only while the section is on', function (bool $on): void {
    config()->set('edugames.lessons.enabled', $on);
    lessonPanel();

    expect(LessonResource::shouldRegisterNavigation())->toBe($on);
    $this->get('/admin/lessons')->assertOk();
})->with([true, false]);

it('has no page or button that creates, edits or deletes a lesson', function (): void {
    $lesson = StoredLesson::create();
    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    lessonPanel($superadmin);

    $routes = collect(Route::getRoutes()->getRoutesByName())->keys()->filter(fn (string $name): bool => str_starts_with($name, 'filament.admin.resources.lessons.'));

    expect($routes->values()->all())->toBe(['filament.admin.resources.lessons.index']);

    $page = Livewire::test(ListLessons::class);
    $names = collect($page->instance()->getTable()->getFlatActions())->keys()->sort()->values()->all();

    expect($names)->toBe(['comments', 'page', 'present', 'publish', 'withdraw'])
        ->and($page->instance()->getTable()->getFlatBulkActions())->toBe([]);
    expect($superadmin->can('delete', $lesson))->toBeFalse();
});

it('lists the lessons in the order of the school year', function (): void {
    $rows = [
        StoredLesson::create('a', ['quarter' => 1, 'position' => 1], 4),
        StoredLesson::create('b', ['quarter' => 2, 'position' => 1], 2),
        StoredLesson::create('c', ['quarter' => 1, 'position' => null], 2),
        StoredLesson::create('d', ['quarter' => 1, 'position' => 9], 2),
        StoredLesson::create('e', ['quarter' => 1, 'position' => 9], 2),
        StoredLesson::create('f', ['quarter' => 1, 'position' => 2], 2),
    ];
    lessonPanel();

    Livewire::test(ListLessons::class)->assertCanSeeTableRecords([$rows[5], $rows[3], $rows[4], $rows[2], $rows[1], $rows[0]], inOrder: true);
});

it('filters by grade, subject and state', function (): void {
    $other = EducationSubject::query()->updateOrCreate(['slug' => 'ona-tili'], ['code' => 'ona_tili', 'name' => 'Ona tili']);
    $second = StoredLesson::create('ikki', grade: 2);
    $language = StoredLesson::create('til', ['subject_id' => $other->getKey()]);
    $open = StoredLesson::published('ochiq');
    lessonPanel();

    foreach ([
        ['grade_id', $second->grade_id, [$second], [$language, $open]],
        ['subject_id', $other->getKey(), [$language], [$second, $open]],
        ['status', Lesson::STATUS_PUBLISHED, [$open], [$second, $language]],
    ] as [$filter, $value, $seen, $hidden]) {
        Livewire::test(ListLessons::class)->filterTable($filter, $value)->assertCanSeeTableRecords($seen)->assertCanNotSeeTableRecords($hidden);
    }
});

it('names the state and links to the lesson pages while they answer', function (): void {
    $draft = StoredLesson::create('qoralama');
    $open = StoredLesson::published('ochiq');
    $closed = StoredLesson::create('olingan', ['status' => Lesson::STATUS_WITHDRAWN, 'published_at' => now()]);
    lessonPanel();
    $page = Livewire::test(ListLessons::class)
        ->assertTableColumnFormattedStateSet('status', 'Qoralama', $draft)
        ->assertTableColumnFormattedStateSet('status', 'Ochiq', $open)
        ->assertTableColumnFormattedStateSet('status', "Olib qo'yilgan", $closed);

    foreach ([$draft, $open] as $lesson) {
        $page->assertTableActionHasUrl('page', url("/uz/lessons/{$lesson->slug}"), $lesson)
            ->assertTableActionHasUrl('present', url("/uz/lessons/{$lesson->slug}/present"), $lesson);
    }

    $page->assertTableActionHidden('page', $closed)->assertTableActionHidden('present', $closed);
    config()->set('edugames.lessons.enabled', false);
    Livewire::test(ListLessons::class)->assertTableActionHidden('page', $draft)->assertTableActionHidden('present', $open);
});

it('shows what is published and publishes it', function (): void {
    $this->root = StoredLesson::files();
    StoredLesson::game();
    $lesson = StoredLesson::create();
    $editor = lessonPanel();

    Livewire::test(ListLessons::class)
        ->mountAction(TestAction::make('publish')->table($lesson))
        ->assertMountedActionModalSee([$lesson->title, $lesson->source, substr($lesson->content_hash, 0, 12)])
        ->assertMountedActionModalDontSee(substr($lesson->content_hash, 0, 13))
        ->callMountedAction()
        ->assertNotified('Dars ochildi')
        ->assertTableActionHidden('publish', $lesson)
        ->assertTableActionVisible('withdraw', $lesson);

    expect($lesson->fresh()->status)->toBe(Lesson::STATUS_PUBLISHED)
        ->and(AdminAuditLog::query()->sole()->actor_user_id)->toBe($editor->getKey());
});

it('refuses to publish when the lesson changed under the open window', function (): void {
    $this->root = StoredLesson::files();
    StoredLesson::game();
    $lesson = StoredLesson::create();
    lessonPanel();
    $page = Livewire::test(ListLessons::class)->mountAction(TestAction::make('publish')->table($lesson));
    Lesson::query()->whereKey($lesson->getKey())->update(['content_hash' => hash('sha256', 'yangi')]);

    $page->callMountedAction()->assertNotified(__('admin.lessons.refusals.changed'));

    expect($lesson->fresh()->status)->toBe(Lesson::STATUS_DRAFT);
});

it('says what is missing when the game set is not on this host', function (): void {
    $this->root = StoredLesson::files();
    $lesson = StoredLesson::create();
    $missing = app(LessonValidator::class)->validate($lesson->document)['warnings'];
    lessonPanel();

    Livewire::test(ListLessons::class)
        ->callAction(TestAction::make('publish')->table($lesson))
        ->assertNotified(Notification::make()
            ->danger()
            ->persistent()
            ->title(__('admin.lessons.refusals.not_ready'))
            ->body(implode('<br>', array_map(e(...), $missing))));

    expect($lesson->fresh()->status)->toBe(Lesson::STATUS_DRAFT)
        ->and($missing)->toHaveCount(1)
        ->and($missing[0])->toContain(InventedLesson::GAME);
});

it('warns that the section closes only when the third open lesson is withdrawn', function (int $open, bool $warned, bool $on = true): void {
    config(['edugames.lessons.enabled' => $on]);
    $lessons = array_map(fn (int $number): Lesson => StoredLesson::published('ochiq-'.$number), range(1, $open));
    lessonPanel();

    $page = Livewire::test(ListLessons::class)->mountAction(TestAction::make('withdraw')->table($lessons[0]));
    $warning = __('admin.lessons.confirm.withdraw_closes_section');

    $warned ? $page->assertMountedActionModalSee($warning) : $page->assertMountedActionModalDontSee($warning);
})->with([[2, false], [3, true], [4, false], 'switch off' => [3, false, false]]);

it('withdraws an open lesson', function (): void {
    $lesson = StoredLesson::published('ochiq');
    lessonPanel();

    Livewire::test(ListLessons::class)
        ->callAction(TestAction::make('withdraw')->table($lesson))
        ->assertNotified("Dars olib qo'yildi")
        ->assertTableActionVisible('publish', $lesson)
        ->assertTableActionHidden('withdraw', $lesson);

    expect($lesson->fresh()->status)->toBe(Lesson::STATUS_WITHDRAWN);
});

function lessonVote(Lesson $lesson, int $stars, ?string $comment = null): User
{
    $user = User::factory()->create();
    app(LessonRatings::class)->store($user, $lesson, $stars, $comment);

    return $user;
}

it('shows the average with the votes and the counters of the last thirty days', function (): void {
    $this->travelTo('2026-12-27 12:00:00');
    $rated = StoredLesson::published('ochiq');
    $silent = StoredLesson::published('jim');
    lessonVote($rated, 5);
    lessonVote($rated, 4);

    foreach ([['2026-12-27', 'present', 7], ['2026-11-28', 'present', 5], ['2026-11-27', 'present', 100], ['2026-12-01', 'print', 3]] as [$day, $metric, $total]) {
        DB::table('lesson_daily_stats')->insert(['stat_date' => $day, 'lesson_id' => $rated->getKey(), 'metric' => $metric, 'total' => $total]);
    }

    lessonPanel();
    $page = Livewire::test(ListLessons::class)
        ->assertDontSee('Oxirgi 30 kun')
        ->toggleAllTableColumns()
        ->assertSee('Oxirgi 30 kun')
        ->assertTableColumnFormattedStateSet('ratings_avg_stars', '4.5 (2 ta baho)', $rated)
        ->assertTableColumnStateSet('ratings_avg_stars', null, $silent);

    foreach (['present' => 12, 'lock' => 0, 'unlock' => 0, 'finish' => 0, 'game' => 0, 'print' => 3] as $metric => $total) {
        $page->assertTableColumnStateSet('recent_'.$metric, $total, $rated)
            ->assertTableColumnStateSet('recent_'.$metric, 0, $silent);
    }

    $page->sortTable('recent_present', 'desc')->assertCanSeeTableRecords([$rated, $silent], inOrder: true)
        ->sortTable('ratings_avg_stars')->assertCanSeeTableRecords([$silent, $rated], inOrder: true);
});

it('lists the comments of one lesson as plain text, without their author', function (): void {
    $lesson = StoredLesson::published('ochiq');
    $other = StoredLesson::published('boshqa');
    $author = lessonVote($lesson, 2, '<img src=x onerror=alert(1)> qiyin');
    lessonVote($lesson, 5);
    lessonVote($other, 3, 'boshqa-dars-izohi');
    $silent = StoredLesson::published('jim');
    lessonVote($silent, 4);
    lessonPanel();

    Livewire::test(ListLessons::class)
        ->assertTableActionHidden('comments', $silent)
        ->mountAction(TestAction::make('comments')->table($lesson))
        ->assertMountedActionModalSee(['"Sinov darsi" darsiga izohlar', '<img src=x onerror=alert(1)> qiyin'])
        ->assertMountedActionModalDontSeeHtml('<img src=x')
        ->assertMountedActionModalDontSee([$author->name, $author->email, 'boshqa-dars-izohi']);
});

it('closes the comments to a person who lost the permission with the page open', function (): void {
    $lesson = StoredLesson::published('ochiq');
    lessonVote($lesson, 2, 'qiyin');
    $editor = lessonPanel();
    $page = Livewire::test(ListLessons::class)->assertTableActionVisible('comments', $lesson);

    $editor->revokePermissionTo(config('admin.permissions.content_manage'));

    $page->call('mountAction', 'comments', [], ['table' => true, 'recordKey' => (string) $lesson->getKey()])->assertForbidden();
});

it('asks the database the same number of questions for one lesson and for eight', function (): void {
    lessonPanel();
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ListLessons::class)->assertOk();

        return count(DB::getQueryLog());
    };
    lessonVote(StoredLesson::published('dars-0'), 4, 'izoh');
    $count();
    $one = $count();

    foreach (range(1, 7) as $number) {
        lessonVote(StoredLesson::published('dars-'.$number), 4, 'izoh');
    }

    expect($count())->toBe($one);
});

it('has a name for each lesson event of the journal', function (string $locale): void {
    expect(__('admin.audit.actions', locale: $locale))
        ->toHaveKeys(['content.lesson_published', 'content.lesson_updated', 'content.lesson_withdrawn'])
        ->and(__('admin.audit.summaries.lesson_published', locale: $locale))->not->toStartWith('admin.')
        ->and(__('admin.audit.summaries.lesson_withdrawn', locale: $locale))->not->toStartWith('admin.');
})->with(['uz', 'en']);

it('holds the same words in both languages of the panel', function (): void {
    $keys = fn (string $locale): array => array_keys(Illuminate\Support\Arr::dot(__('admin.lessons', locale: $locale)));

    expect($keys('en'))->toBe($keys('uz'));
});

it('lists the lessons without reading their closed text', function (): void {
    StoredLesson::create('qoralama');
    lessonPanel();

    \Illuminate\Support\Facades\DB::enableQueryLog();
    Livewire::test(ListLessons::class)->assertOk();
    $reads = array_filter(array_column(\Illuminate\Support\Facades\DB::getQueryLog(), 'query'), fn (string $query): bool => str_starts_with($query, 'select') && str_contains($query, 'from "lessons"') && str_contains($query, '"title"'));

    expect($reads)->not->toBeEmpty()
        ->and(implode(' ', $reads))->not->toContain('"document"')->not->toContain('select *');
});
