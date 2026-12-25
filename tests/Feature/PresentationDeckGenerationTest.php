<?php

use App\Models\User;
use App\Services\Materials\SavedMaterialService;
use App\Services\Presentation\DeckProviderClient;
use App\Services\Presentation\PresentationDeckGenerator;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function presentationHeaders(array $overrides = []): array
{
    return array_filter([
        'User-Agent' => 'Pest Test Browser',
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
        'X-Requested-With' => 'XMLHttpRequest',
        'Origin' => config('app.url'),
        'Referer' => config('app.url').'/uz/dashboard',
        ...$overrides,
    ], fn (string $value): bool => $value !== '');
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function presentationUser(): User
{
    return User::factory()->create();
}

function presentationDeckBody(array $overrides = []): array
{
    return array_merge([
        'topic' => 'Fotosintez',
        'grade' => '7-sinf',
        'subject' => 'Biologiya',
        'level' => 'school',
        'lang' => 'uz',
        'theme' => 'chalkboard',
        'slide_count' => 8,
    ], $overrides);
}

function deckEngine(): void
{
    require_once app_path('Services/Presentation/DeckEngine.php');
}

it('refuses a deck request that does not carry the browser header', function () {
    $response = $this->actingAs(presentationUser())->postJson(
        '/api/v1/presentation/deck',
        presentationDeckBody(),
        presentationHeaders(['X-Requested-With' => ''])
    );

    expect($response->status())->toBe(403);
});

it('reaches the controller once the browser header is sent', function () {
    config(['edugames.openai.topic_key' => null]);

    $response = $this->actingAs(presentationUser())->postJson(
        '/api/v1/presentation/deck',
        presentationDeckBody(),
        presentationHeaders()
    );

    expect($response->status())->toBe(422)
        ->and($response->json('success'))->toBeFalse()
        ->and($response->json('message'))->toBe(__('materials.errors.ai_not_configured'))
        ->and(\App\Models\AiMaterialAttempt::query()->count())->toBe(0);
});

it('maps a deck validation failure to 422 rather than 500', function () {
    $response = $this->actingAs(presentationUser())->postJson(
        '/api/v1/presentation/deck',
        presentationDeckBody(['topic' => '<b></b>']),
        presentationHeaders()
    );

    expect($response->status())->toBe(422)
        ->and($response->json('success'))->toBeFalse()
        ->and($response->json('message'))->toBe(__('materials.errors.unexpected'))
        ->and($response->json('message'))->not->toContain('topic is required');
});

it('keeps an eight-slide deck when the summary has three points', function () {
    deckEngine();

    $slides = [
        ['layout' => 'title', 'title' => 'Fotosintez'],
        ['layout' => 'goals', 'title' => 'Maqsadlar', 'items' => ['Bir', 'Ikki', 'Uch']],
        ['layout' => 'definition', 'title' => 'Atama', 'term' => 'Fotosintez', 'definition' => 'Jarayon', 'examples' => ['Barg', 'Yoruglik']],
        ['layout' => 'bullets', 'title' => 'Faktlar', 'items' => ['A', 'B']],
        ['layout' => 'steps', 'title' => 'Bosqichlar', 'steps' => ['Bir', 'Ikki', 'Uch']],
        ['layout' => 'cards', 'title' => 'Kartalar', 'cards' => [
            ['heading' => 'Bir', 'text' => 'Matn'],
            ['heading' => 'Ikki', 'text' => 'Matn'],
            ['heading' => 'Uch', 'text' => 'Matn'],
        ]],
        ['layout' => 'summary', 'title' => 'Xulosa', 'points' => ['P1', 'P2', 'P3']],
        ['layout' => 'closing', 'title' => 'Yakun', 'homework' => ['Oqing']],
    ];
    $input = deck_normalize_request(['topic' => 'Fotosintez', 'slide_count' => 8]);
    $normalized = deck_normalize_slides(['slides' => $slides], $input);

    expect($normalized)->toHaveCount(8)
        ->and($normalized[6]['points'])->toBe(['P1', 'P2', 'P3'])
        ->and($normalized[7]['homework'])->toBe(['Oqing']);
});

it('adds a closing slide when the model stops one short of the requested count', function () {
    deckEngine();

    $slides = [
        ['layout' => 'title', 'title' => 'Fotosintez'],
        ['layout' => 'goals', 'title' => 'Maqsadlar', 'items' => ['Bir', 'Ikki', 'Uch']],
        ['layout' => 'definition', 'title' => 'Atama', 'term' => 'Fotosintez', 'definition' => 'Jarayon', 'examples' => ['Barg', 'Yoruglik']],
        ['layout' => 'bullets', 'title' => 'Faktlar', 'items' => ['A', 'B']],
        ['layout' => 'steps', 'title' => 'Bosqichlar', 'steps' => ['Bir', 'Ikki', 'Uch']],
        ['layout' => 'cards', 'title' => 'Kartalar', 'cards' => [
            ['heading' => 'Bir', 'text' => 'Matn'],
            ['heading' => 'Ikki', 'text' => 'Matn'],
            ['heading' => 'Uch', 'text' => 'Matn'],
        ]],
        ['layout' => 'quiz', 'title' => 'Test', 'questions' => [
            ['question' => 'Savol 1', 'options' => ['A', 'B', 'C', 'D'], 'answer' => 'A', 'explanation' => 'Sabab'],
            ['question' => 'Savol 2', 'options' => ['A', 'B', 'C', 'D'], 'answer' => 'B', 'explanation' => 'Sabab'],
            ['question' => 'Savol 3', 'options' => null, 'answer' => 'Ochiq', 'explanation' => 'Sabab'],
        ]],
    ];
    $input = deck_normalize_request(['topic' => 'Fotosintez', 'lang' => 'uz', 'slide_count' => 8]);
    $normalized = deck_normalize_slides(['slides' => $slides], $input);

    expect($normalized)->toHaveCount(8)
        ->and($normalized[0]['layout'])->toBe('title')
        ->and($normalized[7]['layout'])->toBe('closing')
        ->and($normalized[7]['homework'])->toHaveCount(2);
});

it('keeps a complete deck that is one slide shorter than requested', function () {
    deckEngine();

    $slides = [
        ['layout' => 'title', 'title' => 'Fotosintez'],
        ['layout' => 'goals', 'title' => 'Maqsadlar', 'items' => ['Bir', 'Ikki']],
        ['layout' => 'bullets', 'title' => 'Faktlar', 'items' => ['A', 'B', 'C']],
        ['layout' => 'steps', 'title' => 'Bosqichlar', 'steps' => ['Bir', 'Ikki', 'Uch']],
        ['layout' => 'fact', 'title' => 'Fakt', 'value' => '1', 'label' => 'Belgi', 'text' => 'Matn'],
        ['layout' => 'summary', 'title' => 'Xulosa', 'points' => ['P1', 'P2']],
        ['layout' => 'closing', 'title' => 'Yakun', 'homework' => ['Oqing']],
    ];
    $input = deck_normalize_request(['topic' => 'Fotosintez', 'slide_count' => 8]);
    $normalized = deck_normalize_slides(['slides' => $slides], $input);

    expect($normalized)->toHaveCount(7)
        ->and($normalized[0]['layout'])->toBe('title')
        ->and($normalized[6]['layout'])->toBe('closing');
});

it('delivers a deck whose script does not match the language and only notes it', function () {
    deckEngine();

    $input = deck_normalize_request(['topic' => 'Fotosintez', 'lang' => 'uz', 'brief' => '', 'slide_count' => 6]);
    $slides = [
        ['layout' => 'title', 'title' => 'Фотосинтез', 'subtitle' => 'Растения производят энергию'],
        ['layout' => 'goals', 'title' => 'Цели', 'items' => ['Один', 'Два', 'Три']],
        ['layout' => 'bullets', 'title' => 'Факты', 'items' => ['А', 'Б', 'В']],
        ['layout' => 'steps', 'title' => 'Этапы', 'steps' => ['Один', 'Два', 'Три']],
        ['layout' => 'summary', 'title' => 'Итог', 'points' => ['П1', 'П2']],
        ['layout' => 'closing', 'title' => 'Спасибо', 'subtitle' => 'Идея урока', 'homework' => ['Читать', 'Писать']],
    ];

    $normalized = deck_normalize_slides(['slides' => $slides], $input);
    $advisory = deck_script_advisory($normalized, $input);

    expect($normalized)->toHaveCount(6)
        ->and($advisory)->not->toBeNull()
        ->and($advisory['reason'])->toBe('script_mismatch')
        ->and($advisory['found'])->toBe('Cyrillic')
        ->and($advisory['expected'])->toBe(['Latin']);
});

it('says nothing about a Kazakh deck written in Cyrillic', function () {
    deckEngine();

    $input = deck_normalize_request(['topic' => 'Fotosintez', 'lang' => 'kk', 'brief' => '', 'slide_count' => 6]);
    $slides = [
        ['layout' => 'title', 'title' => 'Фотосинтез', 'subtitle' => 'Өсімдіктер энергия өндіреді'],
        ['layout' => 'goals', 'title' => 'Мақсаттар', 'items' => ['Бір', 'Екі', 'Үш']],
        ['layout' => 'bullets', 'title' => 'Деректер', 'items' => ['А', 'Б', 'В']],
        ['layout' => 'steps', 'title' => 'Кезеңдер', 'steps' => ['Бір', 'Екі', 'Үш']],
        ['layout' => 'summary', 'title' => 'Қорытынды', 'points' => ['П1', 'П2']],
        ['layout' => 'closing', 'title' => 'Рақмет', 'subtitle' => 'Сабақтың негізгі ойы', 'homework' => ['Оқу', 'Жазу']],
    ];

    $normalized = deck_normalize_slides(['slides' => $slides], $input);

    expect(deck_script_advisory($normalized, $input))->toBeNull()
        ->and($normalized)->toHaveCount(6);
});

it('notes a cut-off Uzbek word instead of throwing it away', function () {
    deckEngine();

    $input = deck_normalize_request(['topic' => 'Fotosintez', 'lang' => 'uz', 'brief' => '', 'slide_count' => 6]);
    $slides = [
        ['layout' => 'title', 'title' => 'Fotosintez', 'subtitle' => 'Olar energiya ishlab chiqarish jarayoni'],
        ['layout' => 'goals', 'title' => 'Maqsadlar', 'items' => ['Bir', 'Ikki', 'Uch']],
        ['layout' => 'bullets', 'title' => 'Faktlar', 'items' => ['A', 'B', 'C']],
        ['layout' => 'steps', 'title' => 'Bosqichlar', 'steps' => ['Bir', 'Ikki', 'Uch']],
        ['layout' => 'summary', 'title' => 'Xulosa', 'points' => ['P1', 'P2']],
        ['layout' => 'closing', 'title' => 'Rahmat', 'subtitle' => 'Darsning asosiy gʻoyasi', 'homework' => ['Oqing', 'Yozing']],
    ];

    $normalized = deck_normalize_slides(['slides' => $slides], $input);

    expect($normalized)->toHaveCount(6)
        ->and(deck_script_advisory($normalized, $input)['reason'])->toBe('cut_off_word');
});

it('names the dropped slide when the returned count is short', function () {
    deckEngine();

    $slides = [
        ['layout' => 'title', 'title' => 'Fotosintez'],
        ['layout' => 'summary', 'title' => 'Xulosa', 'points' => ['Bitta']],
        ['layout' => 'closing', 'title' => 'Yakun', 'homework' => ['Oqing', 'Yozing']],
    ];
    $input = deck_normalize_request(['topic' => 'Fotosintez', 'slide_count' => 6]);

    expect(fn () => deck_normalize_slides(['slides' => $slides], $input))
        ->toThrow(DeckValidationException::class, 'summary needs 2-6 points');
});

it('keeps four options when the model answers with an option letter', function () {
    deckEngine();

    $options = [
        'Yashil barglarda yorugʻlik energiyasi yutiladi',
        'Ildiz orqali suv soʻriladi',
        'Poya orqali modda tashiladi',
        'Gul changlanishni taʼminlaydi',
    ];

    [$answer, , $repaired] = deck_repair_quiz_answer('B', null, $options);

    expect($repaired)->toBe($options)
        ->and($answer)->toBe($options[1]);
});

it('still repairs an answer that repeats an option word for word', function () {
    deckEngine();

    $options = ['Birinchi', 'Ikkinchi', 'Uchinchi', 'Toʻrtinchi'];

    [$answer, , $repaired] = deck_repair_quiz_answer('ikkinchi', null, $options);

    expect($repaired)->toBe($options)->and($answer)->toBe('Ikkinchi');
});

it('drops the options when the answer matches nothing at all', function () {
    deckEngine();

    [$answer, , $repaired] = deck_repair_quiz_answer('Z', null, ['Bir', 'Ikki', 'Uch', 'Tort']);

    expect($repaired)->toBeNull()->and($answer)->toBe('Z');
});

it('never asks the model for more output tokens than it can return', function () {
    deckEngine();

    expect(deck_max_tokens(20))->toBe(16384)
        ->and(deck_max_tokens(15))->toBe(12750)
        ->and(deck_max_tokens(8))->toBe(6800);
});

function deckQuestion(array $options, string $answer): array
{
    return ['question' => 'Hujayra nima?', 'options' => $options, 'answer' => $answer, 'explanation' => 'Sabab'];
}

function deckPlainQuestion(): array
{
    return deckQuestion(['Osimlik', 'Hayvon', 'Bakteriya', 'Virus'], 'Osimlik');
}

function deckOpenQuestion(): array
{
    return ['question' => 'Hujayra nima?', 'options' => null, 'answer' => 'Tirik birlik', 'explanation' => 'Sabab'];
}

function deckRepairedQuiz(array $questions): array
{
    return deck_normalize_slide(['layout' => 'quiz', 'title' => 'Test', 'questions' => $questions], true)['questions'];
}

it('opens a question that offers all of them beside another answer', function (string $option) {
    deckEngine();

    $question = deckRepairedQuiz([
        deckQuestion(['Osimlik', 'Hayvon', 'Bakteriya', $option], 'B'),
        deckPlainQuestion(),
        deckPlainQuestion(),
    ])[0];

    expect($question['options'])->toBeNull()
        ->and($question['answer'])->toBe('Hayvon')
        ->and($question['explanation'])->toBe('Sabab');
})->with([
    "Barchasi to'g'ri",
    'Barchasi to‘g‘ri',
    'Barchasi to´g´ri',
    'Barcha javoblar to’g’ri.',
    'D) Yuqoridagilarning barchasi',
    '(D) Yuqoridagilarning barchasi toʻgʻri',
    '4) Barchasi',
    'D: Todas las anteriores son correctas',
    'Barcha javob to`g`ri',
    'Barcha javob toʼgʼri',
    'd. **All of the above**',
    'Г) ==Все вышеперечисленное==',
    'баары туура',
    'Alle oben genannten',
    'Todas las anteriores',
]);

it('sees an all of them phrase in a fifth option', function () {
    deckEngine();

    $question = deckRepairedQuiz([
        deckQuestion(['Osimlik', 'Hayvon', 'Bakteriya', 'Virus', 'All of the above'], 'Hayvon'),
        deckPlainQuestion(),
        deckPlainQuestion(),
    ])[0];

    expect($question['options'])->toBeNull()->and($question['answer'])->toBe('Hayvon');
});

it('skips a question answered by all of them when three others remain', function () {
    deckEngine();

    $flagged = deckQuestion(['Osimlik', 'Hayvon', 'Bakteriya', "Barchasi to'g'ri"], 'D');
    $questions = deckRepairedQuiz([$flagged, deckPlainQuestion(), deckPlainQuestion(), deckPlainQuestion()]);

    expect($questions)->toHaveCount(3)
        ->and(array_column($questions, 'answer'))->toBe(['Osimlik', 'Osimlik', 'Osimlik']);
});

it('keeps only the earliest all of them answers needed to reach three questions', function () {
    deckEngine();

    $first = deckQuestion(['Osimlik', 'Hayvon', 'Bakteriya', "Barchasi to'g'ri"], "Barchasi to'g'ri");
    $second = deckQuestion(['Osimlik', 'Hayvon', 'Bakteriya', "Hammasi to'g'ri"], "Hammasi to'g'ri");
    $questions = deckRepairedQuiz([$first, deckPlainQuestion(), $second, deckPlainQuestion()]);

    expect(array_column($questions, 'answer'))->toBe(["Barchasi to'g'ri", 'Osimlik', 'Osimlik'])
        ->and($questions[0]['options'])->toBe($first['options']);
});

it('keeps a quiz option that only mentions barchasi inside a longer sentence', function () {
    deckEngine();

    $option = "Barchasi to'g'ri yo'nalishda harakatlanadi";
    $question = deckRepairedQuiz([
        deckQuestion(['Osimlik', 'Hayvon', 'Bakteriya', $option], 'Osimlik'),
        deckPlainQuestion(),
        deckPlainQuestion(),
    ])[0];

    expect($question['options'][3])->toBe($option);
});

it('delivers a test deck with its quiz after one provider call', function (array $quiz, int $expected) {
    deckEngine();

    $slides = [
        ['layout' => 'title', 'title' => 'Hujayra'],
        ['layout' => 'goals', 'title' => 'Maqsadlar', 'items' => ['Bir', 'Ikki']],
        ['layout' => 'bullets', 'title' => 'Faktlar', 'items' => ['A', 'B']],
        ['layout' => 'steps', 'title' => 'Bosqichlar', 'steps' => ['Bir', 'Ikki', 'Uch']],
        ['layout' => 'bullets', 'title' => 'Yana', 'items' => ['A', 'B']],
        ['layout' => 'summary', 'title' => 'Xulosa', 'points' => ['P1', 'P2']],
        ['layout' => 'quiz', 'title' => 'Test', 'questions' => $quiz],
        ['layout' => 'closing', 'title' => 'Yakun', 'homework' => ['Oqing', 'Yozing']],
    ];
    $this->mock(DeckProviderClient::class, function ($mock) use ($slides) {
        $mock->shouldReceive('calls')->andReturn(0, 1);
        $mock->shouldReceive('call')->once()->andReturn(['slides' => $slides]);
    });

    $envelope = app(PresentationDeckGenerator::class)->generate(
        deck_normalize_request(['topic' => 'Hujayra', 'slide_count' => 8, 'brief' => 'test']),
        microtime(true),
    );

    expect($envelope['deck']['slides'])->toHaveCount(8)
        ->and($envelope['deck']['slides'][6]['layout'])->toBe('quiz')
        ->and($envelope['deck']['slides'][6]['questions'])->toHaveCount($expected);
})->with(function () {
    $options = ['Osimlik', 'Hayvon', 'Bakteriya', "Barchasi to'g'ri"];

    return [
        'four questions, all of them is the answer' => [[
            deckQuestion($options, 'D'), deckPlainQuestion(), deckPlainQuestion(), deckOpenQuestion(),
        ], 3],
        'three questions, all of them is the answer' => [[
            deckQuestion($options, 'D'), deckPlainQuestion(), deckOpenQuestion(),
        ], 3],
        'four questions, all of them is a distractor' => [[
            deckQuestion($options, 'A'), deckPlainQuestion(), deckPlainQuestion(), deckPlainQuestion(),
        ], 4],
        'three questions, all of them is a distractor' => [[
            deckQuestion($options, 'A'), deckPlainQuestion(), deckPlainQuestion(),
        ], 3],
        'the only open question is answered by all of them' => [[
            ['question' => 'Qaysi?', 'options' => null, 'answer' => 'All of the above', 'explanation' => 'Sabab'],
            deckPlainQuestion(), deckPlainQuestion(), deckPlainQuestion(),
        ], 4],
        'the skipped open question comes back ahead of a sixth and a seventh' => [[
            ['question' => 'Qaysi?', 'options' => null, 'answer' => 'All of the above', 'explanation' => 'Sabab'],
            deckPlainQuestion(), deckPlainQuestion(), deckPlainQuestion(), deckPlainQuestion(), deckPlainQuestion(),
            deckOpenQuestion(),
        ], 5],
    ];
});

it('keeps the quiz of a saved deck that a teacher saves again', function () {
    deckEngine();

    $input = deck_normalize_request(['topic' => 'Hujayra', 'slide_count' => 6]);
    $flagged = deckQuestion(['Osimlik', 'Hayvon', 'Bakteriya', "Barchasi to'g'ri"], 'Osimlik');
    $answeredByAll = deckQuestion(['Osimlik', 'Hayvon', 'Bakteriya', "Barchasi to'g'ri"], "Barchasi to'g'ri");
    $slides = deck_normalize_slides(['slides' => [
        ['layout' => 'title', 'title' => 'Hujayra'],
        ['layout' => 'goals', 'title' => 'Maqsadlar', 'items' => ['Bir', 'Ikki']],
        ['layout' => 'bullets', 'title' => 'Faktlar', 'items' => ['A', 'B']],
        ['layout' => 'steps', 'title' => 'Bosqichlar', 'steps' => ['Bir', 'Ikki', 'Uch']],
        ['layout' => 'quiz', 'title' => 'Test', 'questions' => [
            deckPlainQuestion(), deckPlainQuestion(), $flagged, $answeredByAll,
        ]],
        ['layout' => 'closing', 'title' => 'Yakun', 'homework' => ['Oqing', 'Yozing']],
    ]], $input);
    $envelope = deck_build_envelope($input, $slides, microtime(true));

    $saved = app(SavedMaterialService::class)->save(
        presentationUser(),
        'presentation',
        'Hujayra',
        ['version' => 1, 'data' => $envelope],
    );

    expect(data_get($saved->payload, 'data.deck.slides'))->toHaveCount(6)
        ->and(data_get($saved->payload, 'data.deck.slides.4.layout'))->toBe('quiz')
        ->and(data_get($saved->payload, 'data.deck.slides.4.questions'))->toHaveCount(4)
        ->and(data_get($saved->payload, 'data.deck.slides.4.questions.2.options'))->toBe($flagged['options'])
        ->and(data_get($saved->payload, 'data.deck.slides.4.questions.3.answer'))->toBe($answeredByAll['answer']);
});
