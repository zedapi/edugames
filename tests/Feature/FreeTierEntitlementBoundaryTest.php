<?php

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Auth\UserAuthService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use App\Services\Legal\ConsentContext;
use App\Services\Materials\MaterialUsageService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    $this->withHeaders(trustedBrowserContextHeaders());
});

function freeTierRegisteredUser(string $suffix = 'a'): User
{
    return app(UserAuthService::class)->createPasswordUser([
        'name' => 'Free Tier',
        'username' => 'freetier'.$suffix,
        'email' => 'freetier'.$suffix.'@example.com',
        'password' => 'Str0ngPass!',
    ], new ConsentContext('registration', 'uz'));
}

function freeTierTopicCatalog(): array
{
    $grade = EducationGrade::query()->create([
        'source_uuid' => 'grade-free-tier-5',
        'number' => 5,
        'code' => 'grade-free-5',
        'name' => 'Grade 5',
        'is_active' => true,
        'sort_order' => 5,
    ]);

    $subject = EducationSubject::query()->create([
        'source_uuid' => 'subject-free-tier-science',
        'grade_id' => $grade->id,
        'code' => 'science-free-5',
        'name' => 'Science',
        'slug' => 'science-free-5',
        'name_en' => 'Science',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    return compact('grade', 'subject');
}

function freeTierCrosswordPayload(int $index): array
{
    return [
        'topic' => 'Matematika '.$index,
        'word_count' => 5,
        'custom_words' => [
            ['word' => 'son', 'clue' => 'Hisoblash birligi'],
            ['word' => 'raqam', 'clue' => 'Yozuv belgisi'],
            ['word' => 'misol', 'clue' => 'Yechim talab qiladigan savol'],
            ['word' => 'amal', 'clue' => 'Hisoblash harakati'],
            ['word' => 'shakl', 'clue' => "Geometrik ko'rinish"],
        ],
    ];
}

it('grants the free plan at registration with exactly the published limits', function (): void {
    $user = freeTierRegisteredUser();
    $usage = app(MaterialUsageService::class);

    $subscription = $user->activeSubscription()->with('plan')->first();
    expect($subscription)->not->toBeNull()
        ->and($subscription->plan->code)->toBe('free');

    $expected = [
        'worksheet' => 10,
        'math_crossword' => 10,
        'crossword' => 3,
        'topic' => 3,
        'game_set' => 1,
    ];

    foreach ($expected as $feature => $limit) {
        $user->unsetRelation('activeSubscription');
        $snapshot = $usage->snapshot($user, $feature);

        expect($snapshot['limit'])->toBe($limit, "limit for {$feature}")
            ->and($snapshot['used'])->toBe(0)
            ->and($snapshot['remaining'])->toBe($limit)
            ->and($snapshot['unlimited'])->toBeFalse()
            ->and($snapshot['allowed'])->toBeTrue();
    }

    foreach (['game_free', 'support'] as $accessFeature) {
        $user->unsetRelation('activeSubscription');
        $snapshot = $usage->snapshot($user, $accessFeature);

        expect($snapshot['unlimited'])->toBeTrue("{$accessFeature} is access-only")
            ->and($snapshot['allowed'])->toBeTrue();
    }

    // The free plan never carries library access: an absent feature row on the
    // free tier must read as refused, not as unlimited.
    $user->unsetRelation('activeSubscription');
    $library = $usage->snapshot($user, 'library');
    expect($library['allowed'])->toBeFalse()
        ->and($library['limit'])->toBe(0);
});

it('allows exactly ten free worksheets and refuses the eleventh', function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $user = freeTierRegisteredUser();

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($user)
            ->postJson('/api/v1/materials/worksheet/generate', [
                'operation' => 'addition',
                'first_digits' => 2,
                'second_digits' => 2,
                'problem_count' => 12,
            ])
            ->assertOk()
            ->assertJsonPath('usage.used', $attempt)
            ->assertJsonPath('usage.remaining', 10 - $attempt);
    }

    $this->actingAs($user)
        ->postJson('/api/v1/materials/worksheet/generate', [
            'operation' => 'addition',
            'first_digits' => 2,
            'second_digits' => 2,
            'problem_count' => 12,
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', __('materials.errors.limit_reached'));
});

it('allows exactly ten free math crosswords and refuses the eleventh', function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $user = freeTierRegisteredUser();

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($user)
            ->postJson('/api/v1/materials/math-crossword/generate', [
                'operations' => ['addition', 'subtraction'],
                'digits' => 2,
                'question_count' => 15,
                'hide_mode' => 'random',
            ])
            ->assertOk()
            ->assertJsonPath('usage.used', $attempt);
    }

    $this->actingAs($user)
        ->postJson('/api/v1/materials/math-crossword/generate', [
            'operations' => ['addition', 'subtraction'],
            'digits' => 2,
            'question_count' => 15,
            'hide_mode' => 'random',
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', __('materials.errors.limit_reached'));
});

it('allows exactly three free crosswords and refuses the fourth', function (): void {
    $user = freeTierRegisteredUser();

    foreach (range(1, 3) as $attempt) {
        $this->actingAs($user)
            ->postJson('/api/v1/materials/crossword/generate', freeTierCrosswordPayload($attempt))
            ->assertOk()
            ->assertJsonPath('usage.used', $attempt)
            ->assertJsonPath('usage.remaining', 3 - $attempt);
    }

    $this->actingAs($user)
        ->postJson('/api/v1/materials/crossword/generate', freeTierCrosswordPayload(4))
        ->assertStatus(422)
        ->assertJsonPath('message', __('materials.errors.limit_reached'));
});

it('allows exactly three free topics and refuses the fourth', function (): void {
    config(['edugames.openai.topic_key' => '']);

    $user = freeTierRegisteredUser();
    ['grade' => $grade, 'subject' => $subject] = freeTierTopicCatalog();

    $payload = [
        'topic_name' => 'Cars',
        'grade_id' => $grade->id,
        'grade_label' => $grade->name,
        'subject_id' => $subject->id,
        'subject_name' => $subject->name_en,
        'language' => 'en',
        'difficulty' => 'mixed',
        'task_count' => 4,
        'task_types' => ['single_choice', 'short_answer'],
        'task_type_counts' => [
            'single_choice' => 3,
            'short_answer' => 1,
            'fill_blank' => 0,
        ],
    ];

    foreach (range(1, 3) as $attempt) {
        $this->actingAs($user)
            ->postJson('/api/v1/materials/topic/generate', $payload)
            ->assertOk()
            ->assertJsonPath('usage.used', $attempt);
    }

    $this->actingAs($user)
        ->postJson('/api/v1/materials/topic/generate', $payload)
        ->assertStatus(422)
        ->assertJsonPath('message', __('materials.errors.limit_reached'));
});

it('caps the free game-set allowance at one per surface while the flag is on', function (): void {
    config(['plans.game_set_enforced' => true]);

    $user = freeTierRegisteredUser();
    $quota = app(GameSetQuota::class);

    expect($quota->enforced($user))->toBeTrue();
    $quota->consume($user, GameContentService::GAME_TUG_OF_WAR);
    $user->unsetRelation('activeSubscription');

    expect(fn () => $quota->consume($user, GameContentService::GAME_TUG_OF_WAR))->toThrow(RuntimeException::class);
    $user->unsetRelation('activeSubscription');

    // A second surface holds its own allowance, and spends it the same way.
    $quota->consume($user, GameSetQuota::SURFACE_ONLINE_QUIZ);
    $user->unsetRelation('activeSubscription');

    expect(fn () => $quota->consume($user, GameSetQuota::SURFACE_ONLINE_QUIZ))->toThrow(RuntimeException::class);

    // The flag still turns the whole meter off.
    config(['plans.game_set_enforced' => false]);
    $other = freeTierRegisteredUser('b');

    expect($quota->enforced($other))->toBeFalse();
});

it('keeps every creation entry point open when the free window elapses, on the allowance already spent', function (): void {
    $user = freeTierRegisteredUser();
    $subscription = $user->activeSubscription()->firstOrFail();

    // The grant is two months old, so a resume that re-anchored it would open a
    // second crossword bucket instead of returning to this one.
    $subscription->forceFill([
        'current_period_starts_at' => now()->subMonths(2),
        'starts_at' => now()->subMonths(2),
    ])->save();
    $user->unsetRelation('activeSubscription');

    $usage = app(MaterialUsageService::class);
    $usage->consume($user, 'crossword');
    $user->unsetRelation('activeSubscription');

    $subscription->forceFill([
        'current_period_ends_at' => now()->subDay(),
        'ends_at' => now()->subDay(),
    ])->save();
    $user->unsetRelation('activeSubscription');

    // The grant does not expire: the same row is re-opened rather than replaced.
    $resumed = app(FreeSubscriptionService::class)->ensure($user);

    expect($resumed?->getKey())->toBe($subscription->getKey())
        ->and($user->subscriptions()->count())->toBe(1);

    $this->actingAs($user)->get('/uz/games/create')->assertOk();
    $this->actingAs($user)->get('/uz/games/online-quiz/create')->assertOk();

    // Past the entitlement gate, which answered 402 here while the grant was spent,
    // and into the form request that refuses this body on its merits.
    $this->actingAs($user)
        ->postJson('/uz/games/online-quiz/subjects', ['name' => 'Qayta ochilgan'])
        ->assertStatus(422);

    foreach (['worksheet', 'math-crossword', 'crossword', 'topic'] as $material) {
        $this->actingAs($user)
            ->get('/uz/materials/'.$material.'/create')
            ->assertOk();
    }

    $user->unsetRelation('activeSubscription');
    $crossword = $usage->snapshot($user, 'crossword');

    expect($crossword['used'])->toBe(1)
        ->and($crossword['remaining'])->toBe(2);
});

it('restores a full free allowance when a paid plan expires', function (): void {
    $user = User::factory()->create();
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();
    $start = now()->subMonths(4);

    Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $premium->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $start,
        'ends_at' => now()->subDay(),
        'current_period_starts_at' => $start,
        'current_period_ends_at' => now()->subDay(),
    ]);

    $granted = app(FreeSubscriptionService::class)->ensure($user);
    $user->unsetRelation('activeSubscription');

    expect($granted)->not->toBeNull()
        ->and($granted->plan->code)->toBe('free');

    $usage = app(MaterialUsageService::class);

    foreach (['worksheet' => 10, 'crossword' => 3, 'topic' => 3, 'math_crossword' => 10] as $feature => $limit) {
        $user->unsetRelation('activeSubscription');
        $snapshot = $usage->snapshot($user, $feature);

        expect($snapshot['limit'])->toBe($limit, "limit for {$feature}")
            ->and($snapshot['remaining'])->toBe($limit);
    }
});
