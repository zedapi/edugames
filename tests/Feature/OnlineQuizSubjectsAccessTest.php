<?php

use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\OnlineQuizService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
});

function quizSubject(User $owner, string $name, string $visibility, string $language = 'uz'): OnlineQuizSubject
{
    return OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => $name,
        'slug' => Str::slug($name).'-'.Str::random(4),
        'language' => $language,
        'visibility' => $visibility,
        'config' => [],
        'is_active' => true,
    ]);
}

it('rejects unauthenticated online-quiz subjects requests', function (): void {
    $this->get('/api/online-quiz/subjects')->assertRedirect();
});

it('returns owned and public subjects but never another user private subject', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();

    $ownPrivate = quizSubject($owner, 'My private quiz', GameContentService::VISIBILITY_PRIVATE);
    $ownPublic = quizSubject($owner, 'My public quiz', GameContentService::VISIBILITY_PUBLIC);
    $strangerPublic = quizSubject($stranger, 'Stranger public quiz', GameContentService::VISIBILITY_PUBLIC);
    $strangerPrivate = quizSubject($stranger, 'Stranger private quiz', GameContentService::VISIBILITY_PRIVATE);

    $ids = collect(
        $this->actingAs($owner)
            ->getJson('/api/online-quiz/subjects')
            ->assertOk()
            ->json('data')
    )->pluck('id')->all();

    expect($ids)->toContain($ownPrivate->getKey());
    expect($ids)->toContain($ownPublic->getKey());
    expect($ids)->toContain($strangerPublic->getKey());
    // The stranger's private quiz must never surface to another user's client.
    expect($ids)->not->toContain($strangerPrivate->getKey());
});

it('keeps the hosts own subjects in the picker and lets search reach past the catalog cap', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();

    quizSubject($owner, 'My own quiz', GameContentService::VISIBILITY_PRIVATE);
    quizSubject($stranger, 'Stranger public quiz', GameContentService::VISIBILITY_PUBLIC);
    quizSubject($stranger, 'Stranger private quiz', GameContentService::VISIBILITY_PRIVATE);

    $response = $this->actingAs($owner)->getJson('/api/online-quiz/subjects')->assertOk();
    $names = collect($response->json('data'))->pluck('name');

    expect($names)->toContain('My own quiz')
        ->and($names)->toContain('Stranger public quiz')
        ->and($names)->not->toContain('Stranger private quiz')
        // Nothing was dropped, and the payload says so instead of staying silent.
        ->and($response->json('meta.truncated'))->toBeFalse();

    // Server-side search keeps any subject reachable once the catalog is capped.
    $searched = collect(
        $this->actingAs($owner)
            ->getJson('/api/online-quiz/subjects?q=Stranger')
            ->assertOk()
            ->json('data')
    )->pluck('name');

    expect($searched)->toContain('Stranger public quiz')
        ->and($searched)->not->toContain('My own quiz')
        ->and($searched)->not->toContain('Stranger private quiz');
});

it('searches quizzes for the typed characters themselves', function (string $term, string $match): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();

    foreach (['Foiz 50% kitob', 'Foiz 500 kitob', 'daraja_a savol', 'darajaXa savol', 'Zo!r savol', 'Zor savol'] as $name) {
        quizSubject($stranger, $name, GameContentService::VISIBILITY_PUBLIC);
        quizSubject($stranger, 'Tavsif', GameContentService::VISIBILITY_PUBLIC)->forceFill(['description' => $name])->save();
    }

    $picker = $this->actingAs($owner)
        ->getJson('/api/online-quiz/subjects?'.http_build_query(['q' => $term]))
        ->assertOk()
        ->json('data');
    $hub = app(OnlineQuizService::class)->paginateSubjectsForUser($owner, ['q' => $term], 50, 'page');

    expect(array_column($picker, 'name'))->toBe([$match])
        ->and(collect($hub->items())->map(fn (OnlineQuizSubject $subject): string => $subject->description ?? $subject->name)->all())->toBe([$match, $match]);
})->with([
    'percent sign' => ['50% K', 'Foiz 50% kitob'],
    'underscore' => ['Daraja_a', 'daraja_a savol'],
    'exclamation mark' => ['zo!r', 'Zo!r savol'],
]);

it('offers hub language filter options across both panels and never leaks a foreign private language', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();

    quizSubject($stranger, 'Stranger public quiz', GameContentService::VISIBILITY_PUBLIC, 'de');
    quizSubject($stranger, 'Stranger private quiz', GameContentService::VISIBILITY_PRIVATE, 'fr');
    quizSubject($owner, 'My private quiz', GameContentService::VISIBILITY_PRIVATE, 'es');

    // Both visibility panels render in one request behind a single shared
    // filter, so its options span what this viewer can see in either panel.
    $options = array_keys(
        $this->actingAs($owner)
            ->get('/uz/games/online-quiz')
            ->assertOk()
            ->viewData('languageOptions')
    );

    expect($options)->toContain('de')
        ->and($options)->toContain('es');

    // 'fr' exists solely on the stranger's private set, so offering it would
    // disclose that the set exists.
    expect($options)->not->toContain('fr');
});

it('offers content languages beyond the five UI locales in the subject builder', function (): void {
    $owner = User::factory()->create();

    // @js() escapes non-ASCII, so the native name renders as "Français";
    // the English name is asserted instead because it survives verbatim.
    $this->actingAs($owner)
        ->get('/uz/games/online-quiz/create')
        ->assertOk()
        // French is not a UI locale but is a valid content language, so the picker
        // must reach it through the searchable dropdown.
        ->assertSee('French', false)
        ->assertSee(__('games.language_search_placeholder'), false);
});
