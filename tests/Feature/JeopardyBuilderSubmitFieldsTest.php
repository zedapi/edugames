<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use App\Support\ContentLanguages;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
});

dataset('jeopardy builder pages', [
    'create' => [fn (User $owner): string => '/uz/games/create?game=jeopardy'],
    'edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, GameContentService::GAME_JEOPARDY)->uuid.'/edit'],
]);

it('renders every field the builder reads before it enables saving', function (Closure $url): void {
    $owner = User::factory()->create();
    $html = $this->actingAs($owner)->get($url($owner))->assertOk()->getContent();

    foreach (['jeopardyBuilderForm', 'jeopardyBuilderSubmitBtn', 'jeopardyTitle', 'jeopardySubjectSelect', 'jeopardyGradeSelect', 'jeopardyGradeFields'] as $id) {
        expect($html)->toContain('id="'.$id.'"');
    }

    expect($html)->toMatch('/<input[^>]*id="jeopardyLanguage"[^>]*name="language"/')
        ->and($html)->toContain('name="visibility"');
})->with('jeopardy builder pages');

it('server-renders the saved content-set language on the hidden input the builder reads at boot', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_JEOPARDY, ['language' => 'ru']);

    $edit = $this->actingAs($owner)->get('/uz/games/'.$set->uuid.'/edit')->assertOk()->getContent();
    $create = $this->actingAs($owner)->get('/uz/games/create?game=jeopardy')->assertOk()->getContent();

    expect($edit)->toMatch('/<input[^>]*id="jeopardyLanguage"[^>]*\svalue="ru"[^>]*:value="language"/')
        ->and($create)->toMatch('/<input[^>]*id="jeopardyLanguage"[^>]*\svalue="uz"[^>]*:value="language"/');
});

it('raises change on the language input only from a user pick, never from a draft restore', function (Closure $url): void {
    $owner = User::factory()->create();
    $html = $this->actingAs($owner)->get($url($owner))->assertOk()->getContent();
    $quickCodes = ContentLanguages::quickCodes();

    expect($html)->toMatch("/chooseLanguage\(code\) \{\s*if \(this\.language === code\) \{\s*return;\s*\}\s*this\.language = code;\s*this\.\\\$nextTick\(\(\) => this\.\\\$refs\.languageInput\.dispatchEvent\(new Event\('change', \{ bubbles: true \}\)\)\);/")
        ->and($html)->not->toContain("\$watch('language'")
        ->and($html)->toContain('x-on:jeopardy-language-restore="language = $event.detail"')
        ->and($html)->toContain('chooseLanguage(option.code);')
        ->and(substr_count($html, '@click="chooseLanguage('))->toBe(count($quickCodes));

    foreach ($quickCodes as $code) {
        expect($html)->toContain('@click="chooseLanguage(\''.$code.'\')"');
    }
})->with('jeopardy builder pages');

it('exposes the language pills as a labelled group of toggle buttons', function (Closure $url): void {
    $owner = User::factory()->create();
    $html = $this->actingAs($owner)->get($url($owner))->assertOk()->getContent();

    expect($html)->toMatch('/<span id="jeopardyLanguageLabel">/')
        ->and($html)->toContain('role="group" aria-labelledby="jeopardyLanguageLabel"')
        ->and($html)->toMatch('/<span id="jeopardyLanguageLabel">[^<]*<span class="text-error-500" aria-hidden="true">\*<\/span><\/span>/');

    foreach (ContentLanguages::quickCodes() as $code) {
        expect($html)->toContain('@click="chooseLanguage(\''.$code.'\')" :aria-pressed="language === \''.$code.'\' ? \'true\' : \'false\'"');
    }
})->with('jeopardy builder pages');

it('reopens a set saved with the "other" subject with that subject still selected', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_JEOPARDY, ['subject_id' => 'other']);

    expect($set->subject_id)->toBeNull()
        ->and(data_get($set->config, 'subject_fallback'))->toBe('other');

    $html = $this->actingAs($owner)->get('/uz/games/'.$set->uuid.'/edit')->assertOk()->getContent();

    expect($html)->toContain('<option value="other" selected>')
        ->and($html)->toContain(str_replace('"', '\\u0022', 'selectedSubjectId":"other"'));
});
