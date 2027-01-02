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
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

function optionOrderSet(?User $owner = null): ContentSet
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
function optionOrderItem(ContentSet $set, array $texts, int $correct = 0): ContentItem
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
function optionOrderShown(ContentItem $item): array
{
    return array_column(app(GameContentService::class)->setPageOptions($item), 'text');
}

/**
 * @return list<list<array{text: string, marked: bool, html: string}>>
 */
function optionOrderPage(string $html): array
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

function optionOrderTexts(string $html): array
{
    return array_map(fn (array $options): array => array_column($options, 'text'), optionOrderPage($html));
}

it('does not leave every key in one position on the set page', function (): void {
    $set = optionOrderSet();

    $positions = [];

    foreach (optionOrderTexts($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent()) as $texts) {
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
    $set = optionOrderSet($owner);
    $url = '/uz/games/'.$set->uuid;

    auth()->logout();
    $guest = optionOrderTexts($this->get($url)->assertOk()->getContent());

    expect($guest)->toHaveCount(10)
        ->and(optionOrderTexts($this->get($url)->assertOk()->getContent()))->toBe($guest);

    $item = $set->items->sortBy('sort_order')->first();

    foreach (['uz', 'ru'] as $locale) {
        app()->setLocale($locale);

        expect(optionOrderShown($item))->toBe($guest[0]);
    }

    app()->setLocale('uz');

    foreach ([User::factory()->create(), $owner, $administrator] as $viewer) {
        expect(optionOrderTexts($this->actingAs($viewer)->get($url)->assertOk()->getContent()))->toBe($guest);
    }
});

it('keeps the order when the set is saved again without changes', function (): void {
    $owner = User::factory()->create();
    $set = optionOrderSet($owner);
    $before = optionOrderTexts($this->actingAs($owner)->get('/uz/games/'.$set->uuid)->assertOk()->getContent());
    $oldOptionIds = ContentItemOption::query()->orderBy('id')->pluck('id')->all();

    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR, ['visibility' => GameContentService::VISIBILITY_PUBLIC]);

    foreach ($set->items->sortBy('sort_order')->values() as $index => $item) {
        $payload['questions'][$index]['id'] = $item->getKey();
    }

    $this->actingAs($owner)->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))->assertRedirect()->assertSessionMissing('error');

    expect(ContentItemOption::query()->orderBy('id')->pluck('id')->all())->not->toBe($oldOptionIds)
        ->and(optionOrderTexts($this->actingAs($owner)->get('/uz/games/'.$set->uuid)->assertOk()->getContent()))->toBe($before);
});

it('gives the same order when the rows arrive in reverse, without a query', function (): void {
    $item = optionOrderItem(optionOrderSet(), ['bir', 'ikki', 'uch', "to'rt"]);
    $expected = optionOrderShown($item);
    $item->setRelation('options', $item->options->reverse()->values());

    DB::flushQueryLog();
    DB::enableQueryLog();
    $actual = optionOrderShown($item);

    expect($actual)->toBe($expected)
        ->and(DB::getQueryLog())->toBe([]);
});

it('shows one letter per option when the author typed them', function (array $stored, array $shown): void {
    $item = optionOrderItem(optionOrderSet(), $stored);

    expect(optionOrderShown($item))->toEqualCanonicalizing($shown)
        ->and($item->options->sortBy('sort_order')->pluck('text')->all())->toBe($stored);
})->with([
    'lower case' => [['a) Metafora', 'c) Metonimiya', 'b) Epitet'], ['Metafora', 'Metonimiya', 'Epitet']],
    'latin' => [['A) Metafora', 'B) Epitet', 'C) Metonimiya'], ['Metafora', 'Epitet', 'Metonimiya']],
    'cyrillic in another order' => [['Б. Эпитет', 'А. Метафора'], ['Эпитет', 'Метафора']],
    'not the first letters' => [['A. Qodiriy', 'E. Vohidov'], ['A. Qodiriy', 'E. Vohidov']],
    'not every option' => [['A.Oripov, M.Abdulhakim', 'Zulfiya'], ['A.Oripov, M.Abdulhakim', 'Zulfiya']],
]);

it('leaves a question that refers to letters as stored', function (string $reference): void {
    $stored = ['A) Birinchi', 'B) Ikkinchi', 'C) Uchinchi', 'D) '.$reference];
    $item = optionOrderItem(optionOrderSet(), $stored);

    expect(optionOrderShown($item))->toBe($stored);
})->with(['A va B javoblar to\'g\'ri', 'Both B and C', 'B javob to\'g\'ri']);

