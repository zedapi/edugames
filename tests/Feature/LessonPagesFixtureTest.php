<?php

use App\Models\Lesson;
use App\Models\User;
use App\Services\Lessons\LessonCatalog;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Tests\Support\ListedLesson;

uses(RefreshDatabase::class);

const LESSON_PAGES_SLIDE_DOUBLE = '<style>.slide-double{--u:calc(100cqw/1600);position:relative;height:calc(900*var(--u));background:#cfe6ff;color:#14183a}'
    .'.slide-double img{width:100%;height:100%;object-fit:cover}'
    .'.slide-double div{position:absolute;left:6%;top:12%;width:44%;overflow:hidden;border-radius:calc(34*var(--u));background:#fffdf6}'
    .'.slide-double h3{padding:calc(17*var(--u)) calc(38*var(--u));background:#2340e6;color:#fff;font-size:calc(48*var(--u));font-weight:700}'
    .'.slide-double p{padding:calc(30*var(--u)) calc(38*var(--u));font-size:calc(44*var(--u))}'
    .'@media(max-width:639.98px){.slide-double{height:auto}.slide-double img{height:auto}.slide-double div{position:static;width:auto;margin:12px;border-radius:16px}'
    .'.slide-double h3{padding:10px 16px;font-size:20px}.slide-double p{padding:14px 16px 18px;font-size:18px}}</style>';

function lessonPagesFixtureCut(string $html, string $opening): string
{
    $start = strpos($html, $opening);

    if ($start === false) {
        return '';
    }

    $depth = 0;
    $cursor = $start;

    while (preg_match('#<div[\s>]|</div>#', $html, $match, PREG_OFFSET_CAPTURE, $cursor) === 1) {
        $depth += str_starts_with($match[0][0], '</') ? -1 : 1;
        $cursor = $match[0][1] + strlen($match[0][0]);

        if ($depth === 0) {
            return substr($html, $start, $cursor - $start);
        }
    }

    return '';
}

function lessonPagesFixtureClean(string $markup): string
{
    $url = url('/');
    $markup = (string) preg_replace('/ nonce="[^"]*"/', ' nonce="harness"', $markup);
    $markup = (string) preg_replace('/(name="_token" value=")[^"]*"/', '$1harness"', $markup);

    return str_replace([$url.'/', str_replace('/', '\\/', $url).'\\/'], ['/', '\\/'], $markup);
}

function lessonPagesFixtureConsent(string $html): string
{
    $marker = (int) strpos($html, 'id="cookieConsentBanner"');
    $start = (int) strrpos(substr($html, 0, $marker), '<div');
    $end = (int) strpos($html, '</script>', (int) strpos($html, '--app-cookie-consent-reserve', $marker));

    return substr($html, $start, $end + 9 - $start);
}

function lessonPagesFixtureTheme(string $html): string
{
    preg_match_all('#<script\b[^>]*>(?:(?!</script>).)*?</script>#s', $html, $scripts);

    return collect($scripts[0])->first(fn (string $script): bool => str_contains($script, 'edugames:theme'), '');
}

it('keeps the lesson page fixture equal to the rendered pages', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $this->travelTo(CarbonImmutable::parse('2026-12-27 12:00:00'));
    config()->set('edugames.lessons.enabled', true);
    View::getFinder()->prependLocation(base_path('tests/Support/views'));

    $render = fn (string $path): string => (string) $this->get('/uz/lessons'.$path)->assertOk()->getContent();
    $page = '<div class="lessons-page">';
    $pages = [];

    ListedLesson::twelve();
    $shell = $render('');
    $pages['twelve'] = $shell;
    $pages['grade'] = $render('?grade=2');
    $pages['pair'] = $render('?grade=2&subject=ona_tili');
    $pages['last-grade'] = $render('?grade=4&subject=oqish_savodxonligi');
    $pages['empty'] = $render('?grade=9');
    $pages['lesson'] = $render('/sinov-3');

    Lesson::query()->where('slug', 'sinov-2')->update(['title' => 'Bolalarnieruvchanlikkaundaymizmi']);
    Lesson::query()->where('slug', 'sinov-1')->update(['title' => "O'nlikdan o'tib katta son topamiz"]);
    ListedLesson::create('rasmsiz', ['title' => 'Rasmi yo\'q sinov darsi', 'published_at' => now()->subYear()], 1, 'oqish_savodxonligi', null);
    $pages['hard'] = $render('');
    $pages['hard-lesson'] = $render('/sinov-2');
    $pages['picture-gone'] = $render('/rasmsiz');

    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create(['email_verified_at' => now()]);
    $admin->givePermissionTo(config('admin.permissions.content_manage'));
    $this->actingAs($admin);
    ListedLesson::create('qoralama', ['title' => 'Tugallanmagan sinov darsi', 'status' => Lesson::STATUS_DRAFT, 'published_at' => null], 1);
    $pages['draft'] = $render('');
    $pages['full'] = $render('/sinov-3');
    auth()->logout();

    DB::table('lessons')->where('slug', '!=', 'sinov-3')->update(['status' => Lesson::STATUS_WITHDRAWN]);
    app(LessonCatalog::class)->forgetPublishedCount();
    $pages['one'] = $render('');
    $pages['alone'] = $render('/sinov-3');

    $frame = str_replace(
        ['<div class="app-shell ', lessonPagesFixtureCut($shell, $page)],
        ['<div x-data x-init="$store.sidebar.init(); window.__syncAppChromeMetrics?.();" class="app-shell ', '__PAGE__'],
        lessonPagesFixtureCut($shell, '<div class="app-shell '),
    );
    $fixture = [
        'entries' => ['resources/css/app.css', 'resources/css/lessons-page.css', 'resources/js/app.js'],
        'scene' => lessonPagesFixtureClean(lessonPagesFixtureTheme($shell)).LESSON_PAGES_SLIDE_DOUBLE,
        'frame' => lessonPagesFixtureClean(lessonPagesFixtureConsent($shell).$frame),
        'pages' => array_map(fn (string $html): string => lessonPagesFixtureClean(lessonPagesFixtureCut($html, $page)), $pages),
    ];
    $path = base_path('tests/browser/support/lesson-pages.fixture.json');

    if (getenv('LESSON_PAGES_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    $stored = json_decode((string) file_get_contents($path), true);

    expect($stored['pages'])->toBe($fixture['pages'])
        ->and($stored['entries'])->toBe($fixture['entries'])
        ->and($stored['scene'])->toBe($fixture['scene'])
        ->and($stored['frame'])->toContain('__PAGE__')->toContain('app-sidebar')->toContain('mobile-bottom-nav')
        ->toContain('id="cookieConsentBanner"')->toContain('href="/uz/lessons"')
        ->and(array_filter($fixture['pages'], fn (string $markup): bool => $markup === ''))->toBe([]);
});
