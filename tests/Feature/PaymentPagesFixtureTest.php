<?php

use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\Refunds\RefundGatewayResult;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

function paymentPageMarkup(string $html): string
{
    $start = strrpos(substr($html, 0, (int) strpos($html, 'class="dashboard-page"')), '<div');
    $depth = 0;
    preg_match_all('#<div\b|</div>#', $html, $tags, PREG_OFFSET_CAPTURE, (int) $start);

    foreach ($tags[0] as [$tag, $offset]) {
        $depth += $tag === '</div>' ? -1 : 1;

        if ($depth === 0) {
            $markup = substr($html, (int) $start, $offset + strlen('</div>') - (int) $start);

            return (string) preg_replace(
                [
                    '/name="_token" value="[^"]*"/',
                    '/(csrfToken.*?u0022)\w{40}/',
                    '/confirm-modal-\w{10}/',
                    '/(referenceCountryIds\\\\u0022:\[)\d+/',
                    '#(/payments/(?:cards|subscriptions)/|"card-(?:renewal-stop|remove)-title-)\d+#',
                    '/[ \t]*\n\s*/',
                ],
                ['name="_token" value="token"', '$1token', 'confirm-modal-harness', '${1}1', '${1}1', "\n"],
                str_replace(rtrim(url('/'), '/').'/', '/', $markup),
            );
        }
    }

    return '';
}

it('keeps the payment pages of the browser specs equal to the rendered ones', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $this->seed(PlansSeeder::class);
    publishLegalArchive();
    activeLocalPaymentProviders();
    Http::preventStrayRequests();
    $this->travelTo('2026-12-25 14:05:00');
    URL::forceRootUrl('http://localhost');
    URL::forceScheme('http');
    config([
        'organizations.enabled' => true,
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.recurring_user_ids' => '',
    ]);
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();
    OrganizationTestSupport::openInvoices();
    $this->swap(Vite::class, new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null)
        {
            return new HtmlString('');
        }
    });

    $user = User::factory()->create(['email_verified_at' => now(), 'username' => 'fixture_buyer']);
    $plan = Plan::query()->where('code', 'vip')->sole();
    $provider = PaymentProvider::query()->where('code', 'click_card')->sole();
    $card = PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'FIXTURE-TOKEN',
        'card_number_masked' => '860000******0000',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
    ]);
    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_method_id' => $card->getKey(),
        'renewal_amount_minor' => 25_900_000,
        'status' => 'active',
        'source' => 'payment',
        'auto_renew' => true,
        'starts_at' => now(),
        'ends_at' => now()->addYear(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addYear(),
    ]);
    $order = [
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'subscription_id' => $subscription->getKey(),
        'amount_minor' => 25_900_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ];
    $intent = PaymentIntent::query()->create([...$order, 'public_id' => '01FIXTUREORDER000000000000', 'expires_at' => now()->addHour()]);
    $payment = Payment::query()->create([...$order, 'public_id' => 'PAY-20261225-MWMWMWMW', 'payment_intent_id' => $intent->getKey(), 'paid_at' => now()]);
    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => 'fixture-refund',
        'type' => 'refund',
        'status' => RefundGatewayResult::REFUNDED,
        'amount_minor' => 1_250_000,
    ]);
    $renewing = User::factory()->create(['email_verified_at' => now(), 'username' => 'fixture_renewing']);
    Subscription::query()->create([
        'user_id' => $renewing->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'lemon_squeezy',
        'provider_subscription_id' => 'fixture-subscription',
        'auto_renew' => true,
        'starts_at' => now(),
        'ends_at' => now()->addYear(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addYear(),
    ]);

    $rendered = [];

    foreach (['uz', 'de'] as $locale) {
        Cache::flush();
        $this->actingAs($user);
        $read = fn (string $path): string => paymentPageMarkup($this->get("/{$locale}{$path}")->assertOk()->getContent());

        $rendered["result-{$locale}"] = $read('/payments/return/click_card?intent='.$intent->public_id);
        $rendered["history-{$locale}"] = $read('/payments');
        $this->post("/{$locale}/checkout/team/select", ['seats' => 25, 'channel' => 'invoice']);
        $rendered["team-{$locale}"] = $read('/checkout/team');
        $this->actingAs($renewing);
        $rendered["renewing-{$locale}"] = $read('/payments');
    }

    expect($rendered)->each->toContain('dashboard-page');
    $path = base_path('tests/browser/support/payment-pages.fixture.json');

    if (getenv('PAYMENT_PAGES_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($rendered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    expect(json_decode((string) file_get_contents($path), true))->toBe($rendered);
});
