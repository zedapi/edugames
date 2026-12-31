<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    $this->owner = User::factory()->create();
});

function readableWheelSet(User $owner, array $prompts, array $overrides = []): ContentSet
{
    $set = GameSetFactory::create($owner, GameContentService::GAME_BARABAN, $overrides);

    foreach ($set->items()->orderBy('sort_order')->get() as $index => $item) {
        array_key_exists($index, $prompts)
            ? $item->forceFill(['prompt' => $prompts[$index]])->save()
            : $item->delete();
    }

    return $set->fresh();
}

function readableWheelPrompts(int $count): array
{
    return array_map(fn (int $i): string => sprintf('QA-PROMPT-%02d', $i), range(1, $count));
}

function readableWheelPage(string $html): DOMXPath
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8">'.$html);
    libxml_clear_errors();

    return new DOMXPath($document);
}

function readableWheelTexts(DOMXPath $page, string $query): array
{
    return array_map(
        fn (DOMNode $node): string => trim($node->textContent),
        iterator_to_array($page->query('//details[@id="barabanAbout"]'.$query)),
    );
}

it('prints the title, the playable count and the first five prompts, and no answer', function (): void {
    $set = readableWheelSet($this->owner, readableWheelPrompts(7));

    $html = (string) $this->get('/uz/games/baraban/'.$set->uuid)->assertOk()->getContent();
    $page = readableWheelPage($html);

    expect(readableWheelTexts($page, '//h2'))->toBe([$set->title])
        ->and(readableWheelTexts($page, '//p'))->toContain(trans_choice('games.questions_count', 7, [], 'uz'))
        ->and(readableWheelTexts($page, '//h3'))->toBe([__('games.demo_about.samples', [], 'uz')])
        ->and(readableWheelTexts($page, '//ol/li'))->toBe(readableWheelPrompts(5))
        ->and($page->query('//details[@id="barabanAbout"][@open]')->length)->toBe(1)
        ->and($page->query('//details[@id="barabanAbout"]//ol[@lang="uz"]')->length)->toBe(1)
        ->and(implode(' ', readableWheelTexts($page, '')))->not->toContain('QA-PROMPT-06')
        ->and($html)->not->toContain('QA-CORRECT-')
        ->not->toContain('QA-WRONG-')
        ->not->toContain('grade_token')
        ->not->toContain('answer_salt');
});

it('escapes a prompt and skips an empty one', function (): void {
    $set = readableWheelSet($this->owner, ['<img src=x onerror=alert(1)> & "2"', '   ', ...array_slice(readableWheelPrompts(7), 1)]);

    $html = (string) $this->get('/uz/games/baraban/'.$set->uuid)->assertOk()->getContent();
    $page = readableWheelPage($html);

    expect($html)->toContain('<li>&lt;img src=x onerror=alert(1)&gt; &amp; &quot;2&quot;</li>')
        ->and($page->query('//details[@id="barabanAbout"]//img')->length)->toBe(0)
        ->and(readableWheelTexts($page, '//ol/li'))->toBe([
            '<img src=x onerror=alert(1)> & "2"',
            'QA-PROMPT-02',
            'QA-PROMPT-03',
            'QA-PROMPT-04',
            'QA-PROMPT-05',
        ]);
});

it('leaves the page visible until a script in the head hides it', function (): void {
    $set = readableWheelSet($this->owner, readableWheelPrompts(3));

    $html = (string) $this->get('/uz/games/baraban/'.$set->uuid)->assertOk()->getContent();

    preg_match('/<html\b[^>]*>/', $html, $root);

    expect($root[0])->not->toContain('baraban-loading')
        ->and(strpos($html, "classList.add('baraban-loading')"))->toBeInt()
        ->toBeLessThan(strpos($html, 'rel="stylesheet"'));
});

it('links the set only in its own language and changes the language with buttons', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_BARABAN, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);
    Auth::logout();

    $html = (string) $this->get('/uz/games/baraban/'.$set->uuid)->assertOk()->getContent();
    $page = readableWheelPage($html);

    expect($page->query('//details[@id="barabanAbout"]//a[contains(@href, "/uz/games/'.$set->uuid.'")]')->length)->toBe(1)
        ->and($html)->not->toMatch('~href="[^"]*/(ru|en|de|es)/games/(baraban/)?'.$set->uuid.'~')
        ->and($page->query('//*[@id="languageMenu"]//a')->length)->toBe(0)
        ->and($page->query('//*[@id="languageMenu"]/button[@type="button"][@role="menuitem"][@data-locale]')->length)->toBe(5)
        ->and($page->query('//*[@id="languageMenu"]/button[@aria-current="true"][@data-locale="uz"]')->length)->toBe(1)
        ->and($html)->toContain('localeUrl: "/api/v1/locale"');

    $signedIn = (string) $this->actingAs($this->owner)->get('/uz/games/baraban/'.$set->uuid)->assertOk()->getContent();

    expect($signedIn)->toContain('localeUrl: "/api/v1/me/locale"');
});

