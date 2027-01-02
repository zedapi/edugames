<?php

use App\Models\Lesson;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Lessons\LessonAccess;
use App\Services\Lessons\LessonCatalog;
use App\Services\Organizations\SeatService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Feature\Organizations\OrganizationTestSupport;
use Tests\Support\StoredLesson;

uses(RefreshDatabase::class);

const LESSON_PLANS = ['plus', 'premium', 'vip', 'team'];

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    $this->access = app(LessonAccess::class);
});

function lessonReader(?string $plan, array $values = []): User
{
    $user = User::factory()->create();

    if ($plan !== null) {
        Subscription::query()->create([
            'user_id' => $user->getKey(),
            'plan_id' => Plan::query()->where('code', $plan)->sole()->getKey(),
            'status' => 'active',
            'source' => 'payment',
            'starts_at' => now()->subDays(40),
            'ends_at' => now()->addMonth(),
            'current_period_starts_at' => now()->subDays(40),
            'current_period_ends_at' => now()->addMonth(),
            ...$values,
        ]);
    }

    return $user;
}

function lessonRows(): array
{
    return PlanFeature::query()->where('feature_key', LessonAccess::FEATURE_KEY)->with('plan')->get()
        ->mapWithKeys(fn (PlanFeature $row): array => [$row->plan->code => [$row->unlimited, $row->limit_value, $row->period]])
        ->sortKeys()
        ->all();
}

function lessonPlanMigration(): object
{
    return require database_path('migrations/2026_12_27_220000_add_lesson_plan_access.php');
}

function expectOpenPart(?User $user): void
{
    $lesson = StoredLesson::create();
    $all = $lesson->document['slides'];

    expect(test()->access->hasFull($user))->toBeFalse()
        ->and(test()->access->slides($user, $lesson))->toBe(array_slice($all, 0, 4))
        ->and(count($all))->toBeGreaterThan(4);
}

function expectWholeLesson(User $user): void
{
    $lesson = StoredLesson::create();

    expect(test()->access->hasFull($user))->toBeTrue()
        ->and(test()->access->slides($user, $lesson))->toBe($lesson->document['slides']);
}

it('gives a guest the open slides only', fn () => expectOpenPart(null));

it('gives a person without any plan the open slides only', fn () => expectOpenPart(lessonReader(null)));

it('gives the free plan that every account receives the open slides only', function (): void {
    $user = lessonReader(null);
    app(FreeSubscriptionService::class)->ensure($user);

    expect($user->activeSubscription()->exists())->toBeTrue();
    expectOpenPart($user);
});

it('gives the gift plan the open slides only', fn () => expectOpenPart(lessonReader('gift')));

it('gives every paid plan the whole lesson', fn (string $plan) => expectWholeLesson(lessonReader($plan)))->with(LESSON_PLANS);

it('gives a trial of a paid plan the whole lesson', fn () => expectWholeLesson(lessonReader('plus', ['status' => 'trialing'])));

it('gives a team seat the whole lesson and takes it back with the seat', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 3);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($organization, $teacher);
    app(SeatService::class)->activate($member);

    expectWholeLesson($teacher->fresh());

    app(SeatService::class)->suspend($member->refresh());

    expect($this->access->hasFull($teacher->fresh()))->toBeFalse();
});

it('gives the open slides only when the plan row is absent or grants nothing', function (?array $row): void {
    $rows = PlanFeature::query()->where('feature_key', LessonAccess::FEATURE_KEY);
    $row === null ? $rows->delete() : $rows->update($row);

    expectOpenPart(lessonReader('vip'));
})->with([
    'no row' => [null],
    'limit of zero' => [['unlimited' => false, 'limit_value' => 0]],
    'empty limit' => [['unlimited' => false, 'limit_value' => null]],
]);

it('gives the open slides only after the subscription has run out', function (array $values): void {
    expectOpenPart(lessonReader('premium', $values));
})->with([
    'period over' => [fn () => ['ends_at' => now()->subDay(), 'current_period_ends_at' => now()->subDay()]],
    'marked expired' => [['status' => 'expired']],
]);

it('gives a content administrator the whole lesson and another administrator the open slides', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $editor = lessonReader(null);
    $editor->givePermissionTo(config('admin.permissions.content_manage'));
    $operator = lessonReader(null);
    $operator->givePermissionTo([config('admin.permissions.admin_access'), config('admin.permissions.payments_view')]);

    expect($this->access->hasFull($editor->fresh()))->toBeTrue();
    expectOpenPart($operator->fresh());
});

