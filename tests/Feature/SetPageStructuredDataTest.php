<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
function setPageJsonLd(string $html): array
{
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);

    return array_map(
        static fn (string $block): array => (array) json_decode(html_entity_decode($block, ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR),
        $matches[1] ?? []
    );
}

function setPagePublishedSetFor(User $owner, string $title, array $attributes = []): ContentSet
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
    $set = setPagePublishedSetFor($owner, 'Kasrlar ustida amallar');
    auth()->logout();

    $nodes = setPageJsonLd($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent());
    $types = array_column($nodes, '@type');

    expect($types)->toBe(['Game', 'BreadcrumbList']);

    $game = $nodes[0];

    expect($game['name'])->toBe('Kasrlar ustida amallar')
        ->and($game['url'])->toBe(url('/uz/games/'.$set->uuid))
        ->and($game['description'])->toBe("Kasrlar ustida amallar - Arqon tortish o'yini uchun savol to'plami: 5-sinf, 10 ta savol. Masalan: QA-PROMPT-01; QA-PROMPT-02; QA-PROMPT-03.")
        ->and($game['author'])->toBe(['@type' => 'Person', 'name' => 'Dilnoza Karimova'])
        ->and($game['inLanguage'])->toBe('uz')
        ->and($game['@context'])->toBe('https://schema.org');
});

it('walks the trail from home to the games index to this set, in absolute urls', function (): void {
    $owner = User::factory()->create();
    $set = setPagePublishedSetFor($owner, 'Kasrlar ustida amallar');
    auth()->logout();

    $nodes = setPageJsonLd($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent());
    $trail = $nodes[1]['itemListElement'];

    expect(array_column($trail, 'position'))->toBe([1, 2, 3, 4])
        ->and($trail[1]['item'])->toBe(url('/uz/games'))
        ->and($trail[2])->toBe([
            '@type' => 'ListItem',
            'position' => 3,
            'name' => 'Arqon tortish',
            'item' => url('/uz/games/tug-of-war'),
        ])
        ->and($trail[3])->toBe([
            '@type' => 'ListItem',
            'position' => 4,
            'name' => 'Kasrlar ustida amallar',
            'item' => url('/uz/games/'.$set->uuid),
        ]);
});

it('names the chosen subject and never the unchosen marker', function (): void {
    $owner = User::factory()->create();
    $subjectId = (int) EducationSubject::query()->where('name', 'Matematika')->value('id');
    $withSubject = setPagePublishedSetFor($owner, 'Kasrlar ustida amallar', ['subject_id' => $subjectId]);
    $withoutSubject = setPagePublishedSetFor($owner, 'Fansiz savollar');
    auth()->logout();

    $named = setPageJsonLd($this->get('/uz/games/'.$withSubject->uuid)->assertOk()->getContent())[0];
    $unnamed = setPageJsonLd($this->get('/uz/games/'.$withoutSubject->uuid)->assertOk()->getContent())[0];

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

    expect(setPageJsonLd($setHtml))->toHaveCount(2)
        ->and(setPageJsonLd($playHtml))->toBe([])
        ->and($playHtml)->toContain('<link rel="canonical" href="'.url('/uz/games/'.$set->uuid).'">');
});

it('names no author at all when the set has no owner to name', function (): void {
    $owner = User::factory()->create();
    $set = setPagePublishedSetFor($owner, 'Kasrlar ustida amallar');
    auth()->logout();
    $owner->delete();

    $game = setPageJsonLd($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent())[0];

    expect($game)->not->toHaveKey('author')
        ->and(json_encode($game, JSON_UNESCAPED_UNICODE))->not->toContain(__('games.deleted_author'))
        ->and(json_encode($game, JSON_UNESCAPED_UNICODE))->not->toContain(__('games.unknown_author'));
});

it('builds the trail in the language the set is served in, not the reader\'s', function (): void {
    $owner = User::factory()->create();
    $set = setPagePublishedSetFor($owner, 'Kasrlar ustida amallar', ['language' => 'uz']);
    auth()->logout();

    $trail = setPageJsonLd(
        $this->withCookie('locale', 'ru')->get('/uz/games/'.$set->uuid)->assertOk()->getContent()
    )[1]['itemListElement'];

    expect(array_column($trail, 'item'))->toBe([
        url('/uz'),
        url('/uz/games'),
        url('/uz/games/tug-of-war'),
        url('/uz/games/'.$set->uuid),
    ])
        ->and(array_column($trail, 'name'))->toBe([
            'Bosh sahifa',
            "O'yinlar",
            'Arqon tortish',
            'Kasrlar ustida amallar',
        ]);
});

