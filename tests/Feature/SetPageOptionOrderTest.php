<?php

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

function orderSet(?User $owner = null): ContentSet
{
    return GameSetFactory::create(
        $owner ?? User::factory()->create(),
        GameContentService::GAME_TUG_OF_WAR,
        ['visibility' => GameContentService::VISIBILITY_PUBLIC],
    );
}

/**
 * @param  list<string>  $texts
 */
function orderItem(ContentSet $set, array $texts, int $correct = 0): ContentItem
{
    $item = $set->items->sortBy('sort_order')->first();
    $item->options()->delete();

    foreach ($texts as $index => $text) {
        ContentItemOption::query()->create([
            'item_id' => $item->getKey(),
            'text' => $text,
            'is_correct' => $index === $correct,
            'sort_order' => $index,
        ]);
    }

    return $item->fresh('options');
}

/**
 * @return list<string>
 */
function orderShown(ContentItem $item): array
{
    return array_column(app(GameContentService::class)->setPageOptions($item), 'text');
}

/**
 * @return list<list<array{text: string, marked: bool, html: string}>>
 */
function orderPage(string $html): array
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    $xpath = new DOMXPath($document);
    $questions = [];

    foreach ($xpath->query('//div[contains(@class, "dashboard-surface-body")]/ul[@role="list"]/li') as $question) {
        $options = [];

        foreach ($xpath->query('.//ul[@role="list"]/li', $question) as $option) {
            $label = $xpath->query('.//span[@data-quiz-rich-text]', $option)->item(0);
            $options[] = [
                'text' => trim((string) $label?->textContent),
                'marked' => $xpath->query('.//span[contains(@class, "sr-only")]', $option)->length > 0,
                'html' => (string) $document->saveHTML($option),
            ];
        }

        $questions[] = $options;
    }

    return $questions;
}

function orderTexts(string $html): array
{
    return array_map(fn (array $options): array => array_column($options, 'text'), orderPage($html));
}

it('does not leave every key in one position on the set page', function (): void {
    $set = orderSet();

    $positions = [];

    foreach (orderTexts($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent()) as $texts) {
        $positions[] = array_key_first(array_filter($texts, fn (string $text): bool => str_starts_with($text, 'QA-CORRECT-')));
    }

    expect($positions)->toHaveCount(10)
        ->and(count(array_unique($positions)))->toBeGreaterThanOrEqual(2);
});

it('shows the same order to every viewer, on every load and in every language', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $owner = User::factory()->create();
    $administrator = User::factory()->create();
    $administrator->assignRole(config('admin.roles.superadmin'));
    $set = orderSet($owner);
    $url = '/uz/games/'.$set->uuid;

    auth()->logout();
    $guest = orderTexts($this->get($url)->assertOk()->getContent());

    expect($guest)->toHaveCount(10)
        ->and(orderTexts($this->get($url)->assertOk()->getContent()))->toBe($guest);

    $item = $set->items->sortBy('sort_order')->first();

    foreach (['uz', 'ru'] as $locale) {
        app()->setLocale($locale);

        expect(orderShown($item))->toBe($guest[0]);
    }

    app()->setLocale('uz');

    foreach ([User::factory()->create(), $owner, $administrator] as $viewer) {
        expect(orderTexts($this->actingAs($viewer)->get($url)->assertOk()->getContent()))->toBe($guest);
    }
});

it('keeps the order when the set is saved again without changes', function (): void {
    $owner = User::factory()->create();
    $set = orderSet($owner);
    $before = orderTexts($this->actingAs($owner)->get('/uz/games/'.$set->uuid)->assertOk()->getContent());
    $oldOptionIds = ContentItemOption::query()->orderBy('id')->pluck('id')->all();

    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR, ['visibility' => GameContentService::VISIBILITY_PUBLIC]);

    foreach ($set->items->sortBy('sort_order')->values() as $index => $item) {
        $payload['questions'][$index]['id'] = $item->getKey();
    }

    $this->actingAs($owner)->put('/uz/games/'.$set->uuid, $payload)->assertRedirect()->assertSessionMissing('error');

    expect(ContentItemOption::query()->orderBy('id')->pluck('id')->all())->not->toBe($oldOptionIds)
        ->and(orderTexts($this->actingAs($owner)->get('/uz/games/'.$set->uuid)->assertOk()->getContent()))->toBe($before);
});

