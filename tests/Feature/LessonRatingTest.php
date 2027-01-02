<?php

use App\Models\AdminAuditLog;
use App\Models\Lesson;
use App\Models\LessonRating;
use App\Models\User;
use App\Services\Lessons\LessonRatings;
use App\Services\Profile\AccountDeletionService;
use App\Services\Profile\AccountErasureService;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Support\StoredLesson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    config()->set('edugames.lessons.enabled', true);
    config()->set('edugames.lessons.rating_enabled', true);
    app()->setLocale('uz');
    $this->lesson = StoredLesson::published('ochiq');
});

function ratingReader(string $plan = 'plus'): User
{
    $user = User::factory()->create();
    $user->subscriptions()->create([
        'plan_id' => App\Models\Plan::query()->where('code', $plan)->sole()->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    return $user;
}

function rate(?User $user, array $vote = ['stars' => 4], string $path = '/uz/lessons/ochiq/rating'): TestResponse
{
    $user === null ? auth()->logout() : test()->actingAs($user);

    return test()->postJson($path, $vote);
}

function ratingWindow(Lesson $lesson): string
{
    return trim(Blade::render('<x-lessons.rating :lesson="$lesson" />', ['lesson' => $lesson]));
}

function votes(Lesson $lesson, array $stars, ?string $comment = null): void
{
    foreach ($stars as $star) {
        app(LessonRatings::class)->store(User::factory()->create(), $lesson, $star, $comment);
    }
}

it('keeps one vote of a person and replaces it with the new one', function (): void {
    $reader = ratingReader();

    rate($reader, ['stars' => 2, 'comment' => "  Juda\n<b>qisqa</b>\x07 3 < 5  "])
        ->assertOk()
        ->assertJsonPath('code', 'lesson_rated')
        ->assertJsonPath('message', 'Rahmat, bahoyingiz saqlandi.');
    expect(LessonRating::query()->sole()->only(['lesson_id', 'user_id', 'stars', 'comment']))->toBe([
        'lesson_id' => $this->lesson->getKey(), 'user_id' => $reader->getKey(), 'stars' => 2, 'comment' => 'Juda <b>qisqa</b> 3 < 5',
    ]);

    rate($reader, ['stars' => 5, 'comment' => '  '])->assertOk();
    rate(ratingReader('vip'), ['stars' => 1])->assertOk();

    expect(LessonRating::query()->orderBy('id')->get()->map->only(['stars', 'comment'])->all())
        ->toBe([['stars' => 5, 'comment' => null], ['stars' => 1, 'comment' => null]]);
});

it('refuses a vote outside one to five stars or two hundred characters', function (array $vote, string $field): void {
    rate(ratingReader(), $vote)->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => [$field]]);

    expect(LessonRating::query()->count())->toBe(0);
})->with([
    'no stars' => [['comment' => 'x'], 'stars'],
    'zero' => [['stars' => 0], 'stars'],
    'six' => [['stars' => 6], 'stars'],
    'a half' => [['stars' => 4.5], 'stars'],
    'a long comment' => [['stars' => 4, 'comment' => str_repeat("o\u{2BB}", 100).'x'], 'comment'],
    'a list' => [['stars' => 4, 'comment' => ['x']], 'comment'],
]);

it('takes a comment of exactly two hundred characters', function (): void {
    rate(ratingReader(), ['stars' => 4, 'comment' => str_repeat('ў', 200)])->assertOk();

    expect(mb_strlen((string) LessonRating::query()->sole()->comment))->toBe(200);
});

it('refuses a guest', function (): void {
    rate(null)->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');

    expect(LessonRating::query()->count())->toBe(0)
        ->and(ratingWindow($this->lesson))->toBe('');
});

it('refuses a person without full access', function (): void {
    $reader = User::factory()->create();
    rate($reader)->assertForbidden()->assertJsonPath('code', 'lesson_closed')
        ->assertJsonPath('message', 'Bu darsni baholash uchun darslarni ochadigan obuna kerak.');

    expect(LessonRating::query()->count())->toBe(0)
        ->and(ratingWindow($this->lesson))->toBe('');
});

it('refuses a lesson that is not published, also for a content administrator', function (string $status, bool $dated): void {
    $this->seed(Database\Seeders\RolesAndPermissionsSeeder::class);
    $lesson = StoredLesson::create('yopiq', ['status' => $status, 'published_at' => $dated ? now() : null]);
    $admin = User::factory()->create();
    $admin->givePermissionTo([config('admin.permissions.admin_access'), config('admin.permissions.content_manage')]);

    foreach ([ratingReader(), $admin->fresh()] as $user) {
        rate($user, path: '/uz/lessons/yopiq/rating')->assertNotFound();
        expect(ratingWindow($lesson))->toBe('');
    }

    rate($admin->fresh())->assertOk();
    rate($admin->fresh(), path: '/uz/lessons/yoq/rating')->assertNotFound();
    rate($admin->fresh(), path: '/en/lessons/ochiq/rating')->assertNotFound();

    expect(LessonRating::query()->pluck('lesson_id')->all())->toBe([$this->lesson->getKey()]);
})->with([
    'a draft' => [Lesson::STATUS_DRAFT, false],
    'a withdrawn one' => [Lesson::STATUS_WITHDRAWN, true],
    'one without a date' => [Lesson::STATUS_PUBLISHED, false],
]);