it('states the set facts in the set language however the reader kept theirs', function (): void {
    $owner = User::factory()->create();
    $subjectId = (int) EducationSubject::query()->where('name', 'Matematika')->value('id');
    $set = setPagePublishedSetFor($owner, 'Kasrlar ustida amallar', ['language' => 'uz', 'subject_id' => $subjectId]);
    auth()->logout();

    $game = setPageJsonLd(
        $this->withCookie('locale', 'ru')->get('/uz/games/'.$set->uuid)->assertOk()->getContent()
    )[0];

    expect($game['description'])->toBe("Kasrlar ustida amallar - Arqon tortish o'yini uchun savol to'plami: Matematika, 5-sinf, 10 ta savol. Masalan: QA-PROMPT-01; QA-PROMPT-02; QA-PROMPT-03.")
        ->and($game['about'])->toBe(['@type' => 'Thing', 'name' => 'Matematika'])
        ->and($game['inLanguage'])->toBe('uz')
        ->and($game['publisher']['name'])->toBe(trans('seo.site_name', [], 'uz'))
        ->and(json_encode($game, JSON_UNESCAPED_UNICODE))->not->toContain('Математика')
        ->and(json_encode($game, JSON_UNESCAPED_UNICODE))->not->toContain('вопрос');
});

it('names no author when the owner row carries no name to print', function (): void {
    $owner = User::factory()->create();
    $owner->forceFill(['name' => ''])->save();
    $owner->profile?->forceFill(['display_name' => ''])->save();
    $set = setPagePublishedSetFor($owner, 'Kasrlar ustida amallar');
    auth()->logout();

    $game = setPageJsonLd($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent())[0];

    expect($game)->not->toHaveKey('author')
        ->and(json_encode($game, JSON_UNESCAPED_UNICODE))->not->toContain(__('games.unknown_author'));
});

it('states one image for the head and the node alike', function (): void {
    $owner = User::factory()->create();
    $set = setPagePublishedSetFor($owner, 'Kasrlar ustida amallar');
    $set->forceFill(['cover_media_id' => (int) DB::table('media_assets')->insertGetId([
        'user_id' => $owner->getKey(),
        'disk' => 'local',
        'path' => 'content/set-cover.webp',
        'mime_type' => 'image/webp',
        'kind' => 'image',
        'created_at' => now(),
        'updated_at' => now(),
    ])])->save();
    $set = $set->fresh();
    auth()->logout();

    DB::table('content_sets')->where('id', $set->getKey())->update(['updated_at' => '2026-12-01 09:00:00']);

    $html = $this->get('/uz/games/'.$set->uuid)->assertOk()->getContent();
    $game = setPageJsonLd($html)[0];

    expect($game['dateModified'])->toBe('2026-12-01T09:00:00+05:00')
        ->and($game['image'])->toBe([url('/uz/games/'.$set->uuid.'/cover-image')])
        ->and($html)->toContain('<meta property="og:image" content="'.url('/uz/games/'.$set->uuid.'/cover-image').'">');
});

it('ships the same two nodes from every view a set page renders', function (string $gameKey, string $title): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, $gameKey, ['title' => $title]);
    $set->forceFill([
        'description' => null,
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
    ])->save();
    $set = $set->fresh();
    auth()->logout();

    $nodes = setPageJsonLd($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent());

    expect(array_column($nodes, '@type'))->toBe(['Game', 'BreadcrumbList'])
        ->and($nodes[0]['name'])->toBe($title)
        ->and(array_column($nodes[1]['itemListElement'], 'position'))->toBe([1, 2, 3, 4]);
})->with([
    [GameContentService::GAME_TUG_OF_WAR, 'Kasrlar ustida amallar'],
    [GameContentService::GAME_GROUPING, 'Guruhlarga ajratish mashqi'],
    [GameContentService::GAME_MATCH_PAIRS, 'Juftlik topish mashqi'],
    [GameContentService::GAME_JEOPARDY, 'Savollar tablosi'],
    [GameContentService::GAME_TICKETS, 'Biletlar mashqi'],
]);

it('emits a bare language subtag however the set stored its language', function (): void {
    $owner = User::factory()->create();
    $set = setPagePublishedSetFor($owner, 'Kasrlar ustida amallar', ['language' => 'uz_UZ']);
    auth()->logout();

    $game = setPageJsonLd($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent())[0];

    expect($game['inLanguage'])->toBe('uz');
});
