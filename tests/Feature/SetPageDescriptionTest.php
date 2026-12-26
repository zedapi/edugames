<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\SearchDocument;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Search\SearchDocumentIndexer;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
});

function metaDescriptionOf(string $html): string
{
    preg_match('/<meta name="description" content="([^"]*)"/', $html, $matches);

    return $matches[1] ?? '';
}

function ownerlessDescriptionSet(User $owner, string $title): ContentSet
{
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, ['title' => $title]);
    $set->forceFill(['description' => null])->save();

    return $set->fresh();
}

function setCardChipStrip(DOMXPath $xpath): DOMElement
{
    $rows = $xpath->query('//article//div[*[@data-chip]]');

    expect($rows->length)->toBeGreaterThanOrEqual(1);

    return $rows->item(0);
}

/**
 * @return array<int, string>
 */
function setCardChipLabels(DOMXPath $xpath, DOMElement $row): array
{
    $labels = [];

    foreach ($xpath->query('.//*[@data-chip]', $row) as $node) {
        $labels[] = trim(preg_replace('/\s+/', ' ', $node->textContent));
    }

    return $labels;
}

it('gives every set page a meta description of its own', function (): void {
    $owner = User::factory()->create();
    $first = ownerlessDescriptionSet($owner, 'Matematika savollari');
    $second = ownerlessDescriptionSet($owner, 'Ona tili savollari');

    $firstMeta = metaDescriptionOf(
        $this->actingAs($owner)->get('/uz/games/'.$first->uuid)->assertOk()->getContent()
    );
    $secondMeta = metaDescriptionOf(
        $this->actingAs($owner)->get('/uz/games/'.$second->uuid)->assertOk()->getContent()
    );

    expect($firstMeta)->toContain('Matematika savollari')
        ->and($secondMeta)->toContain('Ona tili savollari')
        ->and($firstMeta)->not->toBe($secondMeta)
        ->and($firstMeta)->not->toBe(__('seo.pages.default.description'));
});

it('prefers the description the owner wrote', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['description' => "Sinf uchun tayyorlangan takrorlash to'plami"])->save();

    $meta = metaDescriptionOf(
        $this->actingAs($owner)->get('/uz/games/'.$set->fresh()->uuid)->assertOk()->getContent()
    );

    expect($meta)->toContain(e("Sinf uchun tayyorlangan takrorlash to'plami"));
});

it('folds a multi-line owner description into one attribute value', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['description' => "Birinchi qator\n\nIkkinchi qator"])->save();

    expect($set->fresh()->seoSummary())->toBe('Birinchi qator Ikkinchi qator');
});

it('caps the meta description at the length search engines keep', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['description' => str_repeat('a', 400)])->save();

    expect(mb_strlen($set->fresh()->seoSummary()))->toBeLessThanOrEqual(ContentSet::SEO_SUMMARY_LIMIT + 3);
});

it('never states an unchosen subject as a fact', function (): void {
    $owner = User::factory()->create();
    $set = ownerlessDescriptionSet($owner, 'Fansiz savollar');

    expect(data_get($set->config, 'subject_fallback'))->toBe('other')
        ->and($set->subject_id)->toBeNull()
        ->and($set->seoSummary())->not->toContain(__('games.other_subject'))
        ->and($set->pageSummary())->not->toContain(__('games.other_subject'));
});

it('drops a fact the set does not carry instead of inventing one', function (): void {
    $owner = User::factory()->create();
    $set = ownerlessDescriptionSet($owner, 'Sinfsiz savollar');
    $set->forceFill(['grade_id' => null, 'config' => array_merge((array) $set->config, ['grade_ids' => []])])->save();

    $summary = $set->fresh()->seoSummary();

    expect($summary)->toContain('Sinfsiz savollar')
        ->and($summary)->toContain(trans_choice('games.set_summary.questions', $set->items_count, ['count' => $set->items_count]));
});

it('falls back to the composed sentence on the page body too', function (): void {
    $owner = User::factory()->create();
    $set = ownerlessDescriptionSet($owner, 'Tana matni uchun');

    $html = $this->actingAs($owner)->get('/uz/games/'.$set->uuid)->assertOk()->getContent();

    expect($html)->toContain(e($set->pageSummary()));
});

