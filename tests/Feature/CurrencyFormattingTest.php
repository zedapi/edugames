<?php

use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

/**
 * A dollar amount that divides by a hundred used to print as "5", which reads as a
 * different amount than "5.00" to a buyer. Soum keeps the rule it has always had, because
 * printing "29 000.00 so'm" would be a visible regression on the 99 % path.
 */
it('prints two fraction digits for a non-soum currency and keeps the soum rule', function (): void {
    expect(Money::fromMinor(500, 'USD'))->toBe('5.00')
        ->and(Money::fromMinor(499, 'USD'))->toBe('4.99')
        ->and(Money::fromMinor(3999, 'USD'))->toBe('39.99')
        ->and(Money::fromMinor(0, 'USD'))->toBe('0.00')
        ->and(Money::fromMinor(123456789, 'USD'))->toBe('1 234 567.89')
        ->and(Money::fromMinor(2900000))->toBe('29 000')
        ->and(Money::fromMinor(2900000, 'UZS'))->toBe('29 000')
        ->and(Money::fromMinor(9601321, 'UZS'))->toBe('96 013.21')
        ->and(Money::fromMinor(0))->toBe('0');
});

it('appends the ISO code on the admin formatter whatever the currency', function (): void {
    expect(Money::format(500, 'USD'))->toBe('5.00 USD')
        ->and(Money::format(2900000, 'UZS'))->toBe('29 000 UZS');
});

it('reads soum in each locale and every other currency as its code', function (string $locale, string $soum): void {
    expect(Money::currencyLabel('UZS', $locale))->toBe($soum)
        ->and(Money::currencyLabel('', $locale))->toBe($soum)
        ->and(Money::currencyLabel('USD', $locale))->toBe('USD')
        ->and(Money::formatLocalized(499, 'USD', $locale))->toBe('4.99 USD')
        ->and(Money::formatLocalized(2900000, 'UZS', $locale))->toBe('29 000 '.$soum);
})->with([
    'english' => ['en', 'UZS'],
    'uzbek' => ['uz', "so'm"],
    'russian' => ['ru', 'сум'],
    'german' => ['de', 'UZS'],
    'spanish' => ['es', 'UZS'],
]);

/**
 * A buyer charged $11.99 used to read "Amount paid: 11.99 UZS": the figure followed the
 * payment while the unit was baked into the sentence in every locale.
 */
it('leaves no notification sentence with a baked-in currency', function (): void {
    foreach (glob(base_path('lang/*/notifications.php')) as $path) {
        $contents = (string) file_get_contents($path);

        expect($contents)->not->toContain(':amount UZS')
            ->and($contents)->not->toContain(':amount сум')
            ->and($contents)->not->toContain(':amount so')
            ->and(substr_count($contents, ':amount :currency'))->toBeGreaterThan(0);
    }
});

it('renders the unit it is given in every locale', function (string $locale): void {
    $rendered = (string) __('notifications.billing.payment_success_message', [
        'plan' => 'Premium',
        'amount' => '11.99',
        'currency' => 'USD',
    ], $locale);

    expect($rendered)->toContain('11.99 USD');
})->with(['en', 'uz', 'ru', 'de', 'es']);

/**
 * SR-01: a stored notification renders from its `message_key` and the params it was written
 * with, so the `:currency` placeholder this slug added would print raw in front of every
 * reader of an older soum confirmation — the whole existing population, on the first deploy.
 */
it('fills the unit of a notification written before the placeholder existed', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);

    $notification = Notification::query()->create([
        'sender_type' => Notification::SENDER_TYPE_SYSTEM,
        'sender_id' => null,
        'type' => 'success',
        'title' => 'stored title',
        'message' => 'stored message',
        'message_key' => 'notifications.billing.payment_failed_message',
        // The params an older row carries: an amount and no currency.
        'params' => ['amount' => '29 000', 'plan' => 'Plus', 'payment_id' => 'PAY-1', 'provider' => 'Paynet'],
        'created_at' => now(),
    ]);

    NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);

    $recipient = NotificationRecipient::query()
        ->with(['notification', 'user'])
        ->where('user_id', $user->getKey())
        ->latest('id')
        ->firstOrFail();

    $presented = app(App\Services\Notifications\NotificationService::class)->presentRecipient($recipient) ?? [];

    // The reader's own locale decides the word, exactly as a fresh notification would.
    expect((string) ($presented['message'] ?? ''))->not->toContain(':currency')
        ->and((string) ($presented['message'] ?? ''))
        ->toContain('29 000 '.Money::currencyLabel('UZS', $user->preferredLocale()));
});

/**
 * UI-15: a row stores the currency **code**, and the word is resolved for whoever reads it.
 * Storing the label would print soum's Uzbek spelling inside a Russian sentence, which is
 * what the sentence did before the unit became a placeholder.
 */
it('renders a stored amount in the reader own locale word', function (string $locale, ?string $code, string $expected): void {
    $user = User::factory()->create(['email_verified_at' => now(), 'locale' => $locale]);

    $params = ['amount' => '11 900', 'plan' => 'Plus', 'payment_id' => 'PAY-2', 'provider' => 'Paynet'];

    if ($code !== null) {
        $params['currency_code'] = $code;
    }

    $notification = Notification::query()->create([
        'sender_type' => Notification::SENDER_TYPE_SYSTEM,
        'sender_id' => null,
        'type' => 'success',
        'title' => 'stored title',
        'message' => 'stored message',
        'message_key' => 'notifications.billing.payment_failed_message',
        'params' => $params,
        'created_at' => now(),
    ]);

    NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);

    $recipient = NotificationRecipient::query()
        ->with(['notification', 'user'])
        ->where('user_id', $user->getKey())
        ->latest('id')
        ->firstOrFail();

    $message = (string) (app(App\Services\Notifications\NotificationService::class)->presentRecipient($recipient)['message'] ?? '');

    expect($message)->toContain('11 900 '.$expected)
        ->and($message)->not->toContain(':currency');
})->with([
    'a soum row read in uzbek' => ['uz', 'UZS', "so'm"],
    'the same soum row read in russian' => ['ru', 'UZS', 'сум'],
    'a row written before the code existed' => ['ru', null, 'сум'],
    'a dollar row read in uzbek' => ['uz', 'USD', 'USD'],
]);

/**
 * SR-08: the fill is guarded on the key being absent. Unconditional, it would overwrite the
 * unit a row already states — a dollar confirmation would read in soum — so the guard has
 * its own case rather than only the no-currency input.
 */
it('leaves a unit a stored row already states alone', function (): void {
    $user = User::factory()->create(['email_verified_at' => now(), 'locale' => 'uz']);

    $notification = Notification::query()->create([
        'sender_type' => Notification::SENDER_TYPE_SYSTEM,
        'sender_id' => null,
        'type' => 'success',
        'title' => 'stored title',
        'message' => 'stored message',
        'message_key' => 'notifications.billing.payment_failed_message',
        // A row that names the unit itself: the reader may not replace it with the default.
        'params' => ['amount' => '11.99', 'currency' => 'USD', 'plan' => 'Plus', 'payment_id' => 'PAY-3', 'provider' => 'Lemon Squeezy'],
        'created_at' => now(),
    ]);

    NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
    ]);

    $recipient = NotificationRecipient::query()
        ->with(['notification', 'user'])
        ->where('user_id', $user->getKey())
        ->latest('id')
        ->firstOrFail();

    $message = (string) (app(App\Services\Notifications\NotificationService::class)->presentRecipient($recipient)['message'] ?? '');

    expect($message)->toContain('11.99 USD')
        ->and($message)->not->toContain("11.99 so'm");
});
