<?php

use App\Models\ContentSet;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
});

function metaDescriptionOf(string $html): string
{
    preg_match('/<meta name="description" content="([^"]*)"/', $html, $matches);

    return $matches[1] ?? '';
}

function ownerlessDescriptionSet(User $owner, string $title): ContentSet
{
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, ['title' => $title]);
    $set->forceFill(['description' => null])->save();

    return $set->fresh();
}

it('gives every set page a meta description of its own', function (): void {
    $owner = User::factory()->create();
    $first = ownerlessDescriptionSet($owner, 'Matematika savollari');
    $second = ownerlessDescriptionSet($owner, 'Ona tili savollari');

    $firstMeta = metaDescriptionOf(
        $this->actingAs($owner)->get('/uz/games/'.$first->uuid)->assertOk()->getContent()
    );
    $secondMeta = metaDescriptionOf(
        $this->actingAs($owner)->get('/uz/games/'.$second->uuid)->assertOk()->getContent()
    );

    expect($firstMeta)->toContain('Matematika savollari')
        ->and($secondMeta)->toContain('Ona tili savollari')
        ->and($firstMeta)->not->toBe($secondMeta)
        ->and($firstMeta)->not->toBe(__('seo.pages.default.description'));
});

it('prefers the description the owner wrote', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['description' => "Sinf uchun tayyorlangan takrorlash to'plami"])->save();

    $meta = metaDescriptionOf(
        $this->actingAs($owner)->get('/uz/games/'.$set->fresh()->uuid)->assertOk()->getContent()
    );

    expect($meta)->toContain(e("Sinf uchun tayyorlangan takrorlash to'plami"));
});

it('folds a multi-line owner description into one attribute value', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['description' => "Birinchi qator\n\nIkkinchi qator"])->save();

    expect($set->fresh()->seoSummary())->toBe('Birinchi qator Ikkinchi qator');
});

it('caps the meta description at the length search engines keep', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['description' => str_repeat('a', 400)])->save();

    expect(mb_strlen($set->fresh()->seoSummary()))->toBeLessThanOrEqual(ContentSet::SEO_SUMMARY_LIMIT + 3);
});

it('never states an unchosen subject as a fact', function (): void {
    $owner = User::factory()->create();
    $set = ownerlessDescriptionSet($owner, 'Fansiz savollar');

    expect(data_get($set->config, 'subject_fallback'))->toBe('other')
        ->and($set->subject_id)->toBeNull()
        ->and($set->seoSummary())->not->toContain(__('games.other_subject'))
        ->and($set->pageSummary())->not->toContain(__('games.other_subject'));
});

it('drops a fact the set does not carry instead of inventing one', function (): void {
    $owner = User::factory()->create();
    $set = ownerlessDescriptionSet($owner, 'Sinfsiz savollar');
    $set->forceFill(['grade_id' => null, 'config' => array_merge((array) $set->config, ['grade_ids' => []])])->save();

    $summary = $set->fresh()->seoSummary();

    expect($summary)->toContain('Sinfsiz savollar')
        ->and($summary)->toContain(trans_choice('games.set_summary.questions', $set->items_count, ['count' => $set->items_count]));
});

it('falls back to the composed sentence on the page body too', function (): void {
    $owner = User::factory()->create();
    $set = ownerlessDescriptionSet($owner, 'Tana matni uchun');

    $html = $this->actingAs($owner)->get('/uz/games/'.$set->uuid)->assertOk()->getContent();

    expect($html)->toContain(e($set->pageSummary()));
});

it('counts questions with the plural form the locale actually uses', function (): void {
    app()->setLocale('ru');

    expect(trans_choice('games.set_summary.questions', 1, ['count' => 1]))->toBe('1 вопрос')
        ->and(trans_choice('games.set_summary.questions', 3, ['count' => 3]))->toBe('3 вопроса')
        ->and(trans_choice('games.set_summary.questions', 11, ['count' => 11]))->toBe('11 вопросов')
        ->and(trans_choice('games.set_summary.questions', 22, ['count' => 22]))->toBe('22 вопроса');
});

it('has dropped the children slogan from every locale default', function (string $locale, string $removed): void {
    expect(trans('seo.pages.default.description', [], $locale))->not->toContain($removed)
        ->and(trans('seo.default_description', [], $locale))->not->toContain($removed)
        ->and(trans('seo.pages.default.description', [], $locale))->toContain('EduGames.uz');
})->with([
    ['uz', 'bolalar'],
    ['en', 'children'],
    ['ru', 'детей'],
    ['de', 'Kinder'],
    ['es', 'niños'],
]);

it('keeps the set summary keys in step across locales', function (string $locale): void {
    $keys = ['meta', 'meta_plain', 'page', 'page_plain', 'questions'];

    foreach ($keys as $key) {
        expect(trans('games.set_summary.'.$key, [], $locale))->toBeString()
            ->and(trans('games.set_summary.'.$key, [], $locale))->not->toBe('games.set_summary.'.$key);
    }

    expect(trans('games.set_summary.meta', [], $locale))->toContain(':title')
        ->toContain(':game')
        ->toContain(':facts');
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('gives the prefixed play URL the same set-specific description as the plain set page', function (string $gameKey, string $playPath): void {
    $owner = User::factory()->create();
    $subject = EducationSubject::query()->where('name', 'Matematika')->firstOrFail();
    $set = GameSetFactory::create($owner, $gameKey, ['title' => 'Modal fe\'llar mashqi']);
    $set->forceFill([
        'description' => null,
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'subject_id' => $subject->getKey(),
    ])->save();
    $set = $set->fresh();
    auth()->logout();

    $plain = metaDescriptionOf($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent());
    $play = metaDescriptionOf($this->get('/uz/games/'.$playPath.'/'.$set->uuid)->assertOk()->getContent());

    expect($play)->toBe($plain)
        ->and($play)->toContain(e($set->title))
        ->and($play)->toContain($subject->localizedName('uz'))
        ->and($play)->not->toBe(e(__('seo.pages.default.description')));
})->with([
    [GameContentService::GAME_TUG_OF_WAR, 'tug-of-war'],
    [GameContentService::GAME_BARABAN, 'baraban'],
    [GameContentService::GAME_MATCH_PAIRS, 'match-pairs'],
    [GameContentService::GAME_GROUPING, 'grouping'],
    [GameContentService::GAME_JEOPARDY, 'jeopardy'],
    [GameContentService::GAME_TICKETS, 'tickets'],
    [GameContentService::GAME_TRUE_FALSE, 'true-false'],
]);

it('keeps the owner description out of a prefixed play URL a stranger reaches', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['description' => 'MAXFIY-TAVSIF-SIRLI'])->save();
    $set = $set->fresh();
    auth()->logout();

    expect($set->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);

    $plain = $this->get('/uz/games/'.$set->uuid);
    $play = $this->get('/uz/games/tug-of-war/'.$set->uuid);

    $plain->assertForbidden();
    $play->assertForbidden();

    expect($plain->getContent())->not->toContain('MAXFIY-TAVSIF-SIRLI')
        ->and($play->getContent())->not->toContain('MAXFIY-TAVSIF-SIRLI');
});

it('still shows the owner their own private set description on the prefixed play URL', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['description' => 'Sinf uchun maxfiy takrorlash'])->save();
    $set = $set->fresh();

    $plain = metaDescriptionOf($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent());
    $play = metaDescriptionOf($this->get('/uz/games/tug-of-war/'.$set->uuid)->assertOk()->getContent());

    expect($play)->toBe($plain)
        ->and($play)->toContain('Sinf uchun maxfiy takrorlash');
});
