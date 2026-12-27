<?php

use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(PlansSeeder::class));

function resultIntent(User $user, string $status): PaymentIntent
{
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->firstOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => true]);

    return PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => $status,
        'metadata' => [],
        'expires_at' => now()->addHour(),
    ]);
}

function resultUrl(string $intentId): string
{
    return route('payments.return', ['locale' => 'uz', 'provider' => 'click', 'intent' => $intentId]);
}

it('shows a success result when the returned intent is paid', function (): void {
    $user = User::factory()->create();
    $intent = resultIntent($user, 'paid');

    $this->actingAs($user)
        ->get(resultUrl($intent->public_id))
        ->assertOk()
        ->assertSee(__('billing.result.paid.title'))
        ->assertSee(__('home.hero.dashboard_cta'))
        ->assertDontSee(__('billing.result.cta_dashboard'));
});

it('lists the unlocked game sets with the same monthly copy as the pricing page', function (): void {
    $user = User::factory()->create();
    $intent = resultIntent($user, 'paid');

    $this->actingAs($user)
        ->get(resultUrl($intent->public_id))
        ->assertOk()
        ->assertSee(__('pricing.features_monthly.game_set', ['count' => 100]))
        ->assertSee(__('pricing.feature_details.game_set_questions', ['count' => 60]))
        ->assertDontSee(__('pricing.features_unlimited.game_set'));
});

it('shows a pending result while awaiting provider confirmation', function (): void {
    $user = User::factory()->create();
    $intent = resultIntent($user, 'pending');

    $this->actingAs($user)
        ->get(resultUrl($intent->public_id))
        ->assertOk()
        ->assertSee(__('billing.result.pending.title'));
});

it('shows a failed result and offers a retry', function (): void {
    $user = User::factory()->create();
    $intent = resultIntent($user, 'failed');

    $this->actingAs($user)
        ->get(resultUrl($intent->public_id))
        ->assertOk()
        ->assertSee(__('billing.result.failed.title'))
        ->assertSee(__('billing.result.cta_retry'));
});

it('shows a not-found result for an unknown intent', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(resultUrl('does-not-exist'))
        ->assertOk()
        ->assertSee(__('billing.result.not_found.title'));
});

it('does not leak another user\'s intent on the result page', function (): void {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $intent = resultIntent($owner, 'paid');

    $this->actingAs($intruder)
        ->get(resultUrl($intent->public_id))
        ->assertOk()
        ->assertSee(__('billing.result.not_found.title'))
        ->assertDontSee(__('billing.result.paid.title'));
});

function resultActions(string $html): string
{
    preg_match('/<div class="dashboard-page-actions">(.*?)<\/div>/s', $html, $matches);

    return $matches[1] ?? '';
}

it('links the result page to the payment history only when that payment is listed there', function (string $status, bool $historyLinked, ?string $primaryPath, ?string $primaryKey): void {
    $user = User::factory()->create(['locale' => 'en']);
    $intent = resultIntent($user, $status);

    $actions = resultActions($this->actingAs($user)
        ->get(route('payments.return', ['locale' => 'en', 'provider' => 'click', 'intent' => $intent->public_id]))
        ->assertOk()
        ->getContent());

    expect($actions)->not->toBe('')
        ->and(str_contains($actions, 'href="/en/payments"'))->toBe($historyLinked)
        ->and(str_contains($actions, e(__('billing.result.cta_history', [], 'en'))))->toBe($historyLinked);

    if (! $historyLinked) {
        preg_match_all('/<a href="([^"]+)"/', $actions, $hrefs);

        // A retry has no page left to link to: it opens the payment dialog in place, so it is
        // a button and the support link is the only anchor beside it.
        expect($hrefs[1])->toBe($primaryPath === null ? ['/en/support'] : [$primaryPath, '/en/support'])
            ->and($actions)->toContain(e(__($primaryKey, [], 'en')));

        if ($primaryPath === null) {
            expect($actions)->toContain("\$dispatch('checkout:open', JSON.parse(");
        }
    }
})->with([
    'paid' => ['paid', true, null, null],
    'pending' => ['pending', true, null, null],
    'expired' => ['expired', false, '/en/pricing', 'billing.result.cta_restart'],
    'cancelled' => ['cancelled', false, null, 'billing.result.cta_retry'],
    'failed' => ['failed', false, null, 'billing.result.cta_retry'],
]);

it('answers another account the same way as for a payment that does not exist and names the way out', function (string $locale, string $sentence): void {
    $owner = User::factory()->create();
    $intent = resultIntent($owner, 'paid');
    $this->actingAs(User::factory()->create());

    $words = function (string $id) use ($locale): string {
        preg_match('/<p class="dashboard-page-subtitle">(.*?)<\/p>/s', $this->get("/{$locale}/payments/return/click?intent={$id}")->assertOk()->assertViewHas('state', 'not_found')->getContent(), $match);

        return html_entity_decode($match[1], ENT_QUOTES);
    };

    expect($words($intent->public_id))->toEndWith(' '.$sentence)
        ->and($words($intent->public_id))->toBe($words('does-not-exist'));
})->with([
    ['uz', "Agar boshqa hisobdan to'lagan bo'lsangiz, o'sha hisob bilan kiring."],
    ['ru', 'Если вы платили с другого аккаунта, войдите в него.'],
]);
