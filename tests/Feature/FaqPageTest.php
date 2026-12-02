<?php

use App\Services\Support\Ai\AiSupportKnowledge;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('serves the questions page in every locale with its answers and FAQ schema', function (string $locale): void {
    $response = $this->get('/'.$locale.'/faq');

    $response->assertOk()
        ->assertSee(__('faq.title', [], $locale))
        ->assertSee(__('faq.sections.account.items.password.question', [], $locale))
        ->assertSee(__('faq.sections.account.items.password.answer', [], $locale))
        ->assertSee(__('faq.sections.billing.items.refund.question', [], $locale))
        ->assertSee(__('home.faq.items.audience.question', [], $locale))
        ->assertSee(__('games.hub_faq.items.own_set.question', [], $locale))
        ->assertSee('"@type":"FAQPage"', false)
        ->assertSee(__('seo.pages.faq_show.description', [], $locale));
})->with(['uz', 'ru', 'en', 'de', 'es']);

it('lists the questions page in the sitemap and links it from the home page', function (): void {
    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertSee('/uz/faq', false);

    $this->get('/uz')
        ->assertOk()
        ->assertSee('/uz/faq', false);
});

it('carries every published question into the assistant knowledge', function (): void {
    foreach (AiSupportKnowledge::LOCALES as $locale) {
        $registry = app(AiSupportKnowledge::class)->current($locale)->registry;

        expect($registry)->toHaveKeys([
            'faq.account.password',
            'faq.account.email',
            'faq.content.materials',
            'faq.billing.payment_methods',
            'faq.support.contact',
        ]);
    }
});
