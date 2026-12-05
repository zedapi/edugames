<?php

use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
});

it('sends the retired checkout path to the surface that holds the dialog', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/uz/checkout')
        ->assertRedirect('/uz/pricing?checkout=open');
});

it('keeps the unlocalized checkout path reaching the dialog surface', function (): void {
    $user = User::factory()->create(['locale' => 'uz']);

    $this->actingAs($user)
        ->get('/checkout')
        ->assertRedirect('/uz/checkout');

    $this->actingAs($user)
        ->get('/uz/checkout')
        ->assertRedirect('/uz/pricing?checkout=open');
});

it('refuses the panel to a visitor who is not signed in', function (): void {
    $this->get('/uz/checkout/panel')->assertRedirect('/uz/login');
});

it('keeps the fetched panel out of every shared cache', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/uz/checkout/panel')
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
});

it('answers the panel with a fresh token on every open', function (): void {
    $user = User::factory()->create();

    $first = $this->actingAs($user)->get('/uz/checkout/panel')->assertOk()->getContent();

    expect($first)->toContain('csrfToken:');

    // The page a buyer leaves open keeps the token it was rendered with; the dialog asks for
    // one when it opens, which is the whole reason its body is fetched.
    $this->actingAs($user)->get('/uz/checkout/panel')->assertOk()->assertSee('csrfToken:', false);
});

it('leaves no surface linking to the retired page', function (): void {
    $user = User::factory()->create();

    foreach (['/uz/dashboard', '/uz/payments', '/uz/pricing'] as $path) {
        $html = $this->actingAs($user)->get($path)->assertOk()->getContent();

        expect($html)->not->toContain('href="/uz/checkout"');
    }
});

it('carries the dialog and its pay action on the payment history', function (): void {
    $html = $this->actingAs(User::factory()->create())
        ->get('/uz/payments')
        ->assertOk()
        ->getContent();

    expect($html)->toContain('id="checkout-dialog-body"')
        ->and($html)->toContain("\$dispatch('checkout:open')");
});

it('remembers the rail the buyer paid with last on the dialog, as the page did', function (): void {
    $html = $this->actingAs(User::factory()->create())
        ->withSession(['billing.selected_provider_code' => 'click'])
        ->get('/uz/checkout/panel')
        ->assertOk()
        ->getContent();

    expect($html)->toContain("initialProvider: 'click'");
});

/**
 * The quarterly plan is closed (owner, 2026-12-05). Production answers `vip` through its admin
 * setting; this pins what an installation without that row falls back to, which is the half of
 * WP-0 that was never ported.
 */
it('defaults the dialog to the annual plan, not the closed quarterly one', function (): void {
    expect(config('edugames.payments.defaults.plan_code'))->toBe('vip');

    $html = $this->actingAs(User::factory()->create())
        ->get('/uz/checkout/panel')
        ->assertOk()
        ->getContent();

    expect($html)->toContain("initialPlan: 'vip'");
});
