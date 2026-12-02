<?php

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Support\GuestBinding;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const TUG_BROWSER_HEADERS = [
    'User-Agent' => 'Pest Test Browser',
    'X-Requested-With' => 'XMLHttpRequest',
    'Accept' => 'application/json',
    'Origin' => 'http://localhost',
];

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Cache::flush();
});

/**
 * Minimal tug-of-war store payload; $options / $correctOption are the parts
 * under test (the answer-option cap), everything else just satisfies the form.
 *
 * @param  array<int, array<string, string>>  $options
 * @return array<string, mixed>
 */
function tugOptionCapPayload(array $options, int $correctOption): array
{
    $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->first();
    $gradeId = $subject?->grades->first()?->getKey() ?? EducationGrade::query()->value('id');

    return [
        'title' => 'Option cap set',
        'description' => 'Cap regression',
        'language' => 'uz',
        'grade_id' => $gradeId,
        'subject_id' => (string) ($subject?->getKey() ?? 'other'),
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => [
            [
                'type' => GameContentService::ITEM_TEST,
                'prompt' => 'Qaysi sayyora eng katta?',
                'correct_option' => $correctOption,
                'options' => $options,
            ],
        ],
    ];
}

/**
 * Persists a tug-of-war set without going through the form request, so a
 * question can hold more options than validation allows (legacy / imported data).
 */
function tugContentSet(User $owner, string $visibility, string $gameKey = GameContentService::GAME_TUG_OF_WAR): ContentSet
{
    return ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Legacy set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => $visibility,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => $gameKey],
    ]);
}

it('rejects a stored question that carries more than four answer options', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/uz/games', tugOptionCapPayload([
            ['text' => 'Merkuriy'],
            ['text' => 'Venera'],
            ['text' => 'Yer'],
            ['text' => 'Mars'],
            ['text' => 'Yupiter'],
            ['text' => 'Saturn'],
        ], 1))
        ->assertStatus(422)
        ->assertJsonValidationErrors('questions.0.options');

    expect(ContentSet::query()->count())->toBe(0);
});

it('rejects a correct option index outside the four allowed slots', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/uz/games', tugOptionCapPayload([
            ['text' => 'Merkuriy'],
            ['text' => 'Venera'],
            ['text' => 'Yer'],
            ['text' => 'Mars'],
        ], 4))
        ->assertStatus(422)
        ->assertJsonValidationErrors('questions.0.correct_option');

    expect(ContentSet::query()->count())->toBe(0);
});

it('caps a legacy question at four options and always keeps the correct answer', function (): void {
    $owner = User::factory()->create();
    $service = app(GameContentService::class);

    $set = tugContentSet($owner, GameContentService::VISIBILITY_PRIVATE);

    $item = ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'type' => GameContentService::ITEM_TEST,
        'prompt' => 'Qaysi sayyora eng katta?',
        'sort_order' => 0,
    ]);

    // Six stored options with the correct one LAST: a naive cap would drop it.
    foreach (['Merkuriy', 'Venera', 'Yer', 'Mars', 'Saturn', 'Yupiter'] as $index => $text) {
        ContentItemOption::query()->create([
            'item_id' => $item->getKey(),
            'text' => $text,
            'is_correct' => $text === 'Yupiter',
            'sort_order' => $index,
        ]);
    }

    $questions = $this->actingAs($owner)
        ->getJson('/uz/games/tug-of-war/'.$set->uuid.'/questions')
        ->assertOk()
        ->json();

    expect($questions)->toHaveCount(1)
        ->and($questions[0]['options'])->toHaveCount(4)
        ->and($questions[0]['options'])->toContain('Yupiter')
        ->and($questions[0]['h'])->toBe($service->fastHash('Yupiter'));

    // The answer hash must still resolve against one of the served options,
    // otherwise the question is unanswerable in the client.
    $servedHashes = array_map(
        fn (string $option): string => $service->fastHash($option),
        $questions[0]['options'],
    );

    expect($servedHashes)->toContain($questions[0]['h']);
});

