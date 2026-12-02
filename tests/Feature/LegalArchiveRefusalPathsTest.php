<?php

use App\Models\PaymentMethod;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Legal\ConsentService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

/*
 * `ConsentService::seals()` refuses when the published archive is missing or has drifted from the
 * live text — an operator fault, on paths a paying or registering user is standing on. Four of its
 * callers answered that refusal as an uncaught 500 (QA-01 named two, a security pass named the
 * other two, one of which the Lemon Squeezy activation made reachable for the first time).
 *
 * retro-13: a fix to one branch of an enumerated seam closes only with a case iterating the
 * enumeration, so this file drives every user-facing caller rather than adding a fourth single
 * branch case. The completeness guard below is the other half — a new caller reddens it.
 */
beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    publishLegalArchive();
});

function unsealTheArchive(): void
{
    // Emptying the archive, not drifting the text: the billing paths seal `offer` alone, and the
    // retention-window trick only moves `privacy`, so a drift fixture leaves three of these cases
    // sealing cleanly and passing whatever the controller does. An empty archive is also the state
    // production is in before `legal:publish-version` runs at cutover step 12.
    App\Models\LegalDocumentVersion::query()->delete();
}

function clickCardRailOn(): void
{
    // The rail as `ClickCardTokenTest` configures it. Without the four keys and the active row the
    // request never reaches the consent call — it is refused at `Rule::in(providerOptions())` first,
    // and the case passes on a validation error that has nothing to do with the seal.
    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_id' => 'm-1',
        'edugames.payments.click.merchant_user_id' => 'muid',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
        'edugames.payments.click.card_widget_url' => 'https://my.click.uz/pay',
        'edugames.payments.click.checkout_url' => 'https://my.click.uz/services/pay',
    ]);

    App\Models\PaymentProvider::query()->updateOrCreate(
        ['code' => 'click_card'],
        ['name' => 'Click Card', 'is_active' => true],
    );
}

/**
 * Every file that records a consent act. A new entry path has to be added here and given a case
 * above, which is the point: "covered on the path the brief named" is not coverage (retro-07).
 */
it('has a case for every file that records a consent act', function (): void {
    $callers = collect(
        (array) shell_exec('git -C '.escapeshellarg(base_path()).' grep -l "recordAcceptance\|recordRegistrationAcceptance\|recordReacceptance\|->seals(" -- app')
    )
        ->flatMap(fn (?string $out): array => preg_split('/\r?\n/', (string) $out) ?: [])
        ->filter()
        ->reject(fn (string $path): bool => str_ends_with($path, 'Services/Legal/ConsentService.php'))
        ->values()
        ->sort()
        ->values()
        ->all();

    expect($callers)->toBe([
        'app/Console/Commands/BackfillRegistrationConsentsCommand.php',
        'app/Filament/Resources/Users/Pages/CreateUser.php',
        'app/Http/Controllers/Billing/CardTokenController.php',
        'app/Http/Controllers/Billing/CheckoutController.php',
        'app/Http/Controllers/Legal/ConsentController.php',
        'app/Services/Auth/UserAuthService.php',
    ]);
});

it('answers a business refusal, never a 5xx, on every path that records a consent act', function (string $path): void {
    unsealTheArchive();

    $response = match ($path) {
        'email-registration' => $this->post('/uz/register', [
            'name' => 'Sealed Out',
            'username' => 'sealed_out',
            'email' => 'sealed-out@example.com',
            'password' => 'secret123',
            'password2' => 'secret123',
            'privacy_consent' => '1',
        ]),

        'hosted-checkout' => (function () {
            LemonSqueezyTestSupport::configure();
            LemonSqueezyTestSupport::fakeCheckoutApi();

            return $this->actingAs(User::factory()->create(['email_verified_at' => now()]))
                ->postJson('/uz/checkout', [
                    'plan_code' => 'premium',
                    'payment_method' => 'lemon_squeezy',
                    'accept_renewal_terms' => '1',
                ]);
        })(),

        'saved-card-purchase' => (function () {
            clickCardRailOn();
            Http::fake(['*card_token/verify' => Http::response(['card_number' => '860012******1234', 'error_code' => 0])]);

            $user = User::factory()->create(['email_verified_at' => now()]);
            $method = PaymentMethod::query()->create([
                'user_id' => $user->getKey(),
                'provider' => 'click_card',
                'card_token' => 'TOK-SEALED',
                'card_number_masked' => '**** **** **** 1234',
                'card_type' => 'uzcard',
                'status' => PaymentMethod::STATUS_PENDING,
            ]);

            return $this->actingAs($user)->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
                'method_id' => $method->getKey(),
                'sms_code' => '12345',
                'plan_code' => 'premium',
                'auto_renew' => true,
            ]);
        })(),

        'auto-renew-toggle' => (function () {
            clickCardRailOn();

            $user = User::factory()->create(['email_verified_at' => now()]);
            $method = PaymentMethod::query()->create([
                'user_id' => $user->getKey(),
                'provider' => 'click_card',
                'card_token' => 'TOK-SEALED-2',
                'card_number_masked' => '**** **** **** 1234',
                'card_type' => 'uzcard',
                'status' => PaymentMethod::STATUS_ACTIVE,
                'verified_at' => now(),
            ]);
            $subscription = Subscription::query()->create([
                'user_id' => $user->getKey(),
                'plan_id' => App\Models\Plan::query()->where('code', 'premium')->value('id'),
                'status' => App\Enums\SubscriptionStatus::Active,
                'starts_at' => now()->subDay(),
                'ends_at' => now()->addMonth(),
                'auto_renew' => false,
                'payment_method_id' => $method->getKey(),
                'renewal_amount_minor' => 9600000,
            ]);

            return $this->actingAs($user)
                ->patch('/uz/payments/subscriptions/'.$subscription->getKey().'/auto-renew', ['auto_renew' => '1']);
        })(),

        'reconsent-screen' => $this->actingAs(User::factory()->create(['email_verified_at' => now()]))
            ->post('/uz/legal-consent', ['consent' => '1']),
    };

    expect($response->getStatusCode())->toBeLessThan(500, $path.' answered '.$response->getStatusCode());
})->with([
    'email-registration',
    'hosted-checkout',
    'saved-card-purchase',
    'auto-renew-toggle',
    'reconsent-screen',
]);

/*
 * The two non-HTTP callers. The backfill refuses with a non-zero exit; the panel's create page is
 * operator-facing and is allowed to surface the throw, but may never leave an account behind that
 * can sign in with no recorded acceptance.
 */
it('refuses the backfill rather than writing rows against text nobody published', function (): void {
    App\Models\LegalDocumentVersion::query()->delete();

    $this->artisan('consents:backfill --apply')->assertExitCode(1);

    expect(App\Models\UserConsent::query()->count())->toBe(0);
});

it('creates no account when the panel hits the same refusal', function (): void {
    unsealTheArchive();

    expect(fn () => app(ConsentService::class)->recordRegistrationAcceptance(
        User::factory()->make(['id' => 999_999]),
        new App\Services\Legal\ConsentContext('panel', 'uz'),
    ))->toThrow(App\Exceptions\LegalArchiveUnavailableException::class);
});
