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

function deckQuizSlide(string $option): array
{
    $question = fn (string $last): array => [
        'question' => 'Hujayra nima?',
        'options' => ['Osimlik', 'Hayvon', 'Bakteriya', $last],
        'answer' => 'Osimlik',
        'explanation' => 'Sabab',
    ];

    return ['layout' => 'quiz', 'title' => 'Test', 'questions' => [
        $question('Zamburug'),
        $question('Virus'),
        $question($option),
    ]];
}

it('refuses a quiz option that says every option is correct', function (string $option) {
    deckEngine();

    expect(fn () => deck_normalize_slide(deckQuizSlide($option), true))
        ->toThrow(DeckValidationException::class, 'a quiz option says every option is correct; write four distinct options');
})->with([
    "Barchasi to'g'ri",
    'Barchasi to‘g‘ri',
    'Barcha javoblar to’g’ri.',
    'ВСЕ ПЕРЕЧИСЛЕННОЕ',
    'All of the above!',
    'баары туура',
]);

it('keeps a quiz option that only mentions barchasi inside a longer sentence', function () {
    deckEngine();

    $option = "Barchasi to'g'ri yo'nalishda harakatlanadi";

    expect(deck_normalize_slide(deckQuizSlide($option), true)['questions'][2]['options'][3])->toBe($option);
});

it('switches the quiz check on for a generated deck', function () {
    deckEngine();

    $slides = [
        ['layout' => 'title', 'title' => 'Hujayra'],
        ['layout' => 'goals', 'title' => 'Maqsadlar', 'items' => ['Bir', 'Ikki']],
        ['layout' => 'bullets', 'title' => 'Faktlar', 'items' => ['A', 'B']],
        ['layout' => 'steps', 'title' => 'Bosqichlar', 'steps' => ['Bir', 'Ikki', 'Uch']],
        ['layout' => 'bullets', 'title' => 'Yana', 'items' => ['A', 'B']],
        ['layout' => 'summary', 'title' => 'Xulosa', 'points' => ['P1', 'P2']],
        deckQuizSlide("Barchasi to'g'ri"),
        ['layout' => 'closing', 'title' => 'Yakun', 'homework' => ['Oqing', 'Yozing']],
    ];
    $this->mock(DeckProviderClient::class, function ($mock) use ($slides) {
        $mock->shouldReceive('calls')->andReturn(0, 1);
        $mock->shouldReceive('call')->once()->andReturn(['slides' => $slides]);
    });

    $envelope = app(PresentationDeckGenerator::class)->generate(
        deck_normalize_request(['topic' => 'Hujayra', 'slide_count' => 8]),
        microtime(true),
    );

    expect(array_column($envelope['deck']['slides'], 'layout'))->not->toContain('quiz')->toHaveCount(7);
});

it('keeps the quiz of a saved deck that a teacher saves again', function () {
    deckEngine();

    $input = deck_normalize_request(['topic' => 'Hujayra', 'slide_count' => 6]);
    $slides = deck_normalize_slides(['slides' => [
        ['layout' => 'title', 'title' => 'Hujayra'],
        ['layout' => 'goals', 'title' => 'Maqsadlar', 'items' => ['Bir', 'Ikki']],
        ['layout' => 'bullets', 'title' => 'Faktlar', 'items' => ['A', 'B']],
        ['layout' => 'steps', 'title' => 'Bosqichlar', 'steps' => ['Bir', 'Ikki', 'Uch']],
        deckQuizSlide("Barchasi to'g'ri"),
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
        ->and(data_get($saved->payload, 'data.deck.slides.4.questions.2.options'))
        ->toBe(['Osimlik', 'Hayvon', 'Bakteriya', "Barchasi to'g'ri"]);
});

it('names the topic in both fallback homework lines', function (string $lang) {
    deckEngine();

    $homework = deck_fallback_closing(['lang' => $lang, 'topic' => 'Fotosintez'])['homework'];

    expect($homework)->toHaveCount(2)
        ->and($homework[0])->toContain('Fotosintez')
        ->and($homework[1])->toContain('Fotosintez');
})->with(['uz', 'ru', 'en', 'ky', 'kg']);

it('keeps the plain fallback homework when the topic is empty', function () {
    deckEngine();

    expect(deck_fallback_closing(['lang' => 'uz', 'topic' => ''])['homework'])
        ->toBe(['Mavzuni daftaringizga qisqacha yozing', 'Yangi tushuncha boʻyicha bitta savol tuzing']);
});
