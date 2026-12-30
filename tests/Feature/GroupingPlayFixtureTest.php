<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    $this->seed(EducationSeeder::class);
    keepBrowserSession($this);
});

/**
 * @return list<string>
 */
function groupingPlayViteEntries(): array
{
    $sources = [
        base_path('resources/views/layouts/fullscreen-layout.blade.php'),
        base_path('resources/views/pages/games/grouping-play.blade.php'),
        base_path('resources/views/partials/game-projection-note.blade.php'),
    ];
    $entries = [];

    foreach ($sources as $source) {
        preg_match_all('/@vite\((\[[^\]]*\]|\x27[^\x27]*\x27)\)/', (string) file_get_contents($source), $matches);

        foreach ($matches[1] as $argument) {
            preg_match_all('/\x27([^\x27]+)\x27/', $argument, $names);

            foreach ($names[1] as $name) {
                if (str_contains($name, 'materials/runtime')) {
                    continue;
                }

                $entries[] = $name;
            }
        }
    }

    return array_values(array_unique($entries));
}

function groupingPlayDiv(string $html, string $needle): string
{
    $marker = strpos($html, $needle);

    if ($marker === false) {
        return '';
    }

    $start = strrpos(substr($html, 0, $marker + 4), '<div');

    if ($start === false) {
        return '';
    }

    $depth = 0;
    $cursor = $start;

    while (preg_match('/<div\b|<\/div>/', $html, $match, PREG_OFFSET_CAPTURE, $cursor) === 1) {
        [$tag, $at] = $match[0];
        $depth += $tag === '</div>' ? -1 : 1;
        $cursor = $at + strlen($tag);

        if ($depth === 0) {
            return substr($html, $start, $cursor - $start);
        }
    }

    return '';
}

function groupingPlayBackgroundStyle(string $html): string
{
    $marker = strpos($html, 'data-game-bg-scope="page"');

    if ($marker === false) {
        return '';
    }

    $start = strrpos(substr($html, 0, $marker), '<style');
    $end = strpos($html, '</style>', $marker);

    return $start === false || $end === false ? '' : substr($html, $start, $end + 8 - $start);
}

function groupingPlayConsent(string $html): string
{
    $marker = strpos($html, 'id="cookieConsentBanner"');

    if ($marker === false) {
        return '';
    }

    $start = strrpos(substr($html, 0, $marker), '<div');
    $tail = strpos($html, '--app-cookie-consent-reserve', $marker);
    $end = $tail === false ? false : strpos($html, '</script>', $tail);

    return $start === false || $end === false ? '' : substr($html, $start, $end + 9 - $start);
}

/**
 * @param  array{groups: list<array<string, mixed>>, elements: list<array<string, mixed>>}  $content
 */
function groupingPlayBoard(string $html, array $content): string
{
    $gate = groupingPlayDiv($html, '<div data-guest-gate ');

    if ($gate !== '') {
        $gate = (string) preg_replace_callback('/data-state="([^"]*)"/', function (array $match): string {
            $state = json_decode(html_entity_decode($match[1], ENT_QUOTES), true);

            if (array_key_exists('resets_at', $state)) {
                $state['resets_at'] = '2030-01-01T00:00:00+05:00';
            }

            return 'data-state="'.e(json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)).'"';
        }, $gate);
        $gate = (string) preg_replace('/guest-gate-[A-Za-z0-9]{8}/', 'guest-gate-harness', $gate);
    }

    $note = strpos($html, 'class="game-projection-note"') === false
        ? ''
        : groupingPlayDiv($html, 'class="game-projection-note"');

    $board = implode("\n", array_filter([
        groupingPlayBackgroundStyle($html),
        $note,
        groupingPlayDiv($html, 'id="groupingGame"'),
        $gate,
        groupingPlayConsent($html),
    ]));

    $board = (string) preg_replace_callback(
        '/(<script type="application\/json" data-game-payload>)(.*?)(<\/script>)/s',
        function (array $match) use ($content): string {
            $payload = json_decode($match[2], true, flags: JSON_THROW_ON_ERROR);
            expect(array_keys(Arr::except($payload, 'statement_day')))->toEqualCanonicalizing([...array_keys($content), 'labels', 'play_revision', 'second_order'])
                ->and($payload['play_revision'])->toBeString()->not->toBe('')
                ->and($payload['second_order'])->toEqualCanonicalizing(array_column($payload['elements'], 'id'))
                ->and(array_keys($payload['groups'][0]))->toEqualCanonicalizing(array_keys(groupingPlayGroup(0, '', '')))
                ->and(array_keys($payload['elements'][0]))->toEqualCanonicalizing(array_keys(groupingPlayElement(0, '')));

            $payload = [...$content, 'second_order' => array_reverse(array_column($content['elements'], 'id')), 'play_revision' => 'harness-revision', 'labels' => $payload['labels'], ...(isset($payload['statement_day']) ? ['statement_day' => '2030-01-01'] : [])];

            return $match[1].json_encode($payload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT).$match[3];
        },
        $board,
    );

    $board = (string) preg_replace('/ nonce="[^"]*"/', ' nonce="harness"', $board);
    $appUrl = url('/');

    return str_replace([$appUrl.'/', str_replace('/', '\\/', $appUrl).'\\/'], ['/', '\\/'], $board);
}

