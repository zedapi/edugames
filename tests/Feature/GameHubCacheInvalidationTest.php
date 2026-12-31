<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

if (! function_exists('qaGamePayload')) {
    function qaManyQuestions(int $count = 10): array
    {
        return array_map(fn (int $i): array => [
            'type' => 'test',
            'prompt' => 'Savol '.($i + 1),
            'correct_option' => 1,
            'options' => [
                ['text' => 'A'.$i],
                ['text' => 'B'.$i],
                ['text' => 'C'.$i],
                ['text' => 'D'.$i],
            ],
        ], range(0, $count - 1));
    }

    function qaGamePayload(array $overrides = []): array
    {
        $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->first();
        $gradeId = $subject?->grades->first()?->getKey() ?? EducationGrade::query()->value('id');
        $subjectId = $subject?->getKey() ?? EducationSubject::query()->value('id');

        return array_replace_recursive([
            'title' => 'Arqon tortish to\'plami',
            'description' => 'QA test to\'plami: sinov uchun tayyorlangan savollar.',
            'game_key' => GameContentService::GAME_TUG_OF_WAR,
            'language' => 'uz',
            'grade_id' => $gradeId,
            'subject_id' => $subjectId,
            'visibility' => GameContentService::VISIBILITY_PRIVATE,
            'questions' => qaManyQuestions(10),
        ], $overrides);
    }
}

if (! function_exists('qaUnlimitedTug')) {
    function qaUnlimitedTug(User $user, string $planCode = 'premium'): Subscription
    {
        $plan = Plan::query()->where('code', $planCode)->firstOrFail();
        $now = now();

        return Subscription::query()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'source' => 'test',
            'starts_at' => $now,
            'ends_at' => $now->copy()->addMonths((int) $plan->duration_months)->endOfDay(),
            'current_period_starts_at' => $now,
            'current_period_ends_at' => $now->copy()->addMonth()->endOfDay(),
        ]);
    }
}

it('reflects a newly created public set on an already cached public hub', function (): void {
    $owner = User::factory()->create();
    qaUnlimitedTug($owner);

    $first = qaGamePayload([
        'title' => 'First public set',
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'subject_id' => 'other',
    ]);
    $this->actingAs($owner)->post('/uz/games', $first)->assertRedirect();

    // Warm the public-hub cache: at this point only the first set exists.
    $this->actingAs($owner)
        ->get('/uz/games/tug-of-war?tab=public')
        ->assertOk()
        ->assertSee('First public set')
        ->assertDontSee('Second public set');

    $second = qaGamePayload([
        'title' => 'Second public set',
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'subject_id' => 'other',
    ]);
    $this->actingAs($owner)->post('/uz/games', $second)->assertRedirect();

    // Without cache invalidation the stale cached page would still omit the new
    // set; creating a public set must bump the public-hub version.
    $this->actingAs($owner)
        ->get('/uz/games/tug-of-war?tab=public')
        ->assertOk()
        ->assertSee('First public set')
        ->assertSee('Second public set');
});

it('drops a deleted set from an already cached owner hub', function (): void {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', qaGamePayload(['title' => 'Deletable owner set', 'subject_id' => 'other']))
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();

    // Warm the owner (me) hub cache with the set present.
    $this->actingAs($owner)
        ->get('/uz/games/tug-of-war?tab=me')
        ->assertOk()
        ->assertSee('Deletable owner set');

    $this->actingAs($owner)->delete('/uz/games/'.$set->uuid)->assertRedirect();

    // Deletion must invalidate the owner-scoped hub cache.
    $this->actingAs($owner)
        ->get('/uz/games/tug-of-war?tab=me')
        ->assertOk()
        ->assertDontSee('Deletable owner set');
});

it('re-checks a cached public hub against the set as it is now', function (array $change): void {
    $owner = User::factory()->create();
    qaUnlimitedTug($owner);

    $this->actingAs($owner)->post('/uz/games', qaGamePayload([
        'title' => 'Quietly hidden set',
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'subject_id' => 'other',
    ]))->assertRedirect();

    $titles = fn (string $panel): array => collect($this->get('/uz/games/tug-of-war')->assertOk()->viewData($panel)->items())->pluck('title')->all();

    expect($titles('publicSets'))->toBe(['Quietly hidden set'])
        ->and($titles('mineSets'))->toBe(['Quietly hidden set']);

    ContentSet::query()->where('owner_id', $owner->getKey())->update($change);

    expect($titles('publicSets'))->toBe([])
        ->and($titles('mineSets'))->toBe(['Quietly hidden set']);

    auth()->logout();

    $this->get('/uz/games/tug-of-war')->assertOk()->assertDontSee('Quietly hidden set');
})->with([
    'made private' => [['visibility' => GameContentService::VISIBILITY_PRIVATE]],
    'no longer published' => [['status' => 'draft']],
]);