it('gives the same order when the rows arrive in reverse, without a query', function (): void {
    $item = orderItem(orderSet(), ['bir', 'ikki', 'uch', "to'rt"]);
    $expected = orderShown($item);
    $item->setRelation('options', $item->options->reverse()->values());

    DB::flushQueryLog();
    DB::enableQueryLog();
    $actual = orderShown($item);

    expect($actual)->toBe($expected)
        ->and(DB::getQueryLog())->toBe([]);
});

it('shows one letter per option when the author typed them', function (array $stored, array $shown): void {
    $item = orderItem(orderSet(), $stored);

    expect(orderShown($item))->toEqualCanonicalizing($shown)
        ->and($item->options->sortBy('sort_order')->pluck('text')->all())->toBe($stored);
})->with([
    'latin' => [['A) Metafora', 'B) Epitet', 'C) Metonimiya'], ['Metafora', 'Epitet', 'Metonimiya']],
    'cyrillic in another order' => [['Б. Эпитет', 'А. Метафора'], ['Эпитет', 'Метафора']],
    'not the first letters' => [['A. Qodiriy', 'E. Vohidov'], ['A. Qodiriy', 'E. Vohidov']],
    'not every option' => [['A.Oripov, M.Abdulhakim', 'Zulfiya'], ['A.Oripov, M.Abdulhakim', 'Zulfiya']],
]);

it('leaves a question that refers to letters as stored', function (string $reference): void {
    $stored = ['A) Birinchi', 'B) Ikkinchi', 'C) Uchinchi', 'D) '.$reference];
    $item = orderItem(orderSet(), $stored);

    expect(orderShown($item))->toBe($stored);
})->with(['A va B javoblar to\'g\'ri', 'Both B and C', 'B javob to\'g\'ri']);

it('puts the options that say above after the others in their old order', function (): void {
    $item = orderItem(orderSet(), ['None of the above', 'bir', 'All of the above', 'ikki', 'uch']);

    expect(array_slice(orderShown($item), -2))->toBe(['None of the above', 'All of the above']);
});

it('keeps the order of a true or false question', function (): void {
    $item = orderItem(orderSet(), ['bir', 'ikki', 'uch', "to'rt", 'besh', 'olti']);

    expect(orderShown($item))->not->toBe(['bir', 'ikki', 'uch', "to'rt", 'besh', 'olti']);

    $item->forceFill(['type' => 'true_false']);

    expect(orderShown($item))->toBe(['bir', 'ikki', 'uch', "to'rt", 'besh', 'olti']);
});

it('moves each picture and mark with its option and hides the mark from a guest', function (): void {
    $owner = User::factory()->create();
    $set = orderSet($owner);
    $item = orderItem($set, ['bir', 'ikki', 'uch', "to'rt"], 1);
    $uuids = [];

    foreach ($item->options as $option) {
        $uuid = (string) Str::uuid();
        $path = 'content/questions/'.$uuid.'.webp';
        Storage::disk('local')->put($path, 'bytes');
        $asset = MediaAsset::query()->create([
            'uuid' => $uuid,
            'user_id' => $owner->getKey(),
            'disk' => 'local',
            'path' => $path,
            'original_name' => 'rasm-'.$option->text.'.webp',
            'mime_type' => 'image/webp',
            'size_bytes' => 5,
            'kind' => GameContentService::QUESTION_IMAGE_KIND,
        ]);
        $option->forceFill(['media_id' => $asset->getKey()])->save();
        $uuids[$option->text] = $uuid;
    }

    $url = '/uz/games/'.$set->uuid;
    auth()->logout();
    $guestHtml = $this->get($url)->assertOk()->getContent();
    $guest = orderPage($guestHtml)[0];
    $mine = orderPage($this->actingAs($owner)->get($url)->assertOk()->getContent())[0];

    foreach ($mine as $option) {
        expect($option['html'])->toContain($uuids[$option['text']]);
    }

    expect(array_column($mine, 'text'))->toBe(array_column($guest, 'text'))
        ->and(array_column(array_filter($mine, fn (array $option): bool => $option['marked']), 'text'))->toBe(['ikki'])
        ->and(array_filter($guest, fn (array $option): bool => $option['marked']))->toBe([])
        ->and(implode('', array_column($guest, 'html')))->not->toContain('showAnswers');

    preg_match_all('/<script type="application\/ld\+json"[^>]*>(.*?)<\/script>/s', $guestHtml, $matches);

    expect($matches[1])->not->toBeEmpty()
        ->and(implode('', $matches[1]))->not->toContain('ikki')->not->toContain('correct');
});
