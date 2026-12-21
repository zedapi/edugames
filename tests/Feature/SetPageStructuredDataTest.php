<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['edugames.seo.index' => true]);
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
});

/**
 * @return list<array<string, mixed>>
 */
function structuredDataOf(string $html): array
{
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);

    return array_map(
        static fn (string $block): array => (array) json_decode(html_entity_decode($block, ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR),
        $matches[1] ?? []
    );
}

function publishedSetFor(User $owner, string $title, array $attributes = []): ContentSet
{
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, ['title' => $title]);
    $gradeId = (int) EducationGrade::query()->where('number', 5)->value('id');

    $set->forceFill(array_merge([
        'description' => null,
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'grade_id' => $gradeId,
        'config' => array_merge((array) $set->config, ['grade_ids' => [$gradeId]]),
    ], $attributes))->save();

    return $set->fresh();
}

it('describes the set and its trail in structured data', function (): void {
    $owner = User::factory()->create();
    $owner->forceFill(['name' => 'Dilnoza Karimova'])->save();
    $set = publishedSetFor($owner, 'Kasrlar ustida amallar');
    auth()->logout();

    $nodes = structuredDataOf($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent());
    $types = array_column($nodes, '@type');

    expect($types)->toBe(['Game', 'BreadcrumbList']);

    $game = $nodes[0];

    expect($game['name'])->toBe('Kasrlar ustida amallar')
        ->and($game['url'])->toBe(url('/uz/games/'.$set->uuid))
        ->and($game['description'])->toBe("Kasrlar ustida amallar - Arqon tortish o'yini uchun savol to'plami: 5-sinf, 10 ta savol.")
        ->and($game['author'])->toBe(['@type' => 'Person', 'name' => 'Dilnoza Karimova'])
        ->and($game['inLanguage'])->toBe($set->language)
        ->and($game['@context'])->toBe('https://schema.org');
});

it('walks the trail from home to the games index to this set, in absolute urls', function (): void {
    $owner = User::factory()->create();
    $set = publishedSetFor($owner, 'Kasrlar ustida amallar');
    auth()->logout();

    $nodes = structuredDataOf($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent());
    $trail = $nodes[1]['itemListElement'];

    expect(array_column($trail, 'position'))->toBe([1, 2, 3])
        ->and($trail[1]['item'])->toBe(url('/uz/games'))
        ->and($trail[2])->toBe([
            '@type' => 'ListItem',
            'position' => 3,
            'name' => 'Kasrlar ustida amallar',
            'item' => url('/uz/games/'.$set->uuid),
        ]);
});

it('names the chosen subject and never the unchosen marker', function (): void {
    $owner = User::factory()->create();
    $subjectId = (int) EducationSubject::query()->where('name', 'Matematika')->value('id');
    $withSubject = publishedSetFor($owner, 'Kasrlar ustida amallar', ['subject_id' => $subjectId]);
    $withoutSubject = publishedSetFor($owner, 'Fansiz savollar');
    auth()->logout();

    $named = structuredDataOf($this->get('/uz/games/'.$withSubject->uuid)->assertOk()->getContent())[0];
    $unnamed = structuredDataOf($this->get('/uz/games/'.$withoutSubject->uuid)->assertOk()->getContent())[0];

    expect($named['about'])->toBe(['@type' => 'Thing', 'name' => 'Matematika'])
        ->and($unnamed)->not->toHaveKey('about')
        ->and(json_encode($unnamed))->not->toContain(__('games.other_subject'));
});

it('leaves a play url that renders the shared head without structured data of its own', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TICKETS, ['title' => 'Kasrlar ustida amallar']);
    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
    ])->save();
    $set = $set->fresh();
    auth()->logout();

    $setHtml = $this->get('/uz/games/'.$set->uuid)->assertOk()->getContent();
    $playHtml = $this->get('/uz/games/tickets/'.$set->uuid)->assertOk()->getContent();

    expect(structuredDataOf($setHtml))->toHaveCount(2)
        ->and(structuredDataOf($playHtml))->toBe([])
        ->and($playHtml)->toContain('<link rel="canonical" href="'.url('/uz/games/'.$set->uuid).'">');
});

it('names no author at all when the set has no owner to name', function (): void {
    $owner = User::factory()->create();
    $set = publishedSetFor($owner, 'Kasrlar ustida amallar');
    auth()->logout();
    $owner->delete();

    $game = structuredDataOf($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent())[0];

    expect($game)->not->toHaveKey('author')
        ->and(json_encode($game, JSON_UNESCAPED_UNICODE))->not->toContain(__('games.deleted_author'))
        ->and(json_encode($game, JSON_UNESCAPED_UNICODE))->not->toContain(__('games.unknown_author'));
});

it('builds the trail in the language the set is served in, not the reader\'s', function (): void {
    $owner = User::factory()->create();
    $set = publishedSetFor($owner, 'Kasrlar ustida amallar', ['language' => 'uz']);
    auth()->logout();

    $trail = structuredDataOf(
        $this->withCookie('locale', 'ru')->get('/uz/games/'.$set->uuid)->assertOk()->getContent()
    )[1]['itemListElement'];

    expect(array_column($trail, 'item'))->toBe([
        url('/uz'),
        url('/uz/games'),
        url('/uz/games/'.$set->uuid),
    ]);
});

it('emits a bare language subtag however the set stored its language', function (): void {
    $owner = User::factory()->create();
    $set = publishedSetFor($owner, 'Kasrlar ustida amallar', ['language' => 'uz_UZ']);
    auth()->logout();

    $game = structuredDataOf($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent())[0];

    expect($game['inLanguage'])->toBe('uz');
});