it('gives the open slides only and reports when the plan cannot be read', function (): void {
    Exceptions::fake();
    $user = lessonReader('vip');
    PlanFeature::retrieved(fn () => throw new RuntimeException('plan unreadable'));

    expectOpenPart($user);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'plan unreadable');
});

it('keeps the number of open slides between one and eight whatever the setting holds', function (mixed $value, int $open): void {
    config()->set('edugames.lessons.open_slides', $value);
    $lesson = StoredLesson::create();

    expect($this->access->openSlides())->toBe($open)
        ->and($this->access->slides(null, $lesson))->toBe(array_slice($lesson->document['slides'], 0, $open));
})->with([
    'missing' => [null, 4],
    'zero' => [0, 4],
    'below zero' => [-1, 4],
    'one' => [1, 1],
    'nine' => [9, 8],
    'text' => ['9', 4],
]);

it('writes the lesson row for the paid plans only', function (): void {
    expect(lessonRows())->toBe(array_fill_keys(['plus', 'premium', 'team', 'vip'], [true, null, 'lifetime']))
        ->and(config('plans.feature_keys'))->toContain(LessonAccess::FEATURE_KEY)
        ->and(config('plans.access_features'))->toContain(LessonAccess::FEATURE_KEY)
        ->and(config('plans.feature_order'))->toHaveKey(LessonAccess::FEATURE_KEY);
});

it('adds the missing plan rows and keeps them through the next seeding', function (): void {
    $before = lessonRows();
    PlanFeature::query()->where('feature_key', LessonAccess::FEATURE_KEY)->delete();
    $others = DB::table('plan_features')->orderBy('id')->get()->all();
    $migration = lessonPlanMigration();

    $migration->up();
    $written = lessonRows();
    $migration->up();

    expect($written)->toBe($before)
        ->and(lessonRows())->toBe($before)
        ->and(DB::table('plan_features')->where('feature_key', '!=', LessonAccess::FEATURE_KEY)->orderBy('id')->get()->all())->toEqual($others);

    $this->seed(PlansSeeder::class);

    expect(lessonRows())->toBe($before);
});

it('leaves a row that was changed by hand and a missing plan alone', function (): void {
    $plus = Plan::query()->where('code', 'plus')->sole();
    PlanFeature::query()->where('feature_key', LessonAccess::FEATURE_KEY)->delete();
    $plus->features()->create(['feature_key' => LessonAccess::FEATURE_KEY, 'unlimited' => false, 'limit_value' => 0, 'period' => 'monthly']);
    Plan::query()->where('code', 'team')->sole()->delete();

    lessonPlanMigration()->up();

    expect(lessonRows())->toBe(['plus' => [false, 0, 'monthly'], 'premium' => [true, null, 'lifetime'], 'vip' => [true, null, 'lifetime']]);
});

it('never rolls the plan rows back', function (): void {
    expect(fn () => lessonPlanMigration()->down())->toThrow(RuntimeException::class, 'This migration is forward-only.')
        ->and(lessonRows())->toHaveCount(4);
});

it('finds a draft for a content administrator only and a withdrawn lesson for nobody', function (): void {
    config()->set('edugames.lessons.enabled', true);
    $this->seed(RolesAndPermissionsSeeder::class);
    StoredLesson::create('qoralama');
    StoredLesson::create('olingan', ['status' => Lesson::STATUS_WITHDRAWN, 'published_at' => now()]);
    StoredLesson::published('ochiq');
    $editor = lessonReader(null);
    $editor->givePermissionTo(config('admin.permissions.content_manage'));
    $operator = lessonReader('vip');
    $operator->givePermissionTo(config('admin.permissions.admin_access'));
    $found = fn (?User $user): array => array_values(array_filter(
        ['qoralama', 'olingan', 'ochiq'],
        fn (string $slug): bool => app(LessonCatalog::class)->find('uz', $slug, $user) !== null,
    ));

    expect($found(null))->toBe(['ochiq'])
        ->and($found($operator->fresh()))->toBe(['ochiq'])
        ->and($found($editor->fresh()))->toBe(['qoralama', 'ochiq']);

    config()->set('edugames.lessons.enabled', false);

    expect($found($editor->fresh()))->toBe([]);
});