it('counts questions with the plural form the locale actually uses', function (): void {
    app()->setLocale('ru');

    expect(trans_choice('games.set_summary.questions', 1, ['count' => 1]))->toBe('1 вопрос')
        ->and(trans_choice('games.set_summary.questions', 3, ['count' => 3]))->toBe('3 вопроса')
        ->and(trans_choice('games.set_summary.questions', 11, ['count' => 11]))->toBe('11 вопросов')
        ->and(trans_choice('games.set_summary.questions', 22, ['count' => 22]))->toBe('22 вопроса');
});

it('has dropped the children slogan from every locale default', function (string $locale, string $removed): void {
    expect(trans('seo.pages.default.description', [], $locale))->not->toContain($removed)
        ->and(trans('seo.default_description', [], $locale))->not->toContain($removed)
        ->and(trans('seo.pages.default.description', [], $locale))->toContain('EduGames.uz');
})->with([
    ['uz', 'bolalar'],
    ['en', 'children'],
    ['ru', 'детей'],
    ['de', 'Kinder'],
    ['es', 'niños'],
]);

it('keeps the set summary keys in step across locales', function (string $locale): void {
    $keys = ['meta', 'meta_plain', 'page', 'page_plain', 'questions'];

    foreach ($keys as $key) {
        expect(trans('games.set_summary.'.$key, [], $locale))->toBeString()
            ->and(trans('games.set_summary.'.$key, [], $locale))->not->toBe('games.set_summary.'.$key);
    }

    expect(trans('games.set_summary.meta', [], $locale))->toContain(':title')
        ->toContain(':game')
        ->toContain(':facts');
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('gives the prefixed play URL the same set-specific description as the plain set page', function (string $gameKey, string $playPath): void {
    $owner = User::factory()->create();
    $subject = EducationSubject::query()->where('name', 'Matematika')->firstOrFail();
    $set = GameSetFactory::create($owner, $gameKey, ['title' => 'Modal fe\'llar mashqi']);
    $set->forceFill([
        'description' => null,
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'subject_id' => $subject->getKey(),
    ])->save();
    $set = $set->fresh();
    auth()->logout();

    $plain = metaDescriptionOf($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent());
    $play = metaDescriptionOf($this->get('/uz/games/'.$playPath.'/'.$set->uuid)->assertOk()->getContent());

    expect($plain)->toStartWith($play)
        ->and($gameKey === GameContentService::GAME_TUG_OF_WAR || $play === $plain)->toBeTrue()
        ->and($play)->toContain(e($set->title))
        ->and($play)->toContain($subject->localizedName('uz'))
        ->and($play)->not->toBe(e(__('seo.pages.default.description')));
})->with([
    [GameContentService::GAME_TUG_OF_WAR, 'tug-of-war'],
    [GameContentService::GAME_BARABAN, 'baraban'],
    [GameContentService::GAME_MATCH_PAIRS, 'match-pairs'],
    [GameContentService::GAME_GROUPING, 'grouping'],
    [GameContentService::GAME_JEOPARDY, 'jeopardy'],
    [GameContentService::GAME_TICKETS, 'tickets'],
    [GameContentService::GAME_TRUE_FALSE, 'true-false'],
]);

it('keeps the owner description out of a prefixed play URL a stranger reaches', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['description' => 'MAXFIY-TAVSIF-SIRLI'])->save();
    $set = $set->fresh();
    auth()->logout();

    expect($set->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);

    $plain = $this->get('/uz/games/'.$set->uuid);
    $play = $this->get('/uz/games/tug-of-war/'.$set->uuid);

    $plain->assertForbidden();
    $play->assertForbidden();

    expect($plain->getContent())->not->toContain('MAXFIY-TAVSIF-SIRLI')
        ->and($play->getContent())->not->toContain('MAXFIY-TAVSIF-SIRLI');
});

