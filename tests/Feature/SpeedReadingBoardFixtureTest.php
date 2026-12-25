<?php

use App\Models\Plan;
use App\Models\ReadingPassage;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Games\GameSessionState;
use App\Services\Reading\ReadingPassageText;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * The reading screen's two dialogs are measured in a browser before a release, and the
 * markup they are measured on is this fixture: the shipped render of the board itself,
 * so a layout the Blade breaks cannot pass the browser spec. Only the board subtree is
 * stored — the document around it carries per-request tokens and asset tags whose
 * presence depends on what else ran in the process.
 *
 * Regenerate with SPEED_READING_FIXTURE_WRITE=1.
 */
uses(RefreshDatabase::class);

/**
 * @return list<string>
 */
function readingBoardViteEntries(): array
{
    // Derived from the layout and the view themselves: a hand-written list would keep
    // the harness green while the shipped page loaded a different set.
    $sources = [
        base_path('resources/views/layouts/fullscreen-layout.blade.php'),
        base_path('resources/views/pages/games/speed-reading-board.blade.php'),
    ];
    $entries = [];

    foreach ($sources as $source) {
        preg_match_all('/@vite\((\[[^\]]*\]|\x27[^\x27]*\x27)\)/', (string) file_get_contents($source), $matches);

        foreach ($matches[1] as $argument) {
            preg_match_all('/\x27([^\x27]+)\x27/', $argument, $names);

            foreach ($names[1] as $name) {
                // Only the entries this screen's own render pulls in.
                if (str_contains($name, 'materials/runtime')) {
                    continue;
                }

                $entries[] = $name;
            }
        }
    }

    return array_values(array_unique($entries));
}

function readingBoardSceneStyle(string $html, string $appUrl): string
{
    $marker = strpos($html, '--sread-scene-day');

    if ($marker === false) {
        return '';
    }

    $start = strrpos(substr($html, 0, $marker), '<style');
    $end = strpos($html, '</style>', $marker);

    if ($start === false || $end === false) {
        return '';
    }

    $style = substr($html, $start, $end + 8 - $start);
    $style = (string) preg_replace('/ nonce="[^"]*"/', ' nonce="harness"', $style);

    return str_replace($appUrl.'/', '/', $style);
}

function readingBoardConsent(string $html): string
{
    // The consent notice standing is the state a first-time visitor is in, and the state
    // the bottom-bar rules require the measurement to run in (retro-114). The partial
    // carries its own style and script, including the one that publishes the reserve the
    // action strip clears, so the whole of it is captured: from its root element to the
    // last line of its script.
    $marker = strpos($html, 'id="cookieConsentBanner"');

    if ($marker === false) {
        return '';
    }

    $start = strrpos(substr($html, 0, $marker), '<div');
    $tail = strpos($html, '--app-cookie-consent-reserve', $marker);

    if ($start === false || $tail === false) {
        return '';
    }

    $end = strpos($html, '</script>', $tail);

    if ($end === false) {
        return '';
    }

    $consent = substr($html, $start, $end + 9 - $start);

    return (string) preg_replace('/ nonce="[^"]*"/', ' nonce="harness"', $consent);
}

function readingBoardMarkup(string $html, string $appUrl): string
{
    // Cut the board out of the raw response. A DOM round-trip cannot be used: libxml
    // serializes void elements and Alpine's dotted attributes differently between
    // versions, so the fixture would depend on the machine that wrote it.
    $marker = strpos($html, 'class="sread-board"');

    if ($marker === false) {
        return '';
    }

    $start = strrpos(substr($html, 0, $marker), '<div');

    if ($start === false) {
        return '';
    }

    $depth = 0;
    $cursor = $start;
    $end = null;
    $length = strlen($html);

    while ($cursor < $length) {
        $nextOpen = strpos($html, '<div', $cursor);
        $nextClose = strpos($html, '</div>', $cursor);

        if ($nextClose === false) {
            break;
        }

        if ($nextOpen !== false && $nextOpen < $nextClose) {
            $depth++;
            $cursor = $nextOpen + 4;

            continue;
        }

        $depth--;
        $cursor = $nextClose + 6;

        if ($depth === 0) {
            $end = $cursor;

            break;
        }
    }

    if ($end === null) {
        return '';
    }

    $markup = substr($html, $start, $end - $start);
    // The CSP nonce is minted per request; nothing else inside the board varies.
    $markup = (string) preg_replace('/ nonce="[^"]*"/', ' nonce="harness"', $markup);
    // Routes and assets render against this environment's app URL, which CI does not
    // share, and the harness serves everything from its own origin anyway.
    $markup = str_replace([$appUrl.'/', str_replace('/', '\\/', $appUrl).'\\/'], ['/', '\\/'], $markup);

    return $markup;
}

