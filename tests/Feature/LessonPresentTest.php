<?php

use App\Models\Lesson;
use App\Models\User;
use App\Services\Lessons\LessonAccess;
use App\Support\MixedOrder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\Support\MarkedLesson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.lessons.enabled', true);
    config()->set('edugames.lessons.open_slides', 4);
    config()->set('edugames.seo.index', true);
});

function presentedWith(bool $full): void
{
    app()->instance(LessonAccess::class, new class($full) extends LessonAccess
    {
        public function __construct(private readonly bool $full) {}

        public function hasFull(?User $user): bool
        {
            return $this->full;
        }
    });
}

function presentedPage(string $slug): string
{
    return (string) test()->get("/uz/lessons/{$slug}/present")->assertOk()->getContent();
}

function presentedText(string $html): string
{
    $html = (string) preg_replace('/(nonce|name="_token" value)="[^"]*"/', '', $html);

    return html_entity_decode(str_replace(['<b class="ls-calc">', '<span class="ls-nw">', '</b>', '</span>'], '', $html), ENT_QUOTES);
}

function presentedNumbers(string $text): array
{
    return array_values(array_filter(MarkedLesson::NUMBERS, fn (int $number): bool => preg_match('/(?<![\w.#-])'.$number.'(?![\w.%-])/', $text) === 1));
}

dataset('marked lessons', [
    'sums' => [fn (): array => MarkedLesson::sums()],
    'words' => [fn (): array => MarkedLesson::words()],
]);

it('sends a closed slide only as a number', function (array $document): void {
    MarkedLesson::store($document);
    $closed = MarkedLesson::closed($document, 4);
    $guest = presentedPage($document['slug']);
    $signed = (string) $this->actingAs(User::factory()->create(['email_verified_at' => now()]))->get("/uz/lessons/{$document['slug']}/present")->assertOk()->getContent();

    expect(count($closed))->toBeGreaterThan(60);

    foreach ([$guest, $signed] as $html) {
        $text = presentedText($html);
        $leaked = array_filter($closed, fn (string $value): bool => str_contains($text, str_replace('`', '', $value)));

        expect(array_values($leaked))->toBe([])
            ->and(presentedNumbers($text))->toBe([])
            ->and(substr_count($html, 'data-slide="'))->toBe(5)
            ->and($text)->toContain('Yana '.(count($document['slides']) - 4).' ta slayd')
            ->toContain('Dars davom etadi')
            ->not->toContain('lesson-plan"');
    }

    expect($guest)->toContain(route('login', ['locale' => 'uz']).'"')
        ->and($guest)->toContain(route('pricing.index', ['locale' => 'uz']).'"')
        ->and($signed)->not->toContain('class="ls-login"');
})->with('marked lessons');

it('shows every marker of the lesson to a person with full access', function (array $document): void {
    presentedWith(true);
    MarkedLesson::store($document);
    $text = presentedText(presentedPage($document['slug']));
    $codes = '/\Azq-/';
    $missing = array_filter(MarkedLesson::closed($document, 0), fn (string $value): bool => preg_match($codes, $value) !== 1 && ! str_contains($text, str_replace('`', '', $value)));

    expect(array_values($missing))->toBe([])
        ->and($text)->not->toContain('Dars davom etadi')
        ->and(substr_count($text, 'data-slide="'))->toBe(count($document['slides']));
})->with('marked lessons');

it('gives the page only the open part of the lesson', function (): void {
    $document = MarkedLesson::sums();
    MarkedLesson::store($document);

    $this->get('/uz/lessons/belgili-sonlar/present')->assertViewHas('lesson', fn (Lesson $lesson): bool => $lesson->document['slides'] === array_slice($document['slides'], 0, 4)
        && array_keys($lesson->document['art']) === ['zq-cover', 'zq-table', 'zq-path']);
});

it('shows the numbers of a scene only to a person with full access', function (): void {
    presentedWith(true);
    MarkedLesson::store(MarkedLesson::sums());

    expect(presentedNumbers(presentedText(presentedPage('belgili-sonlar'))))->toBe(MarkedLesson::NUMBERS);
});

it('takes the picture of the closed part from an open slide', function (): void {
    config()->set('edugames.lessons.open_slides', 1);
    $document = MarkedLesson::sums();
    MarkedLesson::store($document);
    $text = presentedText(presentedPage('belgili-sonlar'));

    expect(array_values(array_filter(MarkedLesson::closed($document, 1), fn (string $value): bool => str_contains($text, str_replace('`', '', $value)))))->toBe([])
        ->and(substr_count($text, 'orchard-cover-v1.webp'))->toBe(2);
});

