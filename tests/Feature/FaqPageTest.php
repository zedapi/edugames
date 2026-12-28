<?php

use App\Models\User;
use App\Models\VideoLesson;
use App\Services\Support\Ai\AiSupportKnowledge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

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

it('answers about video lessons only in a language that has one', function (): void {
    $question = fn (string $locale): string => __('faq.sections.content.items.videos.question', [], $locale);
    $title = fn (string $locale): string => __('faq.sections.content.title', [], $locale);

    foreach (['uz', 'ru', 'en', 'de', 'es'] as $locale) {
        $this->get('/'.$locale.'/faq')->assertOk()
            ->assertDontSee($question($locale))
            ->assertDontSee($title($locale))
            ->assertSee(__('faq.sections.content.title_without_videos', [], $locale));
    }

    VideoLesson::query()->create([
        'public_id' => (string) Str::ulid(),
        'creator_id' => User::factory()->create()->getKey(),
        'locale' => 'uz',
        'title' => 'Arqon tortish',
        'slug' => 'arqon-tortish',
        'description' => 'Sinov',
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'youtube_id' => 'dQw4w9WgXcQ',
        'sort_order' => 1,
        'is_published' => true,
        'published_at' => now()->subMinute(),
    ]);
    app()->forgetScopedInstances();

    $this->get('/uz/faq')->assertOk()->assertSee($question('uz'))->assertSee($title('uz'));
    $this->get('/ru/faq')->assertOk()->assertDontSee($question('ru'));
});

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