it('puts the options that say above after the others in their old order', function (): void {
    $item = optionOrderItem(optionOrderSet(), ['None of the above', 'bir', 'All of the above', 'ikki', 'uch']);

    expect(array_slice(optionOrderShown($item), -2))->toBe(['None of the above', 'All of the above']);
});

it('keeps the order of a true or false question', function (): void {
    $item = optionOrderItem(optionOrderSet(), ['bir', 'ikki', 'uch', "to'rt", 'besh', 'olti']);

    expect(optionOrderShown($item))->not->toBe(['bir', 'ikki', 'uch', "to'rt", 'besh', 'olti']);

    $item->forceFill(['type' => 'true_false']);

    expect(optionOrderShown($item))->toBe(['bir', 'ikki', 'uch', "to'rt", 'besh', 'olti']);
});

it('moves each picture and mark with its option and hides the mark from a guest', function (): void {
    $owner = User::factory()->create();
    $set = optionOrderSet($owner);
    $item = optionOrderItem($set, ['bir', 'ikki', 'uch', "to'rt"], 1);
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
    $guest = optionOrderPage($guestHtml)[0];
    $mine = optionOrderPage($this->actingAs($owner)->get($url)->assertOk()->getContent())[0];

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

it('leaves options that still carry a bracketed letter as stored', function (array $stored): void {
    $item = optionOrderItem(optionOrderSet(), $stored);

    expect(optionOrderShown($item))->toBe($stored);
})->with([
    'the kazakh example' => [['А) 14 жас', 'Б) 18 жас', 'Ә) 16 жас']],
    'six letters outside the alphabet run' => [['А) 14', 'Б) 18', 'Ә) 16', 'Ж) 20', 'К) 22', 'Л) 24']],
    'two of six' => [['P) bir', 'ikki', 'Q) uch', "to'rt", 'besh', 'olti']],
]);

it('still shuffles names that start with initials', function (): void {
    $stored = ['A. Qodiriy', 'E. Vohidov', 'O. Yoqubov', 'G. Gulom', 'H. Olimjon', 'M. Yusuf'];
    $shown = optionOrderShown(optionOrderItem(optionOrderSet(), $stored));

    expect($shown)->toEqualCanonicalizing($stored)->not->toBe($stored);
});

it('puts bare letters in alphabetical order', function (array $stored, array $shown): void {
    expect(optionOrderShown(optionOrderItem(optionOrderSet(), $stored)))->toBe($shown);
})->with([
    'latin, either case' => [['D', 'b)', 'F', 'A.', 'e', 'c'], ['A.', 'b)', 'c', 'D', 'e', 'F']],
    'cyrillic' => [['Д', 'б', 'Е', 'А)', 'Г.', 'В'], ['А)', 'б', 'В', 'Г.', 'Д', 'Е']],
]);

it('leaves a question whose option lists other letters as stored', function (string $reference): void {
    $stored = ['Birinchi', 'Ikkinchi', 'Uchinchi', "To'rtinchi", 'Beshinchi', $reference];

    expect(optionOrderShown(optionOrderItem(optionOrderSet(), $stored)))->toBe($stored);
})->with([
    'A and B are correct',
    'A, B, and C are correct',
    'Both A and B are correct',
    "A, B va C javoblar to'g'ri",
    'А и Б',
    'А и В верны',
    'A und B',
    'A y B',
    'B) A va C',
    '1-2-variantlar toʻgʻri',
]);

it('shuffles a question whose option only resembles a list of letters', function (string $option): void {
    $stored = ['Birinchi', 'Ikkinchi', 'Uchinchi', "To'rtinchi", 'Beshinchi', $option];
    $shown = optionOrderShown(optionOrderItem(optionOrderSet(), $stored));

    expect($shown)->toEqualCanonicalizing($stored)->not->toBe($stored);
})->with(['eye', 'S = a/2', 'A person who applies', 'a > b', 'P, T, K, S', 'Thomas Edison and Nikola Tesla']);

it('puts every wording of the options above after the others', function (string $option): void {
    $stored = [$option, 'bir', 'ikki', 'uch', "to'rt"];

    expect(array_slice(optionOrderShown(optionOrderItem(optionOrderSet(), $stored)), -1))->toBe([$option]);
})->with([
    'Юқоридагиларнинг барчаси',
    'Все вышеуказанное',
    'Alle obengenannten',
    'Alle oben genannten',
    'Todas las anteriores',
    'Barcha javoblar to\'g\'ri',
    'Hamma javob to\'g\'ri',
    'Barchasi to\'g\'ri',
    'Hammasi to\'g\'ri',
    'Все ответы верны',
    'Все варианты',
    'Все верно',
    'Все правильно',
    'All of these',
    'None of them',
    'All of those',
    'None of this',
]);