it('keeps the notes and the plan from a person without access even when every slide is open', function (bool $full): void {
    config()->set('edugames.lessons.open_slides', 8);
    $document = MarkedLesson::sums();
    $document['slides'] = array_slice($document['slides'], 0, 8);
    MarkedLesson::store($document);
    presentedWith($full);
    $page = presentedPage('belgili-sonlar');

    expect(substr_count($page, 'data-slide='))->toBe(8)
        ->and(str_contains($page, 'class="lesson-plan"'))->toBe($full)
        ->and(str_contains($page, 'data-print="plan"'))->toBe($full)
        ->and(str_contains($page, 'Eslatma'))->toBe($full);
})->with(['without access' => [false], 'with access' => [true]]);

it('keeps the whole lesson out of every shared cache', function (): void {
    MarkedLesson::store(MarkedLesson::sums());
    presentedWith(true);
    $whole = $this->get('/uz/lessons/belgili-sonlar/present')->assertOk()->headers->get('Cache-Control');
    presentedWith(false);
    $open = $this->get('/uz/lessons/belgili-sonlar/present')->assertOk()->headers->get('Cache-Control');

    expect($whole)->toContain('private')->toContain('no-store')
        ->and($open)->not->toContain('no-store');
});

it('leads search engines to the lesson page', function (): void {
    MarkedLesson::store(MarkedLesson::sums());
    $html = presentedPage('belgili-sonlar');

    expect($html)->toContain('<meta name="robots" content="noindex, follow">')
        ->toMatch('#<link rel="canonical" href="[^"]+/uz/lessons/belgili-sonlar">#')
        ->not->toContain('hreflang=')
        ->not->toContain('application/ld+json');
});

it('shows a draft only to a content administrator and says that it is one', function (): void {
    MarkedLesson::store(MarkedLesson::sums(), ['status' => Lesson::STATUS_DRAFT, 'published_at' => null]);

    $this->get('/uz/lessons/belgili-sonlar/present')->assertNotFound();
    $this->actingAs(User::factory()->create(['email_verified_at' => now()]))->get('/uz/lessons/belgili-sonlar/present')->assertNotFound();

    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create(['email_verified_at' => now()]);
    $admin->givePermissionTo(config('admin.permissions.content_manage'));

    $this->actingAs($admin)->get('/uz/lessons/belgili-sonlar/present')->assertOk()
        ->assertSee('<strong class="lesson-draft">Qoralama</strong>', false)
        ->assertSee('content="noindex, nofollow"', false);
});

it('has no draft label on a published lesson', function (): void {
    MarkedLesson::store(MarkedLesson::sums());

    expect(presentedPage('belgili-sonlar'))->not->toContain('Qoralama');
});

it('answers 404 in another language, for an unknown or withdrawn lesson and while the section is closed', function (): void {
    $lesson = MarkedLesson::store(MarkedLesson::sums());

    foreach (['en', 'ru', 'de', 'es'] as $locale) {
        $this->get("/{$locale}/lessons/belgili-sonlar/present")->assertNotFound();
    }

    $this->get('/uz/lessons/boshqa-dars/present')->assertNotFound();
    $lesson->update(['status' => Lesson::STATUS_WITHDRAWN]);
    $this->get('/uz/lessons/belgili-sonlar/present')->assertNotFound();
    $lesson->update(['status' => Lesson::STATUS_PUBLISHED]);
    $this->get('/uz/lessons/belgili-sonlar/present')->assertOk();
    config()->set('edugames.lessons.enabled', false);
    $this->get('/uz/lessons/belgili-sonlar/present')->assertNotFound();
});

it('remembers the lesson for a guest who signs in from it', function (): void {
    MarkedLesson::store(MarkedLesson::sums());

    $this->withHeader('Sec-Fetch-Site', 'same-origin')->get('/uz/lessons/belgili-sonlar/present')
        ->assertSessionHas('url.intended', url('/uz/lessons/belgili-sonlar/present'));
});

it('sends the sorting tasks unsolved', function (): void {
    presentedWith(true);
    MarkedLesson::store(MarkedLesson::words());
    $html = presentedPage('belgili-sozlar');
    preg_match('#<ol class="ls-pairs".*?</ol>#s', $html, $pairs);
    preg_match_all('/data-piece="(\d)".*?data-place="(\d)"/s', $pairs[0], $rows, PREG_SET_ORDER);

    expect($rows)->toHaveCount(3);

    foreach ($rows as [, $piece, $place]) {
        expect($place)->not->toBe($piece);
    }

    expect(substr_count($html, '<div class="ls-basket">'))->toBe(2)
        ->and($html)->toContain('</button><div></div></div>')
        ->and(substr_count($html, '<span class="ls-hole"></span>'))->toBe(3)
        ->and(substr_count($html, '<p class="ls-why" hidden>'))->toBe(3);
});

