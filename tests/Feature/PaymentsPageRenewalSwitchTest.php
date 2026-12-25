<?php

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Billing\SubscriptionQueueTestSupport;

uses(RefreshDatabase::class, SubscriptionQueueTestSupport::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->bootQueueScenario();
    LemonSqueezyTestSupport::configure();
    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => Http::response(['data' => ['attributes' => ['status' => 'cancelled']]])]);
    $this->user = User::factory()->create(['email_verified_at' => now()]);
});

function providerRow(User $user, string $providerId, array $attributes = []): Subscription
{
    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'lemon_squeezy',
        'provider_subscription_id' => $providerId,
        'auto_renew' => true,
        'cancel_at_period_end' => false,
        'starts_at' => now(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
        'ends_at' => now()->addMonth(),
        ...$attributes,
    ]);
}

function endingRow(): array
{
    return ['auto_renew' => false, 'cancel_at_period_end' => true];
}

/**
 * @return array{portal: array<int, int>, stop: array<int, int>}
 */
function offeredRenewalActions(User $user): array
{
    $html = test()->actingAs($user)->get('/uz/payments')->assertOk()->getContent();
    preg_match_all('#/uz/payments/subscriptions/(\d+)/(portal|cancel)"#', $html, $links, PREG_SET_ORDER);
    $actions = ['portal' => [], 'stop' => []];

    foreach ($links as [, $id, $action]) {
        $actions[$action === 'cancel' ? 'stop' : 'portal'][] = (int) $id;
    }

    return $actions;
}

it('offers the stop button and the portal for every renewing subscription', function (): void {
    $older = providerRow($this->user, 'sub-older');
    $newer = providerRow($this->user, 'sub-newer');
    $both = [$newer->getKey(), $older->getKey()];

    expect(offeredRenewalActions($this->user))->toBe(['portal' => $both, 'stop' => $both]);

    $html = $this->get('/uz/payments')->getContent();
    preg_match_all('/id="(provider-subscription-cancel-title(?:-\d+)?)"/', $html, $titles);
    expect($titles[1])->toHaveCount(2)->and(array_unique($titles[1]))->toHaveCount(2);

    foreach ($both as $id) {
        $this->post("/uz/payments/subscriptions/{$id}/cancel")->assertSessionHas('success');
    }

    expect($older->fresh()->renewsWithProvider())->toBeFalse()
        ->and($newer->fresh()->renewsWithProvider())->toBeFalse()
        ->and(offeredRenewalActions($this->user))->toBe(['portal' => [$newer->getKey()], 'stop' => []]);
});

it('keeps an older renewing subscription reachable beside a newer one that is ending', function (): void {
    $older = providerRow($this->user, 'sub-older', ['status' => 'past_due']);
    $newer = providerRow($this->user, 'sub-newer', endingRow());

    expect(offeredRenewalActions($this->user))->toBe([
        'portal' => [$newer->getKey(), $older->getKey()],
        'stop' => [$older->getKey()],
    ]);
});

it('shows only the newest row when nothing renews', function (): void {
    providerRow($this->user, 'sub-older', endingRow());
    $newer = providerRow($this->user, 'sub-newer', endingRow());

    expect(offeredRenewalActions($this->user))->toBe(['portal' => [$newer->getKey()], 'stop' => []]);
});

it('leaves out rows without access and rows of other people', function (): void {
    providerRow($this->user, 'sub-expired', ['status' => 'expired']);
    providerRow(User::factory()->create(), 'sub-foreign');

    expect(offeredRenewalActions($this->user))->toBe(['portal' => [], 'stop' => []]);
    $this->get('/uz/payments')->assertSee(__('billing.auto_empty_title', [], 'uz'));
});

it('keeps the dialog heading id of a single subscription', function (): void {
    providerRow($this->user, 'sub-only');

    $this->actingAs($this->user)->get('/uz/payments')->assertOk()->assertSee('id="provider-subscription-cancel-title"', false);
});

