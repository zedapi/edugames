<?php

use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['error_code' => 0])]);
    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.recurring_user_ids' => '',
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_user_id' => 'merchant-user',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
    ]);
    $this->owner = User::factory()->create(['email_verified_at' => now()]);
    $this->card = PaymentMethod::query()->create([
        'user_id' => $this->owner->getKey(),
        'provider' => 'click_card',
        'card_token' => 'CONFIRM-TOKEN',
        'card_number_masked' => '860000******0000',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
    ]);
    $this->renewal = Subscription::query()->create([
        'user_id' => $this->owner->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'payment_method_id' => $this->card->getKey(),
        'renewal_amount_minor' => 9_600_000,
        'status' => 'active',
        'source' => 'payment',
        'auto_renew' => true,
        'starts_at' => now(),
        'ends_at' => now()->addMonths(3),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonths(3),
    ]);
    $this->actingAs($this->owner);
});

function confirmationForm(string $html, string $address): array
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    $path = new DOMXPath($document);
    $forms = $path->query('//form[contains(@action, "'.$address.'")]');
    expect($forms->length)->toBe(1);
    $form = $forms->item(0);
    $dialog = $path->query('ancestor::*[@aria-modal="true"]', $form)->item(0);
    $fields = [];

    foreach ($path->query('.//input[@type="hidden"]', $form) as $input) {
        $fields[$input->getAttribute('name')] = $input->getAttribute('value');
    }

    return [
        'action' => (string) parse_url($form->getAttribute('action'), PHP_URL_PATH),
        'fields' => $fields,
        'dialog' => $dialog === null ? null : trim((string) preg_replace('/\s+/u', ' ', $dialog->textContent)),
    ];
}

it('asks before a saved card is removed and the confirmed request still removes it', function (string $locale, string $question, string $words): void {
    $form = confirmationForm($this->get("/{$locale}/payments")->assertOk()->getContent(), '/payments/cards/'.$this->card->getKey());

    expect($form['dialog'])->not->toBeNull()->toContain($question)->toContain($words)->toContain('860000******0000')
        ->and($form['fields']['_method'])->toBe('DELETE');

    $this->post($form['action'], $form['fields'])->assertSessionHas('success', __('billing.cards.removed', [], $locale));

    expect(PaymentMethod::query()->find($this->card->getKey()))->toBeNull()
        ->and($this->renewal->fresh()->auto_renew)->toBeFalse()
        ->and($this->renewal->fresh()->current_period_ends_at->equalTo($this->renewal->current_period_ends_at))->toBeTrue();
})->with([
    ['uz', "Karta o'chirilsinmi?", "undan avtomatik to'lov olinmaydi. Joriy tarif muddati o'zgarmaydi."],
    ['ru', 'Удалить карту?', 'автоматических списаний с неё не будет. Срок текущего тарифа не изменится.'],
]);

it('asks before the renewal of a saved card is stopped and turns it on without a question', function (): void {
    $address = '/payments/subscriptions/'.$this->renewal->getKey();
    $form = confirmationForm($this->get('/uz/payments')->assertOk()->getContent(), $address);

    expect($form['dialog'])->not->toBeNull()->toContain("Avtomatik uzaytirish to'xtatilsinmi?")
        ->and($form['fields'])->toMatchArray(['_method' => 'PATCH', 'auto_renew' => '0']);

    $this->post($form['action'], $form['fields'])->assertSessionHas('success', __('billing.cards.auto_renew_off', [], 'uz'));
    expect($this->renewal->fresh()->auto_renew)->toBeFalse()
        ->and($this->renewal->fresh()->payment_method_id)->toBe($this->card->getKey());

    $enable = confirmationForm($this->get('/uz/payments')->assertOk()->getContent(), $address);
    expect($enable['dialog'])->toBeNull()->and($enable['fields'])->toMatchArray(['_method' => 'PATCH', 'auto_renew' => '1']);
});
