<?php

use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
});

function pricingDocument(string $html): DOMXPath
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();

    return new DOMXPath($document);
}

it('carries the checkout dialog on pricing for a signed-in user and opens it from the plan form', function (): void {
    $content = $this->actingAs(User::factory()->create())
        ->get('/uz/pricing')
        ->assertOk()
        ->getContent();

    // The page carries the dialog and the panel's behaviour; the body itself arrives from
    // checkout.panel on the first open, so the page holds no quote of its own.
    expect($content)
        ->toContain('id="checkout-dialog-body"')
        ->toContain('checkoutDialog({')
        ->toContain('function billingCheckout(config)')
        ->toContain("\$dispatch('checkout:open'")
        ->not->toContain('checkout-panel--modal');
});

it('keeps the checkout panel out of every tab panel so it opens on any audience tab', function (): void {
    $content = $this->actingAs(User::factory()->create())
        ->get('/uz/pricing')
        ->assertOk()
        ->getContent();

    $xpath = pricingDocument($content);

    expect($xpath->query('//*[@id="checkout-dialog-body"]')->length)->toBe(1)
        ->and($xpath->query('//*[@role="tabpanel"]//*[@id="checkout-dialog-body"]')->length)->toBe(0);
});

it('renders no checkout panel on pricing for a guest', function (): void {
    $content = $this->get('/uz/pricing')->assertOk()->getContent();

    expect($content)
        ->not->toContain('id="checkout-dialog-body"')
        ->not->toContain('billingCheckout(')
        ->not->toContain("\$dispatch('checkout:open'");
});

it('loads the checkout stylesheet on the pricing page so the panel is not rendered unstyled', function (): void {
    $content = $this->actingAs(User::factory()->create())
        ->get('/uz/pricing')
        ->assertOk()
        ->getContent();

    expect($content)->toMatch('#assets/materials-[^"\']+\.css#');
});

it('records one checkout view for the opened modal and refuses a guest', function (): void {
    $recorded = [];
    $this->partialMock(DailyAnalyticsService::class, function ($mock) use (&$recorded): void {
        $mock->shouldReceive('recordUserEvent')->andReturnUsing(
            function (string $event, $user = null, ?string $context = null) use (&$recorded): void {
                $recorded[] = [$event, $user?->getKey(), $context];
            },
        );
    });

    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/uz/checkout/viewed')->assertNoContent();

    expect(array_values(array_filter($recorded, fn (array $row): bool => $row[0] === DailyAnalyticsService::EVENT_CHECKOUT_VIEWED)))
        ->toBe([[DailyAnalyticsService::EVENT_CHECKOUT_VIEWED, $user->getKey(), null]]);

    auth()->logout();

    $this->postJson('/uz/checkout/viewed')->assertStatus(401);
});

it('records exactly one checkout view for one visit to the checkout page', function (): void {
    $recorded = [];
    $this->partialMock(DailyAnalyticsService::class, function ($mock) use (&$recorded): void {
        $mock->shouldReceive('recordUserEvent')->andReturnUsing(
            function (string $event, $user = null, ?string $context = null) use (&$recorded): void {
                $recorded[] = [$event, $user?->getKey(), $context];
            },
        );
    });

    $user = User::factory()->create();

    $this->actingAs($user)->get('/uz/checkout/panel')->assertOk();

    expect(array_values(array_filter($recorded, fn (array $row): bool => $row[0] === DailyAnalyticsService::EVENT_CHECKOUT_VIEWED)))
        ->toBe([[DailyAnalyticsService::EVENT_CHECKOUT_VIEWED, $user->getKey(), null]]);
});

it('keeps the checkout stylesheet off the pricing page for a guest', function (): void {
    $content = $this->get('/uz/pricing')->assertOk()->getContent();

    expect($content)->not->toMatch('#assets/materials-[^"\']+\.css#');
});

it('keeps a rendered checkout panel out of every shared cache', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/uz/pricing')
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
});

it('opens the modal on the order, not on a plan the visitor just picked', function (): void {
    $user = User::factory()->create();

    $pricing = $this->actingAs($user)->get('/uz/pricing')->assertOk()->getContent();
    $checkout = $this->actingAs($user)->get('/uz/checkout/panel')->assertOk()->getContent();

    // The order lives in the dialog's body and nowhere else: the page behind it may not render
    // a second summary, and the plan grid stays the only place a plan is picked.
    expect($pricing)
        ->not->toContain(e(__('billing.plan_includes')))
        ->not->toContain(e(__('billing.summary')));

    expect($checkout)
        ->toContain(e(__('billing.summary')))
        ->toContain(e(__('billing.checkout_heading')));
});

it('states the renewal terms once, under the action they describe', function (): void {
    $content = $this->actingAs(User::factory()->create())
        ->get('/uz/checkout/panel')
        ->assertOk()
        ->getContent();

    $panel = substr($content, (int) strpos($content, 'checkout-panel'));

    expect(substr_count($panel, 'x-text="billingNotice"'))->toBe(1)
        ->and($panel)->not->toContain(e(__('billing.promo_hint')))
        ->and($panel)->not->toContain('checkout-processor-note');
});

it('leaves the current plan reachable by keyboard instead of disabling it out of the row', function (): void {
    $user = User::factory()->create();

    \App\Models\Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => \App\Models\Plan::query()->where('code', 'plus')->value('id'),
        'status' => \App\Enums\SubscriptionStatus::Active->value,
        'source' => 'admin',
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    $html = $this->actingAs($user)->get('/uz/pricing')->assertOk()->getContent();
    $xpath = pricingDocument($html);
    $buttons = $xpath->query('//button[@aria-disabled="true"][.//text()[contains(., '.json_encode(__('pricing.current_plan_cta')).')]]');

    expect($buttons->length)->toBeGreaterThanOrEqual(1);

    foreach ($buttons as $button) {
        expect($button->hasAttribute('disabled'))->toBeFalse()
            ->and($button->getAttribute('type'))->toBe('button');
    }
});