it('keeps the reading board fixture equal to the rendered board', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $body = "Kuz keldi. Bog'da olmalar pishdi. Barglar sarg'ayib, yerga tushmoqda. Anvar va Malika buvisiga yordam berishadi.";

    $passage = ReadingPassage::query()->create([
        'public_id' => '00000000-0000-4000-8000-000000000001',
        'user_id' => null,
        'title' => 'Kuz keldi',
        'language' => 'uz',
        'grade_label' => '3-sinf',
        'body' => $body,
        'word_count' => ReadingPassageText::wordCount($body),
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ]);

    // Three locales: German and Russian carry the longest row labels the dialogs have to
    // fit, and Russian is the first to clip at 320px.
    $boards = [];
    $consents = [];
    $scene = '';

    foreach (['uz', 'de', 'ru'] as $locale) {
        $html = (string) $this->get('/'.$locale.'/games/speed-reading/'.$passage->public_id)->assertOk()->getContent();
        $boards[$locale] = readingBoardMarkup($html, url('/'));
        $scene = readingBoardSceneStyle($html, url('/'));
        $consents[$locale] = readingBoardConsent($html);
    }

    // The two hyphenated tokens are the classes the splitter keeps whole: one inside the
    // grapheme ceiling and one above it, both rendered as a single span.
    $splitBody = "Kvalifikatsiyalashtirish va transportchilarimizning mashqlari bog'da o'qildi."
        ." Bu ijtimoiy-iqtisodiy-madaniy va ijtimoiy-iqtisodiy-madaniy-ma'rifiy-huquqiy-siyosiy"
        ." so'zlar bir bo'lak bo'lib qoladi.";

    $split = ReadingPassage::query()->create([
        'public_id' => '00000000-0000-4000-8000-000000000002',
        'user_id' => null,
        'title' => 'Bo\'g\'inlarga ajratilgan matn',
        'language' => 'uz',
        'grade_label' => '1-sinf',
        'body' => $splitBody,
        'word_count' => ReadingPassageText::wordCount($splitBody),
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
        'syllable_split' => true,
    ]);

    // The read-aloud board is a fourth rendering: its pills, its stop control and its
    // review group are in the same two rows as the timer, and only a browser sees whether
    // they still fit a 320px phone.
    config()->set('speech.enabled', true);
    config()->set('speech.languages', ['uz']);
    config()->set('speech.socket_origin', 'https://speech.test-origin.uz');
    $this->seed(PlansSeeder::class);

    // A guest on a read-aloud passage sees the mode closed: the state most visitors meet.
    $boards['uz_locked'] = readingBoardMarkup(
        (string) $this->get('/uz/games/speed-reading/'.$passage->public_id)->assertOk()->getContent(),
        url('/'),
    );

    $reader = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $now = now();

    Subscription::query()->create([
        'user_id' => $reader->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'fixture',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonth()->endOfDay(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth()->endOfDay(),
    ]);

    foreach (['uz', 'de', 'ru', 'en', 'es'] as $locale) {
        $boards[$locale.'_read_aloud'] = readingBoardMarkup(
            (string) $this->actingAs($reader)->get('/'.$locale.'/games/speed-reading/'.$passage->public_id)->assertOk()->getContent(),
            url('/'),
        );
    }

    $boards['uz_syllables'] = readingBoardMarkup(
        (string) $this->get('/uz/games/speed-reading/'.$split->public_id)->assertOk()->getContent(),
        url('/'),
    );

    $longTitle = ReadingPassage::query()->create([
        'public_id' => '00000000-0000-4000-8000-000000000003',
        'user_id' => null,
        'title' => 'Kuzning so\'nggi kunlarida bobosi bilan bog\'ga borgan Anvarning unutilmas sarguzashtlari va do\'stlari haqida',
        'language' => 'uz',
        'grade_label' => '3-sinf',
        'body' => $body,
        'word_count' => ReadingPassageText::wordCount($body),
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ]);
    $state = app(GameSessionState::class);
    $state->putIn($state->userScope((int) $reader->getKey()), 'speech:day:'.now()->toDateString(), config('speech.daily_seconds_per_reader'), 3600);
    $boards['uz_spent_long_title'] = readingBoardMarkup(
        (string) $this->actingAs($reader)->get('/uz/games/speed-reading/'.$longTitle->public_id)->assertOk()->getContent(),
        url('/'),
    );

    $fixture = [
        'entries' => readingBoardViteEntries(),
        'scene' => $scene,
        'consents' => $consents,
        'boards' => $boards,
    ];

    $path = base_path('tests/browser/support/speed-reading-board.fixture.json');

    if (getenv('SPEED_READING_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    $stored = json_decode((string) file_get_contents($path), true);

    // Compared as strings, so a mismatch prints the differing markup rather than
    // "two arrays are identical".
    expect((string) ($stored['boards']['uz'] ?? ''))->toBe($boards['uz'])
        ->and((string) ($stored['boards']['de'] ?? ''))->toBe($boards['de'])
        ->and((string) ($stored['boards']['uz_syllables'] ?? ''))->toBe($boards['uz_syllables'])
        ->and((string) ($stored['boards']['uz_read_aloud'] ?? ''))->toBe($boards['uz_read_aloud'])
        ->and((string) ($stored['boards']['uz_locked'] ?? ''))->toBe($boards['uz_locked'])
        ->and((string) ($stored['boards']['uz_spent_long_title'] ?? ''))->toBe($boards['uz_spent_long_title'])
        ->and((string) ($stored['boards']['de_read_aloud'] ?? ''))->toBe($boards['de_read_aloud'])
        ->and((string) ($stored['boards']['ru'] ?? ''))->toBe($boards['ru'])
        ->and((string) ($stored['boards']['ru_read_aloud'] ?? ''))->toBe($boards['ru_read_aloud'])
        ->and((string) ($stored['boards']['en_read_aloud'] ?? ''))->toBe($boards['en_read_aloud'])
        ->and((string) ($stored['boards']['es_read_aloud'] ?? ''))->toBe($boards['es_read_aloud'])
        ->and($stored['entries'] ?? null)->toBe($fixture['entries'])
        ->and((string) ($stored['scene'] ?? ''))->toBe($scene)
        ->and((string) ($stored['consents']['uz'] ?? ''))->toBe($consents['uz'])
        ->and((string) ($stored['consents']['de'] ?? ''))->toBe($consents['de'])
        ->and((string) ($stored['consents']['ru'] ?? ''))->toBe($consents['ru'])
        // the harness loads what the shipped page loads
        ->and($fixture['entries'])->toContain('resources/js/speed-reading.js')
        ->and($fixture['entries'])->toContain('resources/js/app.js');

    // The scene is the page's own media: the browser pass counts bytes against the
    // budget, and it can only do that if the harness carries the shipped declarations.
    expect($scene)->toContain('images/games/speed-reading/scene-day.webp')
        ->toContain('images/games/speed-reading/scene-night.webp')
        ->toContain('images/games/speed-reading/scene-day-portrait.webp')
        ->toContain('images/games/speed-reading/scene-night-portrait.webp')
        ->toContain('orientation: portrait');

    // The strip clears the notice, so the harness that measures the scene against the
    // strip needs the notice itself, with the script that publishes the reserve.
    expect($consents['uz'])->toContain('id="cookieConsentBanner"')
        ->toContain('--app-cookie-consent-reserve')
        ->toContain('</script>');

    expect($boards['uz'])->toContain('game-setup__body')
        ->toContain('id="speedReadingResult"')
        ->toContain('sread-word');

    expect($boards['uz_syllables'])->toContain('sread-syllable')
        ->toContain('>Kva</span>')
        ->toContain('>ijtimoiy-iqtisodiy-madaniy</span>')
        ->toContain('>ijtimoiy-iqtisodiy-madaniy-ma&#039;rifiy-huquqiy-siyosiy</span>');
});
