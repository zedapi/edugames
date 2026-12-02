<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\SearchDocument;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Materials\EducationCatalogService;
use App\Services\Search\SearchDocumentIndexer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    Redis::shouldReceive('hMget')->andThrow(new RuntimeException('pending counters unavailable'))->byDefault();
    $this->grade = EducationGrade::query()->where('number', 5)->first()
        ?? EducationGrade::query()->create(['number' => 5, 'code' => 'g5', 'name' => '5-sinf', 'is_active' => true, 'sort_order' => 5]);
    $this->grade->forceFill(['name' => '5-sinf', 'name_ru' => '5 класс'])->save();
    $this->subject = EducationSubject::query()->create([
        'grade_id' => $this->grade->getKey(),
        'code' => 'arith-test',
        'name' => 'Hisob-kitob',
        'slug' => 'hisob-kitob-test',
        'name_ru' => 'Арифметика',
        'name_en' => 'Arithmetic',
        'is_active' => true,
        'sort_order' => 1,
    ]);
    $this->subject->grades()->attach($this->grade->getKey(), ['grade_number' => 5]);
});

function localizedNamesSet(User $owner, EducationSubject $subject, EducationGrade $grade): ContentSet
{
    return ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Kasrlar',
        'type' => GameContentService::SET_TYPE,
        'visibility' => 'public',
        'status' => 'published',
        'language' => 'uz',
        'items_count' => 3,
        'subject_id' => $subject->getKey(),
        'grade_id' => $grade->getKey(),
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR, 'grade_ids' => [$grade->getKey()]],
    ]);
}

it('names a subject and a grade in the reader\'s language, falling back to Uzbek', function (): void {
    $bare = new EducationSubject(['name' => 'Tarbiya', 'name_ru' => ' ', 'name_en' => null]);

    expect(collect(['uz', 'ru', 'en', 'de', 'es'])->map(fn (string $locale): string => $this->subject->localizedName($locale))->all())
        ->toBe(['Hisob-kitob', 'Арифметика', 'Arithmetic', 'Arithmetic', 'Arithmetic'])
        ->and($bare->localizedName('ru'))->toBe('Tarbiya')
        ->and($bare->localizedName('en'))->toBe('Tarbiya')
        ->and($this->grade->localizedName('uz'))->toBe('5-sinf')
        ->and($this->grade->localizedName('ru'))->toBe('5 класс')
        ->and($this->grade->localizedName('en'))->toBe('Grade 5');
});

it('shows the subject chip on hub cards in the page language', function (string $locale, string $expected): void {
    localizedNamesSet(User::factory()->create(), $this->subject, $this->grade);

    $html = $this->get('/'.$locale.'/games/tug-of-war?tab=public')->assertOk()->getContent();

    expect($html)->toContain($expected)->not->toContain('Hisob-kitob');
})->with([
    'ru' => ['ru', 'Арифметика'],
    'en' => ['en', 'Arithmetic'],
    'de' => ['de', 'Arithmetic'],
    'es' => ['es', 'Arithmetic'],
]);

it('keeps the Uzbek subject chip on the Uzbek hub', function (): void {
    localizedNamesSet(User::factory()->create(), $this->subject, $this->grade);

    expect($this->get('/uz/games/tug-of-war?tab=public')->assertOk()->getContent())
        ->toContain('Hisob-kitob')->not->toContain('Арифметика');
});

it('builds the set page meta description from localized subject and grade names', function (string $locale, string $expected): void {
    $set = localizedNamesSet(User::factory()->create(), $this->subject, $this->grade);
    $set->forceFill(['language' => $locale])->save();

    preg_match('/<meta name="description" content="([^"]*)"/', $this->get('/'.$locale.'/games/'.$set->uuid)->assertOk()->getContent(), $meta);

    expect(html_entity_decode($meta[1] ?? ''))->toContain($expected);
})->with([
    'uz' => ['uz', 'Hisob-kitob, 5-sinf'],
    'ru' => ['ru', 'Арифметика, 5 класс'],
    'en' => ['en', 'Arithmetic, Grade 5'],
    'de' => ['de', 'Arithmetic'],
]);

it('offers localized names in the hub filter catalogue', function (): void {
    $catalog = $this->get('/ru/games/tug-of-war')->assertOk()->viewData('subjectCatalog');

    expect(collect($catalog)->firstWhere('id', $this->subject->getKey())['name'] ?? null)->toBe('Арифметика');
});

it('gives German and Spanish the English catalogue labels', function (string $locale): void {
    $catalog = app(EducationCatalogService::class)->catalog($locale);

    expect(collect($catalog['subjects'])->firstWhere('id', $this->subject->getKey())['label'] ?? null)->toBe('Arithmetic');
})->with(['de', 'es']);

it('indexes every language\'s subject and grade name so any of them finds the set', function (): void {
    $set = localizedNamesSet(User::factory()->create(), $this->subject, $this->grade);

    app(SearchDocumentIndexer::class)->indexModel($set);

    $keywords = (string) SearchDocument::query()->where('searchable_type', 'content_set')->where('searchable_id', $set->getKey())->value('keywords');

    expect($keywords)->toContain('Hisob-kitob')->toContain('Арифметика')->toContain('Arithmetic')->toContain('5 класс');
});
