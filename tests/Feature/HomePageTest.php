<?php

use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PlansSeeder::class);
});

it('renders the public home product discovery flow and footer', function () {
    $this->get('/uz')
        ->assertOk()
        ->assertSee('class="app-header', false)
        ->assertSee(__('home.footer.columns.legal.title'))
        ->assertSee(__('home.hero.title'))
        ->assertSee(__('home.hero.badge'))
        ->assertSee('id="sidebar"', false)
        ->assertSee(__('home.hero.material_cta'))
        ->assertSee(__('home.hero.games_cta'))
        ->assertSee(__('home.products.title'))
        ->assertSee(__('home.how.title'))
        ->assertSee(__('home.products.cards.videos.title'))
        ->assertSee(__('home.products.cards.blog.title'))
        ->assertSee(__('home.products.cards.faq.title'))
        ->assertSee(__('home.proof.title'))
        ->assertSee(__('home.faq.title'))
        ->assertSee(__('pricing.eyebrow'))
        ->assertSee('flex min-w-0 items-center gap-3.5', false)
        ->assertSee('home-testimonial-marquee', false)
        ->assertSee(__('home.testimonials.items.nazokat.name'))
        ->assertSee(__('home.final_cta.title'));
});

it('redirects the root url to the uz locale when no language signal exists', function () {
    $this->withHeaders(['Accept-Language' => ''])
        ->get('/')
        ->assertRedirect('/uz');
});

it('redirects the root url using the visitor language signal', function () {
    $this->withHeaders(['Accept-Language' => 'ru'])
        ->get('/')
        ->assertRedirect('/ru');
});

it('uses forwarded https origin for canonical urls', function () {
    $this->withServerVariables([
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_X_FORWARDED_FOR' => '198.51.100.10',
        'HTTP_X_FORWARDED_HOST' => 'demo.ngrok-free.dev',
        'HTTP_X_FORWARDED_PORT' => '443',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ])
        ->get('/ru')
        ->assertOk()
        ->assertSee('https://demo.ngrok-free.dev/ru', false);
});
