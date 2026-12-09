<?php

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Materials\SavedMaterialService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    if (! is_string(env('PRESENTATION_DECK_FIXTURE_DIR')) || env('PRESENTATION_DECK_FIXTURE_DIR') === '') {
        $this->markTestSkipped('Renders the deck-workspace browser fixtures only for tests/browser/presentation-deck.');
    }

    $this->seed(PlansSeeder::class);
    require_once app_path('Services/Presentation/DeckEngine.php');
});

function pdfLong(int $length): string
{
    return trim(mb_substr(str_repeat('Fotosintez jarayoni ', 40), 0, $length));
}

/** The longest content the request validator accepts, so a print fit is measured on a real sheet. */
function pdfSlides(string $closingTitle): array
{
    $layouts = [
        fn (): array => ['layout' => 'goals', 'title' => pdfLong(220), 'kicker' => pdfLong(120), 'items' => array_fill(0, 6, pdfLong(220))],
        fn (): array => ['layout' => 'bullets', 'title' => pdfLong(220), 'lead' => pdfLong(320), 'items' => array_fill(0, 6, pdfLong(240))],
        fn (): array => ['layout' => 'table', 'title' => pdfLong(220), 'lead' => pdfLong(320), 'columns' => ['Nom', 'Qiymat', 'Izoh'], 'rows' => array_fill(0, 8, [pdfLong(180), pdfLong(180), pdfLong(180)]), 'note' => pdfLong(260)],
        fn (): array => ['layout' => 'quiz', 'title' => pdfLong(220), 'questions' => array_map(fn (int $q): array => [
            'question' => pdfLong(280),
            'options' => array_map(fn (int $o): string => $q.$o.' '.pdfLong(120), range(0, 3)),
            'answer' => $q.'0 '.pdfLong(120),
            'explanation' => pdfLong(320),
        ], range(0, 4))],
        fn (): array => ['layout' => 'steps', 'title' => pdfLong(220), 'steps' => array_fill(0, 6, pdfLong(250)), 'task' => pdfLong(300), 'result' => pdfLong(300)],
        fn (): array => ['layout' => 'summary', 'title' => pdfLong(220), 'points' => array_fill(0, 6, pdfLong(240))],
    ];

    $slides = [['layout' => 'title', 'id' => 's1', 'kicker' => pdfLong(120), 'title' => pdfLong(220), 'subtitle' => pdfLong(320), 'note' => pdfLong(500)]];

    foreach (range(0, 12) as $index) {
        $slides[] = ['id' => 's'.($index + 2)] + $layouts[$index % count($layouts)]();
    }

    $slides[] = ['layout' => 'closing', 'id' => 's15', 'title' => $closingTitle, 'subtitle' => pdfLong(320), 'homework' => array_fill(0, 3, pdfLong(240))];

    return $slides;
}

function pdfWrite(string $name, User $user, string $lang, array $slides, int $count = 15): void
{
    $input = deck_normalize_request(['topic' => 'Fotosintez', 'lang' => $lang, 'slide_count' => $count]);
    $envelope = deck_build_envelope($input, deck_normalize_slides(['slides' => $slides], $input), microtime(true));

    $saved = app(SavedMaterialService::class)->save(
        $user,
        'presentation',
        (string) $envelope['title'],
        ['version' => 1, 'data' => $envelope],
        null,
        ['visibility' => 'private', 'status' => 'draft'],
    );

    $dir = (string) env('PRESENTATION_DECK_FIXTURE_DIR');
    File::ensureDirectoryExists($dir);
    File::put($dir.'/'.$name.'.html', (string) test()->actingAs($user)->get('/uz/materials/presentation/'.$saved->uuid)->assertOk()->getContent());
}

it('renders the deck workspace for the longest accepted content and for four scripts', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    Subscription::query()->create([
        'user_id' => $user->getKey(), 'plan_id' => $plan->getKey(), 'status' => 'active', 'source' => 'test',
        'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subDay(), 'current_period_ends_at' => now()->addMonth(),
    ]);

    pdfWrite('deck-long', $user, 'ru', pdfSlides('Спасибо за внимание!'));

    foreach (['ru' => 'Спасибо за внимание!', 'zh' => '谢谢大家的聆听', 'ar' => 'شكرا لاصغائكم', 'hi' => 'आपके ध्यान के लिए धन्यवाद'] as $lang => $closing) {
        pdfWrite('deck-'.$lang, $user, $lang, [
            ['layout' => 'title', 'id' => 's1', 'title' => $closing, 'subtitle' => $closing],
            ['layout' => 'goals', 'id' => 's2', 'title' => $closing, 'items' => [$closing, $closing]],
            ['layout' => 'bullets', 'id' => 's3', 'title' => $closing, 'items' => [$closing, $closing]],
            ['layout' => 'summary', 'id' => 's4', 'title' => $closing, 'points' => [$closing, $closing]],
            ['layout' => 'steps', 'id' => 's5', 'title' => $closing, 'steps' => [$closing, $closing, $closing]],
            ['layout' => 'closing', 'id' => 's6', 'title' => $closing, 'subtitle' => $closing, 'homework' => [$closing, $closing]],
        ], 6);
    }

    expect(File::exists(env('PRESENTATION_DECK_FIXTURE_DIR').'/deck-long.html'))->toBeTrue();
});