it('still shows the owner their own private set description on the prefixed play URL', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['description' => 'Sinf uchun maxfiy takrorlash'])->save();
    $set = $set->fresh();

    $plain = metaDescriptionOf($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent());
    $play = metaDescriptionOf($this->get('/uz/games/tug-of-war/'.$set->uuid)->assertOk()->getContent());

    expect($play)->toBe($plain)
        ->and($play)->toContain('Sinf uchun maxfiy takrorlash');
});

it('leaves a public set card with no description silent, with no band held open for one', function (): void {
    $owner = User::factory()->create();
    $set = ownerlessDescriptionSet($owner, 'Geografiya savollari');
    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'language' => 'uz',
    ])->save();
    auth()->logout();

    $html = $this->get('/uz/games/tug-of-war')->assertOk()->getContent();

    expect($html)->toContain('Geografiya savollari')
        ->and($html)->not->toContain(e("Bu to'plam Arqon tortish o'yini uchun tayyorlangan"))
        ->and($html)->not->toContain(e(trans('games.no_description', [], 'uz')))
        // No paragraph at all, and no band reserved for one: the slot the owner struck
        // through on 2026-11-29 is gone, not merely emptied.
        ->and($html)->not->toContain('min-h-[3rem]');

    $card = collect(explode('<article', $html))->first(fn (string $chunk): bool => str_contains($chunk, 'Geografiya savollari'));

    expect($card)->not->toBeNull()
        ->and(substr_count((string) $card, 'class="mt-1 line-clamp-2 text-sm leading-6'))->toBe(0);
});

it('shows the description its author wrote on a public set card', function (): void {
    $owner = User::factory()->create();
    $set = ownerlessDescriptionSet($owner, 'Geografiya savollari');
    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'language' => 'uz',
        'description' => 'Yettinchi sinf uchun materiklar takrorlanadi',
    ])->save();
    auth()->logout();

    $html = $this->get('/uz/games/tug-of-war')->assertOk()->getContent();

    expect($html)->toContain(e('Yettinchi sinf uchun materiklar takrorlanadi'));
});

it('keeps the empty-description notice the online-quiz panels still render', function (string $locale): void {
    expect(trans('games.no_description', [], $locale))->not->toBe('games.no_description');
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('names the card link with the whole title the clamp cuts short', function (): void {
    $owner = User::factory()->create();
    $title = "Yettinchi sinf geografiyasi uchun materiklar va okeanlar bo'yicha uzun sarlavhali takrorlash to'plami";
    $set = ownerlessDescriptionSet($owner, $title);
    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'language' => 'uz',
    ])->save();
    auth()->logout();

    $html = $this->get('/uz/games/tug-of-war')->assertOk()->getContent();

    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);

    $links = $xpath->query('//article//a[@aria-label='.json_encode($title).']');

    expect($links->length)->toBe(1)
        ->and($links->item(0)->getAttribute('aria-label'))->toBe($title);
});

it('renders every chip on the card instead of standing them behind one that counts the rest', function (): void {
    $owner = User::factory()->create();
    $set = ownerlessDescriptionSet($owner, 'Chiplar tasmasi');
    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'language' => 'uz',
    ])->save();
    auth()->logout();

    $html = $this->get('/uz/games/tug-of-war')->assertOk()->getContent();

    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);

    $row = setCardChipStrip($xpath);
    $labels = setCardChipLabels($xpath, $row);
    $expected = trans_choice('games.questions_count', $set->items_count, ['count' => $set->items_count]);

    expect($xpath->query('//*[@data-chip-overflow]')->length)->toBe(0)
        ->and($xpath->query('//*[@x-data="gameHubChipRow()"]')->length)->toBe(0)
        ->and($row->getAttribute('class'))->toContain('flex-wrap')
        ->and($labels)->toContain($expected)
        ->and($labels)->toContain('UZ');
});