it('is not offered again to a person who has rated the lesson, and is to another one', function (): void {
    StoredLesson::published('boshqa');
    $reader = ratingReader();
    $offered = fn (User $user, string $slug = 'ochiq'): bool => str_contains((string) $this->actingAs($user)->get("/uz/lessons/{$slug}/present")->assertOk()->getContent(), 'data-lesson-rating=');

    expect($offered($reader))->toBeTrue();
    rate($reader)->assertOk();
    expect($offered($reader))->toBeFalse()
        ->and($offered($reader, 'boshqa'))->toBeTrue()
        ->and($offered(ratingReader()))->toBeTrue();
});

it('does not exist for anybody while a switch is off', function (string $switch): void {
    $reader = ratingReader();
    $administrator = User::factory()->create();
    votes($this->lesson, [5, 5, 5, 5, 5]);
    config()->set("edugames.lessons.{$switch}", false);

    rate(null)->assertNotFound();
    rate($reader)->assertNotFound();
    expect(ratingWindow($this->lesson))->toBe('')
        ->and(app(LessonRatings::class)->forLesson($this->lesson))->toBeNull();

    $this->withSession(impersonationSession($administrator, $reader));
    rate($reader)->assertNotFound();

    expect(LessonRating::query()->count())->toBe(5)
        ->and(AdminAuditLog::query()->count())->toBe(0);
})->with(['enabled', 'rating_enabled']);

it('takes no vote while an administrator acts as the person', function (): void {
    $reader = ratingReader();
    $administrator = User::factory()->create();
    $this->withSession(impersonationSession($administrator, $reader));

    rate($reader)->assertForbidden()
        ->assertJsonPath('code', 'impersonation_blocked')
        ->assertJsonPath('message', __('common.impersonation.blocked', [], 'uz'));
    expect(LessonRating::query()->count())->toBe(0)
        ->and(AdminAuditLog::query()->where('action', 'user.impersonation_critical_action_blocked')->sole()->context['route'])->toBe('lessons.rate');

    $this->withSession(['admin.impersonator_id' => null]);
    rate($reader)->assertOk();
});

it('prints the window for a person who may vote and not while an administrator acts as them', function (): void {
    $reader = ratingReader();
    $this->actingAs($reader);
    $this->startSession();
    app('request')->setLaravelSession(session()->driver());

    expect(ratingWindow($this->lesson))
        ->toContain('data-lesson-rating="'.$this->lesson->uuid.'"')
        ->toContain('data-url="/uz/lessons/ochiq/rating"')
        ->toContain('Dars sizga ma&#039;qul bo&#039;ldimi?')
        ->toContain('maxlength="200"')
        ->toContain('aria-label="5 yulduz"');

    session(impersonationSession(User::factory()->create(), $reader));
    expect(ratingWindow($this->lesson))->toBe('');
});

it('stops an account after ten votes a minute and leaves another one free', function (): void {
    $reader = ratingReader();

    foreach (range(1, 10) as $attempt) {
        rate($reader)->assertOk();
    }

    rate($reader)->assertTooManyRequests()->assertJsonPath('code', 'too_many_attempts');
    rate(ratingReader())->assertOk();
});

it('asks for the token of the session', function (string $address, array $body): void {
    $this->actingAs(ratingReader())->startSession();
    $this->app['env'] = 'local';

    $this->postJson($address, $body)->assertStatus(419);
    $this->withHeader('X-CSRF-TOKEN', session()->token())->postJson($address, $body)->assertSuccessful();
})->with([
    'a vote' => ['/uz/lessons/ochiq/rating', ['stars' => 4]],
    'an event' => ['/uz/lessons/ochiq/event', ['metric' => 'present']],
]);

it('shows no comment on a public page', function (): void {
    votes($this->lesson, [5, 5, 5, 5, 5], 'maxfiy-izoh');

    foreach ([null, ratingReader()] as $user) {
        $user === null ? auth()->logout() : $this->actingAs($user);

        foreach (['/uz/lessons', '/uz/lessons/ochiq', '/uz/lessons/ochiq/present'] as $address) {
            expect((string) $this->get($address)->getContent())->not->toContain('maxfiy-izoh');
        }
    }
});

it('shows the average on the lesson page from five votes on and never while the switch is off', function (): void {
    $page = fn (): string => (string) $this->get('/uz/lessons/ochiq')->assertOk()->getContent();
    votes($this->lesson, [5, 4, 4, 4]);
    expect($page())->not->toContain('ta ovoz');

    votes($this->lesson, [4]);
    expect($page())->toContain('Baho: 4,2 (5 ta ovoz)');

    config()->set('edugames.lessons.rating_enabled', false);
    expect($page())->not->toContain('ta ovoz');
});