function namedPlanRow(User $user, string $planCode, array $attributes = []): Subscription
{
    return providerRow($user, 'sub-'.$planCode, [
        'plan_id' => Plan::query()->where('code', $planCode)->value('id'),
        ...$attributes,
    ]);
}

/**
 * @return array<int, string>
 */
function renewalDialogTexts(User $user, string $locale = 'uz'): array
{
    $html = test()->actingAs($user)->get("/{$locale}/payments")->assertOk()->getContent();
    preg_match_all('#<div id="provider-subscription-cancel-title(?:-\d+)?-description"[^>]*>(.*?)<div data-modal-actions#s', $html, $bodies);

    return array_map(
        fn (string $body): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($body), ENT_QUOTES))),
        $bodies[1],
    );
}

it('names the plan and the next charge date in each stop dialog', function (string $locale, string $sentence, string $charge): void {
    namedPlanRow($this->user, 'plus', ['renews_at' => '2027-01-15 09:00:00']);
    namedPlanRow($this->user, 'premium', ['renews_at' => '2027-02-20 09:00:00']);

    expect(renewalDialogTexts($this->user, $locale))->toBe([
        "PREMIUM {$charge}20.02.2027 {$sentence}",
        "PLUS {$charge}15.01.2027 {$sentence}",
    ]);
})->with([
    'en' => ['en', 'Automatic renewal stops and the current plan period is not affected.', 'Next charge on '],
    'uz' => ['uz', "Avtomatik uzaytirish to'xtatiladi, joriy tarif muddati o'zgarmaydi.", "Keyingi to'lov: "],
    'ru' => ['ru', 'Автопродление будет остановлено, срок текущего тарифа не изменится.', 'Следующий платёж: '],
    'de' => ['de', 'Die automatische Verlängerung wird beendet, die Laufzeit des aktuellen Tarifs bleibt unverändert.', 'Nächste Zahlung am '],
    'es' => ['es', 'La renovación automática se detiene y el periodo del plan actual no cambia.', 'Próximo cobro el '],
]);

it('names only the plan in the stop dialog when no next charge date is known', function (array $attributes): void {
    namedPlanRow($this->user, 'plus', $attributes);

    expect(renewalDialogTexts($this->user))->toBe(["PLUS Avtomatik uzaytirish to'xtatiladi, joriy tarif muddati o'zgarmaydi."]);
})->with([
    'no date' => [['renews_at' => null, 'current_period_ends_at' => null, 'ends_at' => null]],
    'last charge failed' => [['status' => 'past_due', 'renews_at' => '2027-01-15 09:00:00']],
]);

it('names the stopped plan in the success message', function (string $locale, string $message): void {
    $row = namedPlanRow($this->user, 'plus');
    namedPlanRow($this->user, 'premium');
    $this->actingAs($this->user);

    $stop = fn () => $this->post("/{$locale}/payments/subscriptions/{$row->getKey()}/cancel");

    $stop()->assertSessionHas('success', $message);
    expect($row->fresh()->cancel_at_period_end)->toBeTrue();
    $stop()->assertSessionHas('success', $message);
})->with([
    'en' => ['en', 'Automatic renewal of the PLUS plan was stopped. The current plan period is not affected.'],
    'uz' => ['uz', "PLUS tarifining avtomatik uzaytirilishi to'xtatildi. Joriy tarif muddati o'zgarmaydi."],
    'ru' => ['ru', 'Автопродление тарифа PLUS остановлено. Срок текущего тарифа не меняется.'],
    'de' => ['de', 'Die automatische Verlängerung des Tarifs PLUS wurde beendet. Die Laufzeit des aktuellen Tarifs bleibt unverändert.'],
    'es' => ['es', 'La renovación automática del plan PLUS se ha detenido. El periodo del plan actual no cambia.'],
]);