it('orders the chips with the count a reader scans for first', function (): void {
    $owner = User::factory()->create();
    $set = ownerlessDescriptionSet($owner, 'Chip tartibi');
    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'language' => 'uz',
    ])->save();
    auth()->logout();

    $html = $this->get('/uz/games/tug-of-war')->assertOk()->getContent();

    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);

    $labels = setCardChipLabels($xpath, setCardChipStrip($xpath));

    $expected = trans_choice('games.questions_count', $set->items_count, ['count' => $set->items_count]);

    expect($labels)->not->toBeEmpty()
        ->and($labels[0])->toBe($expected)
        ->and(array_search('UZ', $labels, true))->toBeGreaterThan(0);
});

it('gives the hub card grid the same column floor the cards need to stay in their track', function (): void {
    $owner = User::factory()->create();
    $set = ownerlessDescriptionSet($owner, 'Ustun poli');
    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'language' => 'uz',
    ])->save();
    auth()->logout();

    $html = $this->get('/uz/games/tug-of-war')->assertOk()->getContent();

    $grids = [];
    preg_match_all('/<div class="(grid w-full[^"]*)"/', $html, $grids);

    expect($grids[1])->not->toBeEmpty();

    foreach ($grids[1] as $classes) {
        expect($classes)->toContain('grid-cols-1');
    }
});

function publicGenericDescriptionSet(User $owner, string $title, int $gradeNumber): ContentSet
{
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, ['title' => $title]);
    $gradeId = (int) EducationGrade::query()->where('number', $gradeNumber)->value('id');

    $set->forceFill([
        'description' => null,
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'grade_id' => $gradeId,
        'config' => array_merge((array) $set->config, ['grade_ids' => [$gradeId]]),
    ])->save();

    return $set->fresh();
}

it('states the facts without restating the enriched title of a generic set', function (): void {
    $owner = User::factory()->create();
    $set = publicGenericDescriptionSet($owner, 'Matematika', 5);
    publicGenericDescriptionSet($owner, 'Matematika', 7);
    auth()->logout();

    $html = $this->get('/uz/games/'.$set->uuid)->assertOk()->getContent();
    $meta = html_entity_decode(metaDescriptionOf($html), ENT_QUOTES);

    expect($meta)->toBe("Bu to'plam Arqon tortish o'yini uchun tayyorlangan: 5-sinf, 10 ta savol. Darsda yoki uyda bepul o'ynang. Masalan: QA-PROMPT-01; QA-PROMPT-02; QA-PROMPT-03.")
        ->and($meta)->not->toStartWith('Matematika')
        ->and($meta)->not->toContain("Matematika - Arqon tortish o'yini uchun savol to'plami")
        ->and($html)->toContain('<title>Matematika — 5-sinf Arqon tortish, 10 savol | EduGames.uz</title>');
});

it('still leads a set with its own title when that title is what distinguishes it', function (): void {
    $owner = User::factory()->create();
    $set = publicGenericDescriptionSet($owner, 'Kasrlar ustida amallar', 5);
    auth()->logout();

    $meta = html_entity_decode(
        metaDescriptionOf($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent()),
        ENT_QUOTES
    );

    expect($meta)->toStartWith('Kasrlar ustida amallar')
        ->and($meta)->toContain("savol to'plami");
});

it('states the facts without restating the title on a prefixed play URL too', function (): void {
    $owner = User::factory()->create();
    $set = publicGenericDescriptionSet($owner, 'Matematika', 5);
    publicGenericDescriptionSet($owner, 'Matematika', 7);
    auth()->logout();

    $meta = html_entity_decode(
        metaDescriptionOf($this->get('/uz/games/tug-of-war/'.$set->uuid)->assertOk()->getContent()),
        ENT_QUOTES
    );

    expect($meta)->toBe("Bu to'plam Arqon tortish o'yini uchun tayyorlangan: 5-sinf, 10 ta savol. Darsda yoki uyda bepul o'ynang.")
        ->and($meta)->not->toStartWith('Matematika');
});

