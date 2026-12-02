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
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['edugames.seo.index' => true]);
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
});

function titledPublicSet(User $owner, string $title, int $gradeNumber, array $attributes = []): ContentSet
{
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, ['title' => $title]);
    $gradeId = (int) EducationGrade::query()->where('number', $gradeNumber)->value('id');

    $set->forceFill(array_merge([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'grade_id' => $gradeId,
        'config' => array_merge((array) $set->config, ['grade_ids' => [$gradeId]]),
    ], $attributes))->save();

    return $set->fresh();
}

function pageTitleOf(string $html): string
{
    preg_match('/<title>([^<]*)<\/title>/', $html, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}

function ogTitleOf(string $html): string
{
    preg_match('/<meta property="og:title" content="([^"]*)"/', $html, $matches);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}

it('gives two public sets with the same title different page titles', function (): void {
    $owner = User::factory()->create();
    $first = titledPublicSet($owner, 'Matematika', 5);
    $second = titledPublicSet($owner, 'Matematika', 7);
    auth()->logout();

    $firstHtml = $this->get('/uz/games/'.$first->uuid)->assertOk()->getContent();
    $secondHtml = $this->get('/uz/games/'.$second->uuid)->assertOk()->getContent();

    expect(pageTitleOf($firstHtml))->toBe('Matematika — 5-sinf Arqon tortish, 10 savol | EduGames.uz')
        ->and(pageTitleOf($secondHtml))->toBe('Matematika — 7-sinf Arqon tortish, 10 savol | EduGames.uz')
        ->and(ogTitleOf($firstHtml))->toBe(pageTitleOf($firstHtml))
        ->and($firstHtml)->toMatch('/<h1[^>]*>Matematika<\/h1>/');
});

it('leaves a unique title untouched', function (): void {
    $owner = User::factory()->create();
    $set = titledPublicSet($owner, 'Kasrlar ustida amallar', 5);
    titledPublicSet($owner, 'Boshqa mavzu', 5);
    auth()->logout();

    $html = $this->get('/uz/games/'.$set->uuid)->assertOk()->getContent();

    expect(pageTitleOf($html))->toBe('Kasrlar ustida amallar - EduGames.uz')
        ->and(ogTitleOf($html))->toBe('Kasrlar ustida amallar - EduGames.uz');
});

it('treats a title equal to the set subject as generic even when unique', function (): void {
    $owner = User::factory()->create();
    $subjectId = (int) EducationSubject::query()->where('name', 'Matematika')->value('id');
    $set = titledPublicSet($owner, ' matematika ', 5, ['subject_id' => $subjectId]);
    auth()->logout();

    expect(pageTitleOf($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent()))
        ->toBe('matematika — 5-sinf Arqon tortish, 10 savol | EduGames.uz');
});

it('matches duplicates across case and spacing but only among public sets', function (): void {
    $owner = User::factory()->create();
    $set = titledPublicSet($owner, 'Ingliz tili', 5);
    titledPublicSet($owner, 'INGLIZ   TILI', 6, ['visibility' => GameContentService::VISIBILITY_PRIVATE]);
    auth()->logout();

    expect(pageTitleOf($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent()))
        ->toBe('Ingliz tili - EduGames.uz');

    $this->actingAs($owner);
    ContentSet::query()->where('title', 'INGLIZ   TILI')->firstOrFail()
        ->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();
    auth()->logout();

    expect(pageTitleOf($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent()))
        ->toBe('Ingliz tili — 5-sinf Arqon tortish, 10 savol | EduGames.uz');
});

it('omits absent facts and never names the unchosen subject marker', function (): void {
    $owner = User::factory()->create();
    $set = titledPublicSet($owner, 'Informatika', 5, ['grade_id' => null]);
    $set->forceFill(['config' => array_merge((array) $set->config, ['grade_ids' => []])])->save();
    titledPublicSet($owner, 'Informatika', 6);
    auth()->logout();

    $title = pageTitleOf($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent());

    expect(data_get($set->fresh()->config, 'subject_fallback'))->toBe('other')
        ->and($title)->toBe('Informatika — Arqon tortish, 10 savol | EduGames.uz')
        ->and($title)->not->toContain(__('games.other_subject'));
});

it('composes the title in every locale', function (string $locale, string $expected): void {
    $owner = User::factory()->create();
    // The set carries the locale under test: a set has one address, in its own language (O-309).
    $set = titledPublicSet($owner, 'English', 5, ['language' => $locale]);
    titledPublicSet($owner, 'English', 6);
    auth()->logout();

    expect(pageTitleOf($this->get('/'.$locale.'/games/'.$set->uuid)->assertOk()->getContent()))
        ->toBe('English — '.$expected.' | EduGames.uz');
})->with([
    ['uz', '5-sinf Arqon tortish, 10 savol'],
    ['en', 'Tug of War, Grade 5, 10 questions'],
    ['ru', 'Перетягивание каната, 5 класс, 10 вопросов'],
    ['de', 'Tauziehen, Klasse 5, 10 Fragen'],
    ['es', 'Tira y afloja, 5.º grado, 10 preguntas'],
]);

it('reads the duplicate titles once rather than on every page view', function (): void {
    $owner = User::factory()->create();
    $set = titledPublicSet($owner, 'Tarix', 5);
    titledPublicSet($owner, 'Tarix', 6);
    $ruSet = titledPublicSet($owner, 'Tarix', 7, ['language' => 'ru']);
    auth()->logout();

    $scans = 0;
    DB::listen(function ($query) use (&$scans): void {
        if (preg_match('/^select "title" from "content_sets"/', $query->sql) === 1) {
            $scans++;
        }
    });

    $this->get('/uz/games/'.$set->uuid)->assertOk();
    $this->get('/uz/games/'.$set->uuid)->assertOk();
    $this->get('/ru/games/'.$ruSet->uuid)->assertOk();

    expect($scans)->toBe(1);
});

it('drops the cached duplicate titles when a public set is created, deleted or restored', function (): void {
    $owner = User::factory()->create();
    $set = titledPublicSet($owner, 'Biologiya', 5);
    auth()->logout();
    $titleOf = fn (): string => pageTitleOf($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent());
    $plain = 'Biologiya - EduGames.uz';
    $disambiguated = 'Biologiya — 5-sinf Arqon tortish, 10 savol | EduGames.uz';

    expect($titleOf())->toBe($plain);

    $copy = $set->replicate()->forceFill([
        'uuid' => (string) Str::uuid(),
        'public_id' => (string) Str::ulid(),
    ]);
    $copy->save();
    expect($copy->wasRecentlyCreated)->toBeTrue()
        ->and($titleOf())->toBe($disambiguated);

    expect($copy->delete())->toBeTrue()
        ->and($titleOf())->toBe($plain);

    expect($copy->restore())->toBeTrue()
        ->and($titleOf())->toBe($disambiguated);
});
