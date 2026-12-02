<?php

use App\Models\PaymentProvider;
use App\Services\Billing\CheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * DB-01: on a fresh production database the legacy import creates `paynet` and `click` closed
 * (`LegacyBillingSqlImporter.php:543-555`) and nothing else ever opens them, so the cutover would
 * have shipped the international rail open and both Uzbek rails refusing every buyer. This command
 * is the one writer of `is_active` outside a migration, and O-122 pins what it may and may not open.
 */
function railConfigured(): void
{
    config()->set('edugames.payments.click.service_id', '1234');
    config()->set('edugames.payments.click.merchant_id', '5678');
    config()->set('edugames.payments.click.checkout_url', 'https://example.test/pay');
    config()->set('edugames.payments.click.card_widget_url', 'https://example.test/card');
    config()->set('edugames.payments.click.secret_key', 'test-click-secret');
    config()->set('edugames.payments.click.merchant_user_id', 'test-click-merchant-user');
    config()->set('edugames.payments.paynet.service_id', '4321');
    config()->set('edugames.payments.paynet.merchant_code', '8765');
    config()->set('edugames.payments.paynet.checkout_url', 'https://example.test/paynet');
    config()->set('edugames.payments.paynet.basic_auth_username', 'paynet-user');
    config()->set('edugames.payments.paynet.basic_auth_password', 'paynet-pass');
}

it('opens the local rails the import leaves closed, creating the row when it is missing', function (): void {
    railConfigured();

    PaymentProvider::query()->create(['code' => 'paynet', 'name' => 'Paynet', 'is_active' => false]);

    $this->artisan('billing:open-rail paynet click click_card')->assertExitCode(0);

    expect(PaymentProvider::query()->where('code', 'paynet')->value('is_active'))->toBeTruthy()
        ->and(PaymentProvider::query()->where('code', 'click')->value('is_active'))->toBeTruthy()
        ->and(PaymentProvider::query()->where('code', 'click_card')->value('is_active'))->toBeTruthy();
});

it('stays idempotent and writes exactly one row per rail', function (): void {
    railConfigured();

    $this->artisan('billing:open-rail paynet')->assertExitCode(0);
    $this->artisan('billing:open-rail paynet')->assertExitCode(0);

    expect(PaymentProvider::query()->where('code', 'paynet')->count())->toBe(1);
});

/*
 * The allowlist is the invariant `LegacyBillingSqlImporter` depends on: an imported legacy code or a
 * row a webhook audit created may never be opened from here.
 */
it('refuses a code that is not a first-party rail, and opens nothing', function (string $code): void {
    $this->artisan('billing:open-rail '.$code)->assertExitCode(1);

    expect(PaymentProvider::query()->where('code', $code)->exists())->toBeFalse();
})->with(['import_card', 'global_pay', 'bank_transfer', 'admin_grant']);

/*
 * An open row alone renders no card: `hasProviderConfig()` is the other half of the gate. The step
 * that opens the rails has to say so itself rather than leave it for the smoke check (QA-02's lesson).
 */
it('refuses a rail that would not be purchasable, and opens nothing', function (): void {
    config()->set('edugames.payments.paynet.service_id', '');
    config()->set('edugames.payments.paynet.merchant_code', '');

    $this->artisan('billing:open-rail paynet')->assertExitCode(1);

    // ARCH-03 of 2026-09-22-audit, inverting what this case used to assert: the rail must not be
    // open. `is_active` alone renders the card, the exit code renders nothing, and no later step
    // re-closes a rail this command opened and then complained about.
    expect(PaymentProvider::query()->where('code', 'paynet')->exists())->toBeFalse();
});

/*
 * SR-02 of 2026-09-24-senior-review: the fixture that makes atomicity observable is a *ready* rail
 * named beside an unready one. Every other refusal case names one rail, so a command that opened the
 * ready ones and still exited 1 passed them all.
 */
it('opens none of the named rails when any one of them is not ready', function (): void {
    railConfigured();
    config()->set('edugames.payments.paynet.service_id', '');

    $this->artisan('billing:open-rail click paynet click_card')->assertExitCode(1);

    expect(PaymentProvider::query()->whereIn('code', ['click', 'paynet', 'click_card'])->where('is_active', true)->exists())
        ->toBeFalse();
});

it('reports every first-party rail and refuses when one is not purchasable', function (): void {
    railConfigured();

    $this->artisan('billing:open-rail --check')->assertExitCode(1);

    $this->artisan('billing:open-rail paynet click click_card')->assertExitCode(0);

    // `lemon_squeezy` is opened by its migration, not by this command, and its credentials are
    // absent in the test environment — so the report still refuses, naming that rail alone.
    $this->artisan('billing:open-rail --check')
        ->expectsOutputToContain('Not purchasable: lemon_squeezy.')
        ->assertExitCode(1);

    expect(array_keys(CheckoutService::PROVIDERS))
        ->toBe(['paynet', 'click', 'click_card', 'lemon_squeezy']);
});

it('refuses with no code and no flag rather than guessing', function (): void {
    $this->artisan('billing:open-rail')->assertExitCode(1);
});