function groupingPlayGroup(int $index, string $name, string $color, string $photo = '', bool $srcset = true): array
{
    $url = $photo === '' ? '' : '/images/games/'.$photo.'.webp';

    return [
        'id' => 100 + $index,
        'key' => 'group-'.$index,
        'name' => $name,
        'color' => $color,
        'background_url' => $url,
        'background_srcset' => $url === '' || ! $srcset ? '' : $url.' 1672w',
    ];
}

function groupingPlayElement(int $index, string $text, string $image = '', bool $unavailable = false): array
{
    $url = $image === '' ? '' : '/images/games/'.$image.'.webp';

    return [
        'id' => 200 + $index,
        'type' => $image === '' && ! $unavailable ? 'text' : 'image',
        'text' => $text,
        'image_url' => $url,
        'image_thumb_url' => $url,
        'image_srcset' => '',
        'image_unavailable' => $unavailable,
    ];
}

/**
 * @param  list<string>  $texts
 * @return list<array<string, mixed>>
 */
function groupingPlayElements(array $texts): array
{
    return array_map(groupingPlayElement(...), array_keys($texts), $texts);
}

function groupingPlayWords(): array
{
    return groupingPlayElements([
        'Mushuk', 'Sher', 'It', 'Bo\'ri', 'Sigir', 'Tulki', 'Qo\'y', 'Ayiq', 'Ot', 'Fil', 'Echki', 'Zebra', 'Tovuq',
        'Jirafa', 'Eshak', 'Maymun', 'Quyon', 'Yo\'lbars', 'O\'rdak', 'Kiyik', 'G\'oz', 'Qoplon', 'Tuya', 'Bug\'u',
        'Kurka', 'Bars',
    ]);
}

/**
 * @return array<string, array{groups: list<array<string, mixed>>, elements: list<array<string, mixed>>}>
 */