it('keeps the fact sentence inside the snippet budget in every locale', function (string $locale): void {
    $owner = User::factory()->create();
    $subject = EducationSubject::query()->where('name', 'Informatika')->firstOrFail();
    $set = publicGenericDescriptionSet($owner, 'Informatika', 11);
    $set->forceFill([
        'subject_id' => $subject->getKey(),
        'config' => array_merge((array) $set->config, ['grade_ids' => EducationGrade::query()->pluck('id')->all()]),
    ])->save();
    $set = $set->fresh()->load('subject');

    app()->setLocale($locale);

    expect(mb_strlen($set->seoSummary()))->toBeLessThanOrEqual(ContentSet::SEO_SUMMARY_LIMIT)
        ->and($set->seoSummary())->not->toEndWith('...');
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('states the same facts in the locale the reader kept', function (): void {
    $owner = User::factory()->create();
    $set = publicGenericDescriptionSet($owner, 'Matematika', 5);
    publicGenericDescriptionSet($owner, 'Matematika', 7);
    auth()->logout();

    $meta = html_entity_decode(
        metaDescriptionOf(
            $this->withCookie('locale', 'ru')->get('/uz/games/'.$set->uuid)->assertOk()->getContent()
        ),
        ENT_QUOTES
    );

    expect($meta)->toBe('Этот набор подготовлен для игры «Перетягивание каната»: 5 класс, 10 вопросов. Играйте бесплатно на уроке или дома. Например: QA-PROMPT-01; QA-PROMPT-02.');
});

it('keeps the title in the description when the set has no other fact to state', function (): void {
    $owner = User::factory()->create();
    $set = publicGenericDescriptionSet($owner, 'Matematika', 5);
    publicGenericDescriptionSet($owner, 'Matematika', 7);
    $set->forceFill([
        'grade_id' => null,
        'config' => array_merge((array) $set->config, ['grade_ids' => []]),
    ])->save();
    $set = $set->fresh();
    auth()->logout();

    $meta = html_entity_decode(
        metaDescriptionOf($this->get('/uz/games/'.$set->uuid)->assertOk()->getContent()),
        ENT_QUOTES
    );

    expect($meta)->toBe("Matematika - Arqon tortish o'yini uchun savol to'plami: 10 ta savol. Masalan: QA-PROMPT-01; QA-PROMPT-02; QA-PROMPT-03.")
        ->and($meta)->toStartWith('Matematika');
});

/**
 * @param  list<string>  $prompts
 */
function promptedDescriptionSet(User $owner, array $prompts): ContentSet
{
    $set = ownerlessDescriptionSet($owner, 'Namunali savollar');

    foreach ($set->items()->orderBy('sort_order')->orderBy('id')->get() as $index => $item) {
        $item->forceFill(['prompt' => $prompts[$index] ?? 'x'])->save();
    }

    return $set->fresh()->load('items', 'subject');
}

it('tells two sets with the same title and facts apart by their questions', function (): void {
    $owner = User::factory()->create();
    $first = promptedDescriptionSet($owner, ['2 + 2 = ?']);
    $second = promptedDescriptionSet($owner, ['7 x 8 = ___']);

    $firstMeta = metaDescriptionOf($this->get('/uz/games/'.$first->uuid)->assertOk()->getContent());
    $secondMeta = metaDescriptionOf($this->get('/uz/games/'.$second->uuid)->assertOk()->getContent());

    expect($firstMeta)->toEndWith(' Masalan: 2 + 2.')
        ->and($secondMeta)->toEndWith(' Masalan: 7 x 8.')
        ->and($firstMeta)->not->toBe($secondMeta);
});

it('samples prompts only, never an option', function (): void {
    $owner = User::factory()->create();
    $set = ownerlessDescriptionSet($owner, 'Variantsiz namuna')->load('items.options', 'subject');

    expect($set->seoSummary())->toContain('QA-PROMPT-01')
        ->and($set->seoSummary())->not->toContain('QA-CORRECT')
        ->and($set->seoSummary())->not->toContain('QA-WRONG');
});

it('skips unusable prompts and takes at most three in question order', function (): void {
    $owner = User::factory()->create();
    $set = promptedDescriptionSet($owner, [
        'a',
        str_repeat('b', 61),
        'kod `x`',
        'yo\\l',
        '5$ necha',
        "Bir\n\nqator ?",
        'Bir qator.',
        'Ikki =',
        'Uch_',
        'Tort',
    ]);

    expect($set->seoSummary())->toEndWith(' Masalan: Bir qator; Ikki; Uch.');
});

it('adds samples only while the whole description stays within the limit', function (): void {
    $owner = User::factory()->create();
    $set = promptedDescriptionSet($owner, [str_repeat('a', 40), str_repeat('b', 60), 'qisqa']);

    expect(mb_strlen($set->seoSummary()))->toBeLessThanOrEqual(ContentSet::SEO_SUMMARY_LIMIT)
        ->and($set->seoSummary())->toContain(str_repeat('a', 40))
        ->and($set->seoSummary())->not->toContain('bbb');
});

it('treats a description with fewer than three letters as absent', function (string $description): void {
    $owner = User::factory()->create();
    $set = ownerlessDescriptionSet($owner, 'Nuqtali tavsif');
    $set->forceFill(['description' => $description])->save();
    $set = $set->fresh()->load('items', 'subject');

    $html = $this->get('/uz/games/'.$set->uuid)->assertOk()->getContent();

    expect($set->seoSummary())->toContain('QA-PROMPT-01')
        ->and($html)->toContain('>'.e($set->pageSummary()).'</p>');
})->with(['.', '12345 ab!']);

it('keeps a real owner description exactly as written', function (): void {
    $owner = User::factory()->create();
    $set = ownerlessDescriptionSet($owner, 'Egasining tavsifi');
    $set->forceFill(['description' => 'Uch'])->save();

    expect($set->fresh()->load('items')->seoSummary())->toBe('Uch');
});

it('runs no query of its own for the samples', function (): void {
    $owner = User::factory()->create();
    $set = ownerlessDescriptionSet($owner, 'Sorovsiz namuna');
    $loaded = $set->fresh()->load('items', 'subject');
    $bare = $set->fresh()->load('subject');
    $loaded->seoSummary();

    DB::enableQueryLog();
    DB::flushQueryLog();
    $withSamples = $loaded->seoSummary();
    $withoutSamples = $bare->seoSummary();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toBe([])
        ->and($withSamples)->toContain('QA-PROMPT-01')
        ->and($withoutSamples)->not->toContain('QA-PROMPT');
});

it('takes no sample from a true or false set, whose statement may be false', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TRUE_FALSE);
    $set->forceFill(['description' => null])->save();

    expect($set->fresh()->load('items', 'subject')->seoSummary())->not->toContain('QA-STATEMENT');
});

