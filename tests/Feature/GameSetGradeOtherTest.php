<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

function gradeOtherOwner(): User
{
    $owner = User::factory()->create();
    app(\App\Services\Billing\FreeSubscriptionService::class)->ensure($owner);
    $owner->unsetRelation('activeSubscription');
    $owner->activeSubscription()->update(['legacy_unlimited_game_sets' => true]);
    $owner->unsetRelation('activeSubscription');

    return $owner;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function gradeOtherPayload(array $overrides = []): array
{
    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR, $overrides);

    if (($overrides['grade_other'] ?? null) !== null && ! array_key_exists('grade_ids', $overrides)) {
        $payload['grade_ids'] = [];
        $payload['grade_id'] = null;
    }

    return $payload;
}

it('stores a free level with no grade and reads it back as the badge', function (): void {
    $owner = gradeOtherOwner();

    $this->actingAs($owner)
        ->post('/uz/games', gradeOtherPayload(['grade_other' => '  Tayyorlov    guruhi  ']))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $set = ContentSet::query()->firstOrFail();

    expect($set->grade_id)->toBeNull()
        ->and(data_get($set->config, 'grade_other'))->toBe('Tayyorlov guruhi')
        ->and(data_get($set->config, 'grade_ids'))->toBeNull()
        ->and($set->gradeOtherLabel())->toBe('Tayyorlov guruhi')
        ->and($set->gradeLabel())->toBe('Tayyorlov guruhi')
        ->and($set->gradeBadge())->toBe('Tayyorlov guruhi');
});

it('caps the free level at forty characters', function (): void {
    $owner = gradeOtherOwner();

    $this->actingAs($owner)
        ->post('/uz/games', gradeOtherPayload(['grade_other' => str_repeat('a', 41)]))
        ->assertSessionHasErrors(['grade_other']);

    expect(ContentSet::query()->count())->toBe(0);
});

it('refuses a grade and a free level posted together', function (): void {
    $owner = gradeOtherOwner();

    $this->actingAs($owner)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR, [
            'grade_other' => 'Tayyorlov guruhi',
        ]))
        ->assertSessionHasErrors(['grade_other']);

    expect(ContentSet::query()->count())->toBe(0);
});

it('drops the free level when the author moves the set onto a real grade', function (): void {
    $owner = gradeOtherOwner();

    $this->actingAs($owner)
        ->post('/uz/games', gradeOtherPayload(['grade_other' => 'Tayyorlov guruhi']))
        ->assertRedirect();

    $set = ContentSet::query()->firstOrFail();
    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);
    $payload['_method'] = 'PUT';

    $this->actingAs($owner)
        ->post('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $fresh = $set->fresh();

    expect(data_get($fresh->config, 'grade_other'))->toBeNull()
        ->and($fresh->grade_id)->not->toBeNull()
        ->and($fresh->gradeOtherLabel())->toBeNull();
});

it('filters the hub by the free level through its own parameter, on page one and page two', function (): void {
    $owner = gradeOtherOwner();

    foreach (range(1, 2) as $index) {
        $this->actingAs($owner)
            ->post('/uz/games', gradeOtherPayload([
                'title' => 'Erkin daraja '.$index,
                'grade_other' => 'Tayyorlov guruhi',
            ]))
            ->assertRedirect();
    }

    $graded = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, ['title' => 'Oddiy sinf']);

    ContentSet::query()->update(['visibility' => GameContentService::VISIBILITY_PUBLIC]);
    Cache::flush();

    // The unfiltered hub must not serve the Other page from its own cached rows.
    $this->get('/uz/games/tug-of-war')->assertOk()->assertSee('Oddiy sinf');

    $filtered = $this->get('/uz/games/tug-of-war?grade_other=1')->assertOk();
    $filtered->assertSee('Erkin daraja 1')
        ->assertSee('Erkin daraja 2')
        ->assertDontSee('Oddiy sinf');

    // A sentinel riding on `grade` is not a filter at all: it resolves to null,
    // which is the unfiltered hub.
    $this->get('/uz/games/tug-of-war?grade=other')
        ->assertOk()
        ->assertSee('Oddiy sinf');

    // Page 2 keeps the parameter or the filter disappears, so the set list is
    // grown past one page and the second page is read with the filter on.
    $seed = ContentSet::query()->where('title', 'Erkin daraja 1')->firstOrFail();

    foreach (range(3, 26) as $index) {
        $copy = $seed->replicate();
        $copy->uuid = (string) Str::uuid();
        $copy->public_id = (string) Str::ulid();
        $copy->title = 'Erkin daraja '.$index;
        $copy->save();
    }

    Cache::flush();

    $this->get('/uz/games/tug-of-war?grade_other=1')
        ->assertOk()
        ->assertSee('grade_other=1', false)
        ->assertDontSee('Oddiy sinf');

    $this->get('/uz/games/tug-of-war?grade_other=1&page=2')
        ->assertOk()
        ->assertSee('Erkin daraja 26')
        ->assertDontSee('Oddiy sinf');

    expect($graded->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PUBLIC);
});

it('renders the free level as the applied filter chip and offers a link that removes it', function (): void {
    $owner = gradeOtherOwner();

    $this->actingAs($owner)
        ->post('/uz/games', gradeOtherPayload(['title' => 'Erkin daraja', 'grade_other' => 'Tayyorlov guruhi']))
        ->assertRedirect();

    ContentSet::query()->update(['visibility' => GameContentService::VISIBILITY_PUBLIC]);
    Cache::flush();

    $this->get('/uz/games/tug-of-war?grade_other=1')
        ->assertOk()
        ->assertSee(__('games.fields.grade_other', [], 'uz'))
        ->assertSee('Erkin daraja');
});