it('serves tug of war questions to the owner but not to other viewers of a private set', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();

    $set = tugContentSet($owner, GameContentService::VISIBILITY_PRIVATE);

    $item = ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'type' => GameContentService::ITEM_TEST,
        'prompt' => '2 + 2?',
        'sort_order' => 0,
    ]);

    foreach ([['3', false], ['4', true]] as $index => [$text, $isCorrect]) {
        ContentItemOption::query()->create([
            'item_id' => $item->getKey(),
            'text' => $text,
            'is_correct' => $isCorrect,
            'sort_order' => $index,
        ]);
    }

    $this->actingAs($owner)
        ->getJson('/uz/games/tug-of-war/'.$set->uuid.'/questions')
        ->assertOk()
        ->assertJsonCount(1);

    $this->actingAs($stranger)
        ->getJson('/uz/games/tug-of-war/'.$set->uuid.'/questions')
        ->assertForbidden();

    $this->getJson('/uz/games/tug-of-war/'.$set->uuid.'/questions')
        ->assertForbidden();
});

it('does not serve tug of war questions for a set that is not a tug of war game', function (): void {
    $owner = User::factory()->create();

    $set = tugContentSet($owner, GameContentService::VISIBILITY_PUBLIC, GameContentService::GAME_BARABAN);

    $this->actingAs($owner)
        ->getJson('/uz/games/tug-of-war/'.$set->uuid.'/questions')
        ->assertNotFound();
});

it('gives each browser-context guest on one shared address its own tug of war question allowance', function (): void {
    $this->withCredentials();

    $set = tugContentSet(User::factory()->create(), GameContentService::VISIBILITY_PUBLIC);
    $url = '/uz/games/tug-of-war/'.$set->uuid.'/questions';
    $guestA = str_repeat('a', 48);
    $guestB = str_repeat('b', 48);

    for ($i = 0; $i < 120; $i++) {
        $this->withCookie(GuestBinding::COOKIE, $guestA)
            ->withHeaders(TUG_BROWSER_HEADERS)
            ->getJson($url)
            ->assertOk();
    }

    $this->withCookie(GuestBinding::COOKIE, $guestA)
        ->withHeaders(TUG_BROWSER_HEADERS)
        ->getJson($url)
        ->assertStatus(429);

    $this->withCookie(GuestBinding::COOKIE, $guestB)
        ->withHeaders(TUG_BROWSER_HEADERS)
        ->getJson($url)
        ->assertOk();
});

it('bounds tug of war question fetches per address no matter how many bindings a client mints', function (): void {
    $this->withCredentials();

    $set = tugContentSet(User::factory()->create(), GameContentService::VISIBILITY_PUBLIC);
    $url = '/uz/games/tug-of-war/'.$set->uuid.'/questions';

    $this->withHeaders(TUG_BROWSER_HEADERS)->getJson($url)->assertOk();

    for ($i = 1; $i < 600; $i++) {
        $this->withCookie(GuestBinding::COOKIE, sprintf('%048x', $i))
            ->withHeaders(TUG_BROWSER_HEADERS)
            ->getJson($url)
            ->assertOk();
    }

    $this->withCookie(GuestBinding::COOKIE, sprintf('%048x', 600))
        ->withHeaders(TUG_BROWSER_HEADERS)
        ->getJson($url)
        ->assertStatus(429);
});

it('keeps the strict tug of war ceiling for calls with no browser context and leaves the browser bucket intact', function (): void {
    $set = tugContentSet(User::factory()->create(), GameContentService::VISIBILITY_PUBLIC);
    $url = '/uz/games/tug-of-war/'.$set->uuid.'/questions';

    for ($i = 0; $i < 60; $i++) {
        $this->getJson($url)->assertOk();
    }

    $this->getJson($url)->assertStatus(429);

    $this->withHeaders(TUG_BROWSER_HEADERS)->getJson($url)->assertOk();
});

it('bounds an unbound browser-context guest by the address bucket alone', function (): void {
    $set = tugContentSet(User::factory()->create(), GameContentService::VISIBILITY_PUBLIC);
    $url = '/uz/games/tug-of-war/'.$set->uuid.'/questions';

    // No binding is ever sent, so the 120/min player tier never applies: these calls
    // run well past it and are stopped only by the address bucket.
    for ($i = 0; $i < 600; $i++) {
        $this->withHeaders(TUG_BROWSER_HEADERS)->getJson($url)->assertOk();
    }

    $this->withHeaders(TUG_BROWSER_HEADERS)->getJson($url)->assertStatus(429);
});