it('names the game without a number of questions when its set is not on this host', function (): void {
    presentedWith(true);
    MarkedLesson::store(MarkedLesson::sums());
    $html = presentedPage('belgili-sonlar');

    expect($html)->toMatch('#<a class="ls-go" href="[^"]+/uz/games/tug-of-war/[^"]+" target="_blank" rel="noopener">O&\#039;yinni boshlash</a>#')
        ->not->toContain('11 ta savol');
});

it('hides the waiting slides before the first of them is read', function (): void {
    MarkedLesson::store(MarkedLesson::sums());
    $html = presentedPage('belgili-sonlar');

    expect(strpos($html, "classList.add('lesson-live')"))->toBeInt()->toBeLessThan(strpos($html, 'data-slide="1"'));
});

it('draws one slide in any page without the presenter', function (): void {
    $lesson = MarkedLesson::store(MarkedLesson::words());
    $slide = $lesson->document['slides'][0];
    $html = Blade::render('<x-lessons.slide :lesson="$lesson" :slide="$slide" :number="$number" />', ['lesson' => $lesson, 'slide' => $slide, 'number' => 1]);

    expect($html)->toContain('data-slide="1"')
        ->toContain('<h2 class="ls-title"')
        ->not->toContain('<h1')
        ->not->toContain('<script');
});

it('writes the answers of the lesson plan as plain sentences', function (): void {
    presentedWith(true);
    $document = MarkedLesson::words();
    $document['slides'][11] = [...$document['slides'][11], 'right' => 'Iliq havo.', 'why' => 'Boshqa harf.'];
    $document['slides'][7]['items'][0]['text'] = 'Ayvon keng.';
    $document['slides'][14]['homework'] = ["Matnni o'qing.", 'Rasm chizing.'];
    MarkedLesson::store($document);
    $plan = strip_tags(presentedText((string) strstr(presentedPage('belgili-sozlar'), '<article class="lesson-plan">')));

    expect($plan)->toContain('Iliq havo. Boshqa harf.')
        ->toMatch('/Kim yoki nima zq\d+: Ayvon keng; shamol zq\d+/')
        ->toContain("Matnni o'qing; Rasm chizing")
        ->toContain('Eslatma')
        ->not->toMatch('/\.\s*[.,;]/');
});

it('writes into the lesson plan everything a closed book needs: goals, reading, rules and steps', function (array $document): void {
    presentedWith(true);
    MarkedLesson::store($document);
    $plan = strip_tags(presentedText((string) strstr(presentedPage($document['slug']), '<article class="lesson-plan">')));
    $missing = [];

    foreach ($document['slides'] as $slide) {
        $texts = [$slide['math'] ?? '', $slide['example'] ?? '', ...($slide['lines'] ?? []), ...array_filter($slide['items'] ?? [], 'is_string')];

        foreach ($slide['steps'] ?? [] as $step) {
            array_push($texts, $step['text'], $step['math'] ?? '', $step['example'] ?? '');
        }

        array_push($missing, ...array_filter($texts, fn (string $text): bool => ! str_contains($plan, str_replace('`', '', $text))));
    }

    expect($missing)->toBe([]);
})->with('marked lessons');

it('escapes the text of a lesson', function (): void {
    $document = MarkedLesson::words();
    $document['slides'][0]['text'] = '2 < 5 & "x" `3 < 4`';
    MarkedLesson::store($document);

    expect(presentedPage('belgili-sozlar'))->toContain('2 &lt; 5 &amp; &quot;x&quot; <b class="ls-calc">3 &lt; 4</b>');
});

it('mixes the same way each time and never leaves an item in its own place', function (): void {
    foreach (range(2, 8) as $count) {
        foreach (range(1, 400) as $number) {
            $order = MixedOrder::of($count, "slayd-{$number}");
            $sorted = $order;
            sort($sorted);

            expect($sorted)->toBe(range(0, $count - 1))
                ->and(array_filter($order, fn (int $item, int $place): bool => $item === $place, ARRAY_FILTER_USE_BOTH))->toBe([]);
        }
    }

    expect(MixedOrder::of(6, 'tartib'))->toBe(MixedOrder::of(6, 'tartib'));
});