it('shows the count and no list for a set of pictures without captions', function (): void {
    $picture = fn (string $name): string => (string) $this->actingAs($this->owner)->post('/uz/games/questions/image/upload', [
        'image' => UploadedFile::fake()->image($name, 500, 500),
    ])->assertOk()->json('data.media_uuid');

    $set = GameSetFactory::create($this->owner, GameContentService::GAME_GROUPING, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'questions' => array_map(fn (int $i): array => [
            'group_key' => $i <= 5 ? 'domestic' : 'wild',
            'type' => 'image',
            'temp_image_uuid' => $picture('card-'.$i.'.png'),
        ], range(1, 10)),
    ]);

    $html = (string) $this->actingAs($this->owner)->get('/uz/games/baraban/'.$set->uuid)->assertOk()->getContent();
    $page = readableWheelPage($html);

    expect(readableWheelTexts($page, '//p'))->toContain(trans_choice('games.questions_count', 10, [], 'uz'))
        ->and(readableWheelTexts($page, '//h3'))->toBe([])
        ->and($page->query('//details[@id="barabanAbout"]//ol')->length)->toBe(0);
});

it('leaves out the count and the list when nothing can be played', function (): void {
    $set = readableWheelSet($this->owner, readableWheelPrompts(3));
    $set->items()->delete();

    $html = (string) $this->actingAs($this->owner)->get('/uz/games/baraban/'.$set->uuid)->assertOk()->getContent();
    $page = readableWheelPage($html);

    expect($page->query('//details[@id="barabanAbout"]//p')->length)->toBe(1)
        ->and(readableWheelTexts($page, '//h3'))->toBe([])
        ->and($page->query('//details[@id="barabanAbout"]//ol')->length)->toBe(0)
        ->and($page->query('//details[@id="barabanAbout"]//a')->length)->toBe(1);
});

it('names the link after the set page and the button after what the panel holds', function (): void {
    $set = readableWheelSet($this->owner, readableWheelPrompts(3));

    $page = readableWheelPage((string) $this->actingAs($this->owner)->get('/uz/games/baraban/'.$set->uuid)->assertOk()->getContent());

    expect(readableWheelTexts($page, '//a'))->toBe([__('game_shell.to_set', [], 'uz')])
        ->and(readableWheelTexts($page, '/summary/@aria-label'))->toBe([__('games.demo_about.samples', [], 'uz')])
        ->and(readableWheelTexts($page, '/summary/@title'))->toBe([__('games.demo_about.samples', [], 'uz')])
        ->and($page->query('//details[@id="barabanAbout"]/summary[@lang]')->length)->toBe(0);
});

it('names the button after the set when it has no sample to show', function (): void {
    $set = readableWheelSet($this->owner, ['', '', '']);

    $page = readableWheelPage((string) $this->actingAs($this->owner)->get('/uz/games/baraban/'.$set->uuid)->assertOk()->getContent());

    expect(readableWheelTexts($page, '/summary/@aria-label'))->toBe([$set->title])
        ->and(readableWheelTexts($page, '/summary/@title'))->toBe([$set->title])
        ->and(readableWheelTexts($page, '/summary/@lang'))->toBe(['uz']);
});

it('marks the description with the language of the set only when the author wrote it', function (): void {
    $set = readableWheelSet($this->owner, readableWheelPrompts(3));
    $described = fn (): DOMElement => readableWheelPage((string) $this->actingAs($this->owner)->get('/uz/games/baraban/'.$set->uuid)->assertOk()->getContent())
        ->query('//details[@id="barabanAbout"]//p')->item(0);

    expect($described()->textContent)->toBe($set->description)
        ->and($described()->getAttribute('lang'))->toBe('uz');

    $set->forceFill(['description' => null])->save();

    expect($described()->textContent)->not->toBe('')
        ->and($described()->hasAttribute('lang'))->toBeFalse();
});
