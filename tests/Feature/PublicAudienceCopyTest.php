<?php

use App\Support\Localization;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('answers the audience question without naming the class as the customer', function (string $locale, string $absent): void {
    expect(Localization::enabledLocales())->toContain($locale);

    $answer = (string) (trans('home.faq.items', [], $locale)['audience']['answer'] ?? '');

    expect($answer)->not->toBe('')
        ->and($answer)->not->toContain($absent);
})->with('audience_locales');

it('describes the platform to teachers in the home page meta description', function (string $locale, string $absent): void {
    $description = (string) (trans('seo.pages', [], $locale)['home']['description'] ?? '');

    expect($description)->not->toBe('')
        ->and($description)->not->toContain($absent);
})->with('audience_locales');

it('introduces the project to teachers on the about page', function (string $locale, string $absent): void {
    $intro = (string) trans('about.intro', [], $locale);

    expect($intro)->not->toBe('')
        ->and($intro)->not->toContain($absent);
})->with('audience_locales');

it('keeps the game keyword lists free of a children audience', function (string $locale, string $children): void {
    $pages = trans('seo.pages', [], $locale);

    foreach (['games_index', 'games_free_show'] as $page) {
        $keywords = (string) ($pages[$page]['keywords'] ?? '');

        expect($keywords)->not->toBe('')
            ->and($keywords)->not->toContain($children);
    }
})->with([
    'en' => ['en', 'kids'],
    'uz' => ['uz', 'bolalar'],
    'ru' => ['ru', 'дет'],
    'de' => ['de', 'Kinder'],
    'es' => ['es', 'niños'],
]);

it('serves the teacher-facing description as the rendered meta tag', function (): void {
    $this->get('/en')
        ->assertOk()
        ->assertSee('<meta name="description" content="'.e(trans('seo.pages', [], 'en')['home']['description']).'">', false)
        ->assertDontSee('name="description" content="EduGames.uz helps teachers and students', false);
});

dataset('audience_locales', [
    'en' => ['en', 'students'],
    'uz' => ['uz', "o'quvchilar"],
    'ru' => ['ru', 'ученик'],
    'de' => ['de', 'Schüler'],
    'es' => ['es', 'estudiantes'],
]);