/*
 * SEC-02: `secret_key` is read only by the webhook, the refund gateway and the card-token gateway,
 * never by checkout — so before it joined the set the card rendered, the buyer reached Click's
 * hosted page, and this command, the gate the checklist relies on, printed `open, purchasable`.
 */
it('refuses a click rail whose capture credential is missing', function (string $code, string $blank): void {
    railConfigured();
    config()->set($blank, '');

    // One rail per case: opening both lets the sibling branch answer for the one under test.
    $this->artisan('billing:open-rail '.$code)
        ->expectsOutputToContain('Not opened — configuration is missing for: '.$code)
        ->assertExitCode(1);
})->with([
    'click / secret key' => ['click', 'edugames.payments.click.secret_key'],
    'click_card / secret key' => ['click_card', 'edugames.payments.click.secret_key'],
    'click_card / merchant user id' => ['click_card', 'edugames.payments.click.merchant_user_id'],
]);

/*
 * The closed set is per rail, not per provider: `merchant_user_id` is a card-token credential the
 * hosted-page rail never reads, so requiring it there would refuse a rail that works.
 */
it('keeps the hosted-page click rail purchasable without the card-token credential', function (): void {
    railConfigured();
    config()->set('edugames.payments.click.merchant_user_id', '');

    $this->artisan('billing:open-rail click')->assertExitCode(0);
});

/*
 * SEC-01: an empty allowlist is a total refusal in production, taken before the `webhook_events`
 * write, so the step-20 health read ("no received or refused rows") cannot tell it from quiet
 * traffic. The step that opens the rail is the last place that can still say so.
 */
it('refuses a rail opened in production with an empty webhook allowlist', function (string $code, string $key): void {
    railConfigured();
    config()->set($key, []);
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('billing:open-rail '.$code)
        ->expectsOutputToContain('Not opened')
        ->assertExitCode(1);

    // Inverted with ARCH-03: a rail whose every callback production would drop must not be left
    // selling. The `--check` path below still reads `Open but deaf`, because there the row is open.
    expect(PaymentProvider::query()->where('code', $code)->where('is_active', true)->exists())->toBeFalse();
})->with([
    'click' => ['click', 'edugames.payments.click.allowed_ips'],
    'click_card' => ['click_card', 'edugames.payments.click.allowed_ips'],
    'paynet' => ['paynet', 'edugames.payments.paynet.allowed_ips'],
]);

it('names the empty allowlist in --check and stays silent about it outside production', function (): void {
    railConfigured();
    config()->set('edugames.payments.click.allowed_ips', []);
    config()->set('edugames.payments.paynet.allowed_ips', ['5.133.120.40/29']);

    $this->artisan('billing:open-rail paynet click click_card')->assertExitCode(0);

    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('billing:open-rail --check')
        ->expectsOutputToContain('click: open, purchasable, webhook allowlist EMPTY')
        ->expectsOutputToContain('Open but deaf')
        ->assertExitCode(1);
});

/*
 * SEC-07: `PaynetWebhookService::validateServiceId()` reads `service_id` alone and answers 305 to every
 * callback while it is empty, but this helper resolved the merchant through `merchant_code ?: service_id`
 * — so a deployment carrying only a merchant code printed `open, purchasable` and captured nothing.
 */
it('refuses a paynet rail carrying only a merchant code', function (): void {
    railConfigured();
    config()->set('edugames.payments.paynet.service_id', '');

    $this->artisan('billing:open-rail paynet')
        ->expectsOutputToContain('Not opened — configuration is missing for: paynet')
        ->assertExitCode(1);
});

/*
 * The mirror: `merchant_code` is a checkout-URL alternative the webhook never reads, so requiring it
 * here would refuse a rail whose captures land.
 */
it('keeps the paynet rail purchasable without a merchant code', function (): void {
    railConfigured();
    config()->set('edugames.payments.paynet.merchant_code', '');

    $this->artisan('billing:open-rail paynet')->assertExitCode(0);
});

/*
 * SEC-08: the `.env.example` case bounds the shipped value, but the production list is hand-edited on
 * the host — O-130 tells the operator to replace Paynet's outright — and nothing read it. `/0` and an
 * entry that cannot match are the two shapes where the list reads as configured and is not a gate.
 */
it('refuses a rail whose production allowlist is not a gate', function (string $entry, string $fault): void {
    railConfigured();
    config()->set('edugames.payments.paynet.allowed_ips', [$entry]);
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('billing:open-rail paynet')
        ->expectsOutputToContain('paynet '.$fault)
        ->assertExitCode(1);

    expect(PaymentProvider::query()->where('code', 'paynet')->exists())->toBeFalse();
})->with([
    'matches every address' => ['109.207.244.0/0', 'OPEN TO EVERY ADDRESS'],
    'leading-zero octet cannot match' => ['109.207.244.O/24', 'UNUSABLE'],
    'prefix out of range' => ['109.207.244.0/33', 'UNUSABLE'],
]);

/*
 * The mirror: how wide a real prefix may be is the operator's call, so a plain `/8` opens without
 * complaint. Only "not a gate at all" is refused here.
 */
it('opens a rail on a wide but usable allowlist', function (): void {
    railConfigured();
    config()->set('edugames.payments.paynet.allowed_ips', ['109.0.0.0/8']);
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('billing:open-rail paynet')->assertExitCode(0);
});