function groupingPlayContents(): array
{
    $photos = ['29b63230-6348-5dfe-9a39-1e0c3122e1cb', 'd622881f-09d9-5ce2-ae0d-9b575a7bf957', 'e6c11fe0-ce0c-53c5-a5e9-9d40c253faca'];
    $colors = ['emerald', 'blue', 'violet', 'amber', 'rose', 'cyan', 'lime', 'orange'];
    $contents = [];

    foreach ([
        'uz' => ['Uy hayvonlari', 'Yovvoyi hayvonlar'],
        'ru' => ['Домашние животные', 'Дикие животные'],
        'en' => ['Farm animals', 'Wild animals'],
        'de' => ['Haustiere auf dem Bauernhof', 'Wildtiere im Wald'],
        'es' => ['Animales domésticos', 'Animales salvajes'],
    ] as $locale => $names) {
        $contents[$locale] = [
            'groups' => [
                groupingPlayGroup(0, $names[0], 'emerald', $photos[0]),
                groupingPlayGroup(1, $names[1], 'amber', $photos[1]),
            ],
            'elements' => groupingPlayWords(),
        ];
    }

    $contents['uz_many'] = [
        'groups' => array_map(
            static fn (int $i): array => groupingPlayGroup($i, Str::limit(($i + 1).'-guruh: tabiatda uchraydigan hodisalar va ularning xususiyatlari ro\'yxati', 60, ''), $colors[$i]),
            range(0, 7),
        ),
        'elements' => array_slice(groupingPlayWords(), 0, 16),
    ];

    $contents['uz_long'] = [
        'groups' => [
            groupingPlayGroup(0, 'Darak gaplar', 'blue', $photos[0]),
            groupingPlayGroup(1, 'So\'roq gaplar', 'violet', $photos[1]),
            groupingPlayGroup(2, 'Undov gaplar', 'rose', $photos[2]),
        ],
        'elements' => groupingPlayElements([
            'Bugun maktabimizda katta bayram bo\'lib o\'tdi va hamma xursand bo\'ldi.',
            'Sen kecha kutubxonadan qaysi kitobni olib kelding?',
            'Qanday go\'zal bahor keldi bizning qishlog\'imizga!',
            'Kuzda daraxtlarning barglari sarg\'ayib, birin-ketin yerga tushadi.',
            'Nima uchun qishda kunlar qisqa, tunlar esa uzun bo\'ladi?',
            'Yashasin ona Vatanimiz, tinch va obod yurtimiz!',
            'Buvim har kuni kechqurun bizga qiziqarli ertaklar aytib beradi.',
            'Ertaga biz bilan hayvonot bog\'iga borasanmi?',
            'Voy, bu tog\'larning tepasi naqadar baland ekan!',
        ]),
    ];

    $contents['uz_image'] = [
        'groups' => [
            groupingPlayGroup(0, 'Shaharlar', 'cyan', $photos[0]),
            groupingPlayGroup(1, 'Qishloqlar', 'lime', $photos[1], false),
            groupingPlayGroup(2, 'Tog\'lar', 'orange', $photos[2]),
            groupingPlayGroup(3, 'Daryolar', 'blue'),
        ],
        'elements' => [
            groupingPlayElement(0, 'Toshkent', $photos[0]),
            groupingPlayElement(1, 'Chimyon', $photos[1]),
            groupingPlayElement(2, '', $photos[2]),
            groupingPlayElement(3, 'Sirdaryo', unavailable: true),
            groupingPlayElement(4, 'Samarqand', 'chess'),
            groupingPlayElement(5, 'Zomin', 'speed-reading'),
            groupingPlayElement(6, 'Amudaryo', 'odd-one-out'),
            groupingPlayElement(7, 'Buxoro', $photos[0]),
        ],
    ];

    $contents['uz_three'] = [
        'groups' => [
            groupingPlayGroup(0, 'Mevalar', 'rose'),
            groupingPlayGroup(1, 'Sabzavotlar', 'emerald'),
            groupingPlayGroup(2, 'Poliz ekinlari', 'amber'),
        ],
        'elements' => groupingPlayElements(['Olma', 'Sabzi', 'Qovun', 'Nok', 'Piyoz', 'Tarvuz', 'Uzum', 'Karam', 'Oshqovoq', 'Anor', 'Bodring', 'Handalak']),
    ];

    foreach ([
        'uz_plain2' => ['Umurtqasizlar', 'Umurtqalilar'],
        'uz_plain3' => ['Uy hayvonlari', 'Yovvoyi hayvonlar', 'Umurtqasizlar'],
        'ru_plain2' => ['Существительные', 'Прилагательные'],
        'ru_plain3' => ['Существительные', 'Прилагательные', 'Местоимения'],
    ] as $board => $names) {
        $contents[$board] = [
            'groups' => array_map(static fn (int $i): array => groupingPlayGroup($i, $names[$i], $colors[$i]), array_keys($names)),
            'elements' => groupingPlayWords(),
        ];
    }

    $contents['uz_empty'] = ['groups' => [groupingPlayGroup(0, 'Mevalar', 'rose')], 'elements' => []];
    $contents['uz_gate'] = $contents['uz'];
    $contents['uz_note'] = $contents['uz'];

    return $contents;
}

function groupingPlaySet(string $gameKey, string $uuid, string $language = 'uz'): ContentSet
{
    $set = GameSetFactory::create(User::factory()->create(), $gameKey, ['title' => 'Hayvonlarni guruhlash', 'language' => $language]);
    $set->forceFill(['uuid' => $uuid, 'visibility' => GameContentService::VISIBILITY_PUBLIC])->save();
    Auth::logout();

    return $set->fresh();
}