it('keeps the question mark of a sample and never adds a full stop after it', function (string $prompt, string $ending): void {
    $set = promptedDescriptionSet(User::factory()->create(), [$prompt]);

    expect($set->seoSummary())->toEndWith($ending);
})->with([
    ['What is the capital of France?', ' Masalan: What is the capital of France?'],
    ['Qarang!', ' Masalan: Qarang!'],
    ['Toping:', ' Masalan: Toping:'],
    ['3 + 3 =?', ' Masalan: 3 + 3.'],
    ['Poytaxt ___?', ' Masalan: Poytaxt.'],
]);

it('keeps a description without letters off the hub card', function (): void {
    $set = ownerlessDescriptionSet(User::factory()->create(), 'Geografiya savollari');
    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'language' => 'uz',
        'description' => '.',
    ])->save();
    auth()->logout();

    $html = $this->get('/uz/games/tug-of-war')->assertOk()->getContent();
    $card = (string) collect(explode('<article', $html))->first(fn (string $chunk): bool => str_contains($chunk, 'Geografiya savollari'));

    expect($card)->toContain('Geografiya savollari')
        ->and(substr_count($card, 'class="mt-1 line-clamp-2 text-sm leading-6'))->toBe(0);
});

it('keeps a description without letters out of the search document', function (): void {
    $set = ownerlessDescriptionSet(User::factory()->create(), 'Geografiya savollari');
    $set->forceFill(['description' => '.'])->save();

    app(SearchDocumentIndexer::class)->indexModel($set->fresh());

    $document = SearchDocument::query()->where('searchable_type', 'content_set')->where('searchable_id', $set->getKey())->firstOrFail();

    expect($document->description)->toBeNull();
});