it('names the average only from five votes on, with one query for a list', function (): void {
    $other = StoredLesson::published('boshqa');
    $few = StoredLesson::published('oz');
    votes($this->lesson, [5, 4, 4, 4, 4]);
    votes($other, [1, 2, 2, 2, 2, 2]);
    votes($few, [5, 5, 5, 5]);
    $ratings = app(LessonRatings::class);

    DB::enableQueryLog();
    $all = $ratings->forLessons([$this->lesson->getKey(), $other->getKey(), $few->getKey()]);

    expect(DB::getQueryLog())->toHaveCount(1)
        ->and($all)->toBe([
            $this->lesson->getKey() => ['average' => 4.2, 'votes' => 5],
            $other->getKey() => ['average' => 1.8, 'votes' => 6],
        ])
        ->and($ratings->forLesson($this->lesson))->toBe(['average' => 4.2, 'votes' => 5])
        ->and($ratings->forLesson($few))->toBeNull()
        ->and($ratings->forLessons([]))->toBe([]);
});

it('keeps the author and the comment out of a serialised vote', function (): void {
    votes($this->lesson, [3], 'maxfiy-izoh');

    expect(LessonRating::query()->sole()->toJson())->toContain('"stars":3')->not->toContain('maxfiy-izoh')->not->toContain('user_id');
});

it('erases the votes with the account', function (bool $window): void {
    config([
        'edugames.account_deletion.enabled' => $window,
        'edugames.account_deletion.window_days' => 30,
        'edugames.account_deletion.effective_from' => null,
        'edugames.account_deletion.fingerprint_secret' => 'account-fingerprint-test-secret',
        'edugames.account_deletion.fingerprint_key_version' => 1,
    ]);
    $leaving = User::factory()->create();
    $staying = User::factory()->create();

    foreach ([$leaving, $staying] as $user) {
        app(LessonRatings::class)->store($user, $this->lesson, 4, 'izoh');
    }

    app(AccountDeletionService::class)->delete($leaving->fresh());
    expect(LessonRating::query()->where('user_id', $leaving->getKey())->exists())->toBe($window);

    if ($window) {
        app(AccountErasureService::class)->erase(User::onlyTrashed()->findOrFail($leaving->getKey()));
    }

    expect(LessonRating::query()->pluck('user_id')->all())->toBe([$staying->getKey()]);
})->with(['with the restore window' => true, 'at once' => false]);

it('creates both tables with their keys and never rolls them back', function (): void {
    $expected = [
        'lesson_ratings' => ['2026_12_27_230000_create_lesson_ratings_table', ['lesson_ratings_lesson_user_unique' => ['lesson_id', 'user_id']], ['lesson_id' => ['lessons', 'cascade'], 'user_id' => ['users', 'cascade']]],
        'lesson_daily_stats' => ['2026_12_27_230100_create_lesson_daily_stats_table', ['lesson_daily_stats_day_unique' => ['stat_date', 'lesson_id', 'metric']], ['lesson_id' => ['lessons', 'cascade']]],
    ];

    foreach ($expected as $table => [$file, $indexes, $parents]) {
        $migration = require database_path("migrations/{$file}.php");
        $migration->up();
        $unique = collect(Schema::getIndexes($table))->where('unique', true)->where('primary', false)->mapWithKeys(fn (array $index): array => [$index['name'] => $index['columns']]);
        $keys = collect(Schema::getForeignKeys($table))->mapWithKeys(fn (array $key): array => [$key['columns'][0] => [$key['foreign_table'], $key['on_delete']]]);

        expect($unique->all())->toBe($indexes)
            ->and($keys->sortKeys()->all())->toBe($parents)
            ->and(fn () => $migration->down())->toThrow(RuntimeException::class, 'This migration is forward-only.')
            ->and(Schema::hasTable($table))->toBeTrue();
    }

    $vote = ['lesson_id' => $this->lesson->getKey(), 'user_id' => User::factory()->create()->getKey(), 'stars' => 1];
    LessonRating::query()->create($vote);
    expect(fn () => LessonRating::query()->create($vote))->toThrow(UniqueConstraintViolationException::class);
});

it('holds the words of the window in five languages', function (string $locale, string $title, string $five): void {
    expect(__('lessons.rating.title', locale: $locale))->toBe($title)
        ->and(trans_choice('lessons.rating.star', 5, ['count' => 5], $locale))->toBe($five)
        ->and(array_keys(__('lessons.rating', locale: $locale)))->toBe(array_keys(__('lessons.rating', locale: 'uz')));
})->with([
    ['uz', "Dars sizga ma'qul bo'ldimi?", '5 yulduz'],
    ['en', 'Did you like the lesson?', '5 stars'],
    ['ru', 'Вам понравился урок?', '5 звёзд'],
    ['de', 'Hat Ihnen die Stunde gefallen?', '5 Sterne'],
    ['es', '¿Le ha gustado la clase?', '5 estrellas'],
]);