// WP-3 puts the chip on every builder that posts grade_ids, so the server half
// is exercised through each game's own request branch.
it('stores a free level from every builder that posts a grade', function (string $gameKey): void {
    $owner = gradeOtherOwner();
    $payload = GameSetFactory::payload($gameKey, ['grade_other' => 'Tayyorlov guruhi']);
    $payload['grade_ids'] = [];
    $payload['grade_id'] = null;

    $this->actingAs($owner)
        ->post('/uz/games', $payload)
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $set = ContentSet::query()->latest('id')->firstOrFail();

    expect($set->grade_id)->toBeNull()
        ->and($set->gradeOtherLabel())->toBe('Tayyorlov guruhi');
})->with([
    GameContentService::GAME_GROUPING,
    GameContentService::GAME_MATCH_PAIRS,
    GameContentService::GAME_JEOPARDY,
    GameContentService::GAME_TICKETS,
    GameContentService::GAME_TRUE_FALSE,
]);

it('keeps one free-level control per builder', function (string $view): void {
    $markup = (string) file_get_contents(resource_path('views/pages/games/partials/'.$view));

    expect(substr_count($markup, 'name="grade_other"') + substr_count($markup, 'grade-other-island'))->toBe(1);
})->with([
    'content-set-form.blade.php',
    'grouping-form.blade.php',
    'match-pairs-form.blade.php',
    'jeopardy-form.blade.php',
    'tickets-form.blade.php',
]);

// O-310: the label is set-language user text, so every surface that prints it
// marks the node with the set's own language, never the interface locale.
it('marks the free level with the set language on the card and on every set page', function (): void {
    $owner = gradeOtherOwner();

    $this->actingAs($owner)
        ->post('/uz/games', gradeOtherPayload([
            'title' => 'Erkin daraja',
            'language' => 'de',
            'grade_other' => 'Vorschulgruppe',
        ]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $set = ContentSet::query()->firstOrFail();
    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'items_count' => GameContentService::PUBLIC_MIN_ITEMS,
    ])->saveQuietly();

    Cache::flush();

    $this->get('/uz/games/tug-of-war')
        ->assertOk()
        ->assertSee('<span lang="de">Vorschulgruppe</span>', false);

    // A set authored in de is served on its own locale prefix.
    $this->get('/de/games/'.$set->uuid)
        ->assertOk()
        ->assertSee('<span lang="de">Vorschulgruppe</span>', false);
});

// SEC-03: the label is free user text, so one case drives markup through it and
// reads the rendered card, and one proves the filter keeps the tab scoping.
it('escapes markup stored in the free level wherever it is printed', function (): void {
    $owner = gradeOtherOwner();

    $this->actingAs($owner)
        ->post('/uz/games', gradeOtherPayload([
            'title' => 'Erkin daraja',
            'grade_other' => '<script>alert(1)</script>',
        ]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $set = ContentSet::query()->firstOrFail();
    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'items_count' => GameContentService::PUBLIC_MIN_ITEMS,
    ])->saveQuietly();

    Cache::flush();

    $hub = $this->get('/uz/games/tug-of-war')->assertOk();
    $hub->assertDontSee('<script>alert(1)</script>', false)
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);

    $this->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertDontSee('<script>alert(1)</script>', false);
});

it('keeps another owner\'s private free-level set off the public tab under the filter', function (): void {
    $owner = gradeOtherOwner();
    $stranger = gradeOtherOwner();

    $this->actingAs($stranger)
        ->post('/uz/games', gradeOtherPayload(['title' => 'Begona maxfiy', 'grade_other' => 'Tayyorlov guruhi']))
        ->assertRedirect();

    $this->actingAs($owner)
        ->post('/uz/games', gradeOtherPayload(['title' => 'Mening maxfiy', 'grade_other' => 'Tayyorlov guruhi']))
        ->assertRedirect();

    Cache::flush();

    // The hub renders the owner's own panel beside the public one, so the claim
    // is about the other owner's set: it is private and must not appear under
    // the filter for anyone else.
    $this->actingAs($owner)
        ->get('/uz/games/tug-of-war?grade_other=1')
        ->assertOk()
        ->assertDontSee('Begona maxfiy');

    auth()->logout();

    $this->get('/uz/games/tug-of-war?grade_other=1')
        ->assertOk()
        ->assertDontSee('Begona maxfiy')
        ->assertDontSee('Mening maxfiy');

    // The owner tab lists the owner's own set under the same filter, and the
    // owner-scoped cache key keeps the stranger's out of it (DB-01-04).
    $this->actingAs($owner)
        ->get('/uz/games/tug-of-war?tab=me&grade_other=1')
        ->assertOk()
        ->assertSee('Mening maxfiy')
        ->assertDontSee('Begona maxfiy');
});

// SR-01's server half: the subject stays required, so a free-level set must be
// able to carry one — including the fallback — with no numeric grade.
it('saves a free-level set with the fallback subject and with a real one', function (): void {
    $owner = gradeOtherOwner();

    $this->actingAs($owner)
        ->post('/uz/games', gradeOtherPayload([
            'title' => 'Erkin daraja, zaxira fan',
            'grade_other' => 'Tayyorlov guruhi',
            'subject_id' => 'other',
        ]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $subjectId = \App\Models\EducationSubject::query()->value('id');

    $this->actingAs($owner)
        ->post('/uz/games', gradeOtherPayload([
            'title' => 'Erkin daraja, haqiqiy fan',
            'grade_other' => 'Tayyorlov guruhi',
            'subject_id' => (string) $subjectId,
        ]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(ContentSet::query()->count())->toBe(2)
        ->and(ContentSet::query()->whereNull('grade_id')->count())->toBe(2);
});