it('keeps the grouping play fixture equal to the rendered screen', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $set = groupingPlaySet(GameContentService::GAME_GROUPING, '00000000-0000-4000-8000-000000000021');
    $projected = groupingPlaySet(GameContentService::GAME_MATCH_PAIRS, '00000000-0000-4000-8000-000000000022');

    $asset = MediaAsset::query()->create([
        'uuid' => '00000000-0000-4000-8000-000000000023',
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
        'disk' => 'local',
        'path' => 'games/answer.png',
        'mime_type' => 'image/png',
        'size' => 1024,
        'width' => 64,
        'height' => 64,
    ]);
    $item = ContentItem::query()->where('set_id', $projected->getKey())->orderBy('id')->firstOrFail();
    $item->forceFill(['answer_payload' => ['left' => ['type' => 'text'], 'right' => ['type' => 'image']]])->save();
    $item->options()->first()->forceFill(['text' => '', 'media_id' => $asset->getKey()])->save();
    Cache::flush();

    $contents = groupingPlayContents();
    $boards = [];
    $render = function (string $locale, ContentSet $from): string {
        $html = (string) $this->get('/'.$locale.'/games/grouping/'.$from->uuid)->assertOk()->getContent();

        expect($html)->not->toContain('group_key');

        return $html;
    };

    foreach (['uz', 'ru', 'en', 'de', 'es'] as $index => $locale) {
        $localized = $locale === 'uz'
            ? $set
            : groupingPlaySet(GameContentService::GAME_GROUPING, sprintf('00000000-0000-4000-8000-%012d', 30 + $index), $locale);
        $boards[$locale] = groupingPlayBoard($render($locale, $localized), $contents[$locale]);
    }

    $uz = $render('uz', $set);
    $ru = $render('ru', groupingPlaySet(GameContentService::GAME_GROUPING, '00000000-0000-4000-8000-000000000040', 'ru'));

    foreach (['uz_plain2' => $uz, 'uz_plain3' => $uz, 'ru_plain2' => $ru, 'ru_plain3' => $ru] as $board => $html) {
        $boards[$board] = groupingPlayBoard($html, $contents[$board]);
    }

    foreach (['uz_many', 'uz_long', 'uz_image', 'uz_three', 'uz_empty'] as $state) {
        $boards[$state] = groupingPlayBoard($uz, $contents[$state]);
    }

    $boards['uz_note'] = groupingPlayBoard($render('uz', $projected), $contents['uz_note']);

    guestQuotaConfig();

    foreach ([1, 2, 3] as $attempt) {
        guestQuotaStartArcadeRound($this)->assertOk();
    }

    $this->withHeader('User-Agent', 'Mozilla/5.0 Quota Test');
    $boards['uz_gate'] = groupingPlayBoard($render('uz', $set), $contents['uz_gate']);

    $fixture = ['entries' => groupingPlayViteEntries(), 'boards' => $boards];
    $path = base_path('tests/browser/support/grouping-play.fixture.json');

    if (getenv('GROUPING_PLAY_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    $stored = json_decode((string) file_get_contents($path), true);

    foreach ($boards as $key => $board) {
        expect((string) ($stored['boards'][$key] ?? ''))->toBe($board);
    }

    expect(array_keys($stored['boards']))->toBe(array_keys($boards))
        ->and($stored['entries'] ?? null)->toBe($fixture['entries'])
        ->and($fixture['entries'])->toContain('resources/js/grouping-game.js', 'resources/js/app.js')
        ->and($boards['uz'])->toContain('id="groupingGame"', 'data-boards', 'id="teamsWindow"', 'data-rules-start', 'id="cookieConsentBanner"', '</script>', 'game-bg-picker', 'data-settings-page', 'data-game-bg-value="mix"')
        ->and($boards['uz'])->not->toContain('data-guest-gate-dialog', 'data-game-projection-note')
        ->and($boards['uz_gate'])->toContain('data-guest-gate-dialog')
        ->and($boards['uz_note'])->toContain('data-game-projection-note');
});
