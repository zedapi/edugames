<?php

use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PlansSeeder::class);
});

it('renders the localized home main section and footer', function () {
    $this->get('/uz')
        ->assertOk()
        ->assertSee(__('home.hero.title'))
        ->assertSee(__('home.hero.badge'))
        ->assertSee(__('home.hero.material_cta'))
        ->assertSee(__('home.hero.games_cta'))
        ->assertSee(__('home.hero.description'))
        ->assertSee('EduGames.uz')
        ->assertSee('Maxfiylik siyosati')
        ->assertSee('Foydalanish shartlari')
        ->assertSee(__('legal.contact_email'))
        ->assertSee(__('home.footer.columns.platform.title'))
        ->assertSee(__('home.footer.columns.support.title'))
        ->assertSee(__('home.hero.reassurance'))
        ->assertSee(__('home.products.cards.quiz.title'))
        ->assertSee(__('home.how.steps.share.title'))
        ->assertSee(__('home.proof.items.reinforce.title'))
        ->assertSee(__('home.faq.items.audience.question'))
        ->assertSee(__('pricing.eyebrow'))
        ->assertSee('data-home-hero', false)
        ->assertSee(route('games.tug-of-war.demo.play', ['locale' => 'uz', 'slug' => 'math']), false)
        ->assertSee('flex min-w-0 items-center gap-3.5', false)
        ->assertSee('home-testimonial-track', false)
        ->assertSee(__('home.testimonials.items.ozodaxon.name'))
        ->assertSee('assets/free-games/flags/flags/uz.svg', false);
});

it('renders the homepage pricing section and aligned media rows', function () {
    $this->get('/uz')
        ->assertOk()
        ->assertSee(__('pricing.eyebrow'))
        ->assertSee(__('pricing.payments_title'))
        ->assertSee('flex min-w-0 items-center gap-3.5', false)
        ->assertSee('home-testimonial-marquee', false);
});

it('renders responsive, compact, drag-controlled homepage media', function () {
    $this->get('/uz')
        ->assertOk()
        // section headers stack on mobile, switch to a row from the sm breakpoint up
        ->assertSee('sm:flex-row sm:flex-wrap sm:items-center sm:justify-between', false)
        // compacted game cards use a shorter media aspect ratio
        ->assertSee('aspect-[16/10]', false)
        // compact one-row pricing grid is present
        ->assertSee('pricing-plan-grid', false)
        // testimonials expose the hooks the JS drag / auto-scroll controller binds to
        ->assertSee('data-home-testimonial-marquee', false)
        ->assertSee('data-home-testimonial-track', false);
});

it('renders the standalone pricing page with the standardized header', function () {
    $this->get('/uz/pricing')
        ->assertOk()
        ->assertSee(__('pricing.eyebrow'))
        ->assertSee('dashboard-page-title', false)
        ->assertSee('pricing-plan-grid', false);
});

it('defines one canonical homepage seo entry for every public locale', function () {
    foreach (['uz', 'ru', 'en', 'de', 'es'] as $locale) {
        $seoSource = file_get_contents(lang_path($locale.'/seo.php'));

        expect(substr_count($seoSource, "'home' => ["))->toBe(1);
    }
});

it('keeps homepage translation keys aligned across public locales', function () {
    $expected = array_keys(Arr::dot(require lang_path('uz/home.php')));
    sort($expected);

    foreach (['ru', 'en', 'de', 'es'] as $locale) {
        $actual = array_keys(Arr::dot(require lang_path($locale.'/home.php')));
        sort($actual);

        expect($actual)->toBe($expected);
    }
});

it('keeps the footer country flag fixed while the interface locale changes', function () {
    $this->get('/en')
        ->assertOk()
        ->assertSee('assets/free-games/flags/flags/gb.svg', false)
        ->assertSee('assets/free-games/flags/flags/uz.svg', false)
        ->assertSee('Uzbekistan');
});

it('renders localized hero copy for every public locale', function (string $path, string $text) {
    $this->get($path)
        ->assertOk()
        ->assertSee($text);
})->with([
    ['/en', 'Educational games and lesson materials platform for teachers'],
    ['/ru', 'Платформа обучающих игр и учебных материалов для учителей'],
    ['/de', 'Plattform für Lernspiele und Unterrichtsmaterialien für Lehrkräfte'],
    ['/es', 'Plataforma de juegos educativos y materiales de clase para docentes'],
]);

it('renders legal pages on standard English paths', function () {
    // Derived from the same config the page renders from, so a version bump does not
    // rot the assertion; asserted non-empty first so it can never pass vacuously.
    $privacyUpdated = \App\Support\LegalDocuments::updatedOn('privacy');
    $termsUpdated = \App\Support\LegalDocuments::updatedOn('terms');

    expect($privacyUpdated)->not->toBe('')
        ->and($termsUpdated)->not->toBe('');

    $this->get('/uz/privacy')
        ->assertOk()
        ->assertSee('Maxfiylik siyosati')
        ->assertSee($privacyUpdated)
        // O-112 replaced the withdrawal section with account deletion; the old title must not
        // come back, so the absence is asserted beside the new heading.
        ->assertSee("5. Hisobni o'chirish")
        ->assertDontSee('Rozilikni qaytarib olish');

    $this->get('/uz/terms')
        ->assertOk()
        ->assertSee('Foydalanish shartlari')
        ->assertSee($termsUpdated)
        ->assertSee('5. Pullik xizmatlar');
});

it('redirects non-localized legal paths to the active locale', function () {
    $this->withCookie('locale', 'uz')
        ->get('/privacy')
        ->assertRedirect('/uz/privacy');

    $this->withCookie('locale', 'uz')
        ->get('/maxfiylik-siyosati')
        ->assertNotFound();

    $this->get('/uz/maxfiylik-siyosati')
        ->assertNotFound();
});
