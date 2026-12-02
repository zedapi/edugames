<?php

use App\Models\Payment;
use App\Models\PaymentReceipt;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\PaymentReceiptService;
use App\Services\Billing\Providers\LemonSqueezyClient;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

// The provider serves both documents from its own domain, which is the only host the
// redirect follows.
const LEMON_SQUEEZY_SIGNED_INVOICE_URL = 'https://app.lemonsqueezy.com/invoices/SIGNED-9f3a2b';

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();

    Http::fake([
        'api.lemonsqueezy.com/v1/checkouts' => Http::response([
            'data' => ['id' => 'checkout-1', 'attributes' => ['url' => LemonSqueezyTestSupport::HOSTED_CHECKOUT_URL]],
        ], 201),
        'api.lemonsqueezy.com/v1/orders/*' => Http::response([
            'data' => ['attributes' => ['urls' => ['receipt' => LEMON_SQUEEZY_SIGNED_INVOICE_URL]]],
        ], 200),
    ]);
});

/**
 * @return array{0: User, 1: Payment}
 */
function lemonSqueezyPaidOrder(object $test): array
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::orderCreated($intent))
        ->assertOk()
        ->assertJsonPath('result', 'activated');

    return [$user, $intent->fresh()->payment];
}

/**
 * Every value the schema currently holds, so a signed link cannot hide in a column this
 * test did not think to name.
 */
function storedDatabaseHaystack(): string
{
    $tables = collect(DB::select("select name from sqlite_master where type = 'table'"))
        ->pluck('name')
        ->reject(fn (string $name): bool => str_starts_with($name, 'sqlite_'));

    // A JSON column is encoded twice on the way out, so the slashes are unescaped before
    // the needle is looked for.
    return str_replace(['\\/', '\\\\/'], '/', $tables
        ->map(fn (string $table): string => (string) json_encode(DB::table($table)->get()))
        ->implode("\n"));
}

it('generates the provider invoice link per click and stores it nowhere', function (): void {
    [$user, $payment] = lemonSqueezyPaidOrder($this);

    $url = route('payments.provider_invoice', ['locale' => 'uz', 'payment' => $payment->public_id]);

    $logged = [];
    $log = Log::spy();
    $log->shouldReceive('debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency', 'log', 'write')
        ->andReturnUsing(function (mixed ...$arguments) use (&$logged): void {
            $logged[] = (string) json_encode($arguments, JSON_UNESCAPED_SLASHES);
        });
    // A named channel is the same leak by another route, so `channel()` writes land in the
    // captured set instead of fataling on an unstubbed null.
    $log->shouldReceive('channel')->andReturnSelf();

    $this->actingAs($user)->get($url)->assertRedirect(LEMON_SQUEEZY_SIGNED_INVOICE_URL);
    $this->actingAs($user)->get($url)->assertRedirect(LEMON_SQUEEZY_SIGNED_INVOICE_URL);

    $generateCalls = collect(Http::recorded())
        ->filter(fn (array $pair): bool => $pair[0]->method() === 'GET'
            && str_contains((string) $pair[0]->url(), '/v1/orders/'))
        ->count();

    // Per click, never cached and never stored: the link is signed and short-lived.
    expect($generateCalls)->toBe(2)
        ->and(storedDatabaseHaystack())->not->toContain(LEMON_SQUEEZY_SIGNED_INVOICE_URL)
        ->and(storedDatabaseHaystack())->not->toContain('SIGNED-9f3a2b');

    $auditPayloads = DB::table('webhook_events')->pluck('payload')->implode("\n");

    expect($auditPayloads)->not->toBeEmpty()
        ->and($auditPayloads)->not->toContain('SIGNED-9f3a2b');

    // The log channel is the other place a signed capability link can outlive the click.
    $loggedArguments = implode("\n", $logged);

    expect($loggedArguments)->not->toContain('SIGNED-9f3a2b')
        ->and($loggedArguments)->not->toContain('app.lemonsqueezy.com/invoices')
        ->and($loggedArguments)->not->toContain('"receipt"');
});

/**
 * SEC-12: both addresses come back from an external service and are handed straight to a
 * redirect. A host outside the provider's own domain — `lemonsqueezy.com.attacker.example`
 * passes a naive prefix or substring test — turns that redirect into this application's
 * own open redirect, so it is refused instead of followed.
 */
it('follows the portal address only while it stays on the provider domain', function (): void {
    [$user] = lemonSqueezyPaidOrder($this);

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $portalUrl = route('payments.subscription.portal', [
        'locale' => 'uz',
        'subscription' => $subscription->getKey(),
    ]);

    Http::fakeSequence('api.lemonsqueezy.com/v1/subscriptions/*')
        ->push(['data' => ['attributes' => ['urls' => ['customer_portal' => 'https://store.lemonsqueezy.com/billing?signature=OK']]]], 200)
        ->push(['data' => ['attributes' => ['urls' => ['customer_portal' => 'https://lemonsqueezy.com.attacker.example/billing']]]], 200)
        ->push(['data' => ['attributes' => ['urls' => ['customer_portal' => 'http://store.lemonsqueezy.com/billing']]]], 200);

    $this->actingAs($user)->get($portalUrl)->assertRedirect('https://store.lemonsqueezy.com/billing?signature=OK');

    foreach ([1, 2] as $refused) {
        $response = $this->actingAs($user)
            ->from(route('payments.index', ['locale' => 'uz']))
            ->get($portalUrl)
            ->assertRedirect(route('payments.index', ['locale' => 'uz']));

        expect($response->getSession()->get('error'))->toBe(__('billing.errors.provider_unavailable'));
    }
});

/**
 * Only a provider that answered "no such subscription" will never answer differently. A
 * transport failure, a bad minute on the provider's side, a body without the link, and a
 * link this application refused itself are all retryable, so sending those buyers to the
 * support desk routes them to a queue that cannot help them.
 */
it('separates a subscription the provider does not know from every retryable portal failure', function (
    callable $answer,
    string $expectedKey,
): void {
    [$user] = lemonSqueezyPaidOrder($this);

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );

    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => $answer]);

    $response = $this->actingAs($user)
        ->from(route('payments.index', ['locale' => 'uz']))
        ->get(route('payments.subscription.portal', [
            'locale' => 'uz',
            'subscription' => $subscription->getKey(),
        ]))
        ->assertRedirect(route('payments.index', ['locale' => 'uz']));

    expect($response->getSession()->get('error'))->toBe(__('billing.errors.'.$expectedKey));
})->with([
    'the provider says the subscription does not exist' => [
        fn (): mixed => Http::response(['errors' => [['status' => '404']]], 404),
        'provider_subscription_unknown',
    ],
    'the provider fails on its own side' => [
        fn (): mixed => Http::response([], 503),
        'provider_unavailable',
    ],
    'the provider answers without a portal link' => [
        fn (): mixed => Http::response(['data' => ['attributes' => ['urls' => []]]], 200),
        'provider_unavailable',
    ],
    'the portal link leaves the provider domain' => [
        fn (): mixed => Http::response([
            'data' => ['attributes' => ['urls' => ['customer_portal' => 'https://lemonsqueezy.com.attacker.example/billing']]],
        ], 200),
        'provider_unavailable',
    ],
    'the provider cannot be reached at all' => [
        fn (): never => throw new ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds'),
        'provider_unavailable',
    ],
]);
it('refuses the provider invoice of a payment the requester does not own', function (): void {
    [, $payment] = lemonSqueezyPaidOrder($this);
    $stranger = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($stranger)
        ->get(route('payments.provider_invoice', ['locale' => 'uz', 'payment' => $payment->public_id]))
        ->assertNotFound();
});

it('still serves the platform receipt for a payment on this rail', function (): void {
    Storage::fake('local');

    [$user, $payment] = lemonSqueezyPaidOrder($this);

    $receipt = app(PaymentReceiptService::class)->generate($payment->fresh(), 'uz');

    expect($receipt)->toBeInstanceOf(PaymentReceipt::class)
        ->and(Storage::disk($receipt->disk)->exists($receipt->path))->toBeTrue();

    $response = $this->actingAs($user)
        ->get(route('payments.receipts.download', ['locale' => 'uz', 'payment' => $payment->public_id]))
        ->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('application/pdf');
});

/**
 * A transport failure never produces a response, so before this line the rail failed
 * silently: the buyer saw the generic unavailable message and the log held nothing to
 * separate a broken CA bundle from a provider outage.
 */
it('records a provider transport class without retaining exception or previous text', function (): void {
    [$user, $payment] = lemonSqueezyPaidOrder($this);

    $transportSecret = 'Bearer fake-lemon-transport-secret';
    $previousSecret = 'https://provider.example.test/receipt?signature=fake-lemon-signature';

    Http::fake([
        'api.lemonsqueezy.com/v1/orders/*' => fn (): never => throw new ConnectionException(
            $transportSecret,
            60,
            new RuntimeException($previousSecret),
        ),
    ]);

    $logged = [];
    $log = Log::spy();
    $log->shouldReceive('debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency', 'log', 'write')
        ->andReturnUsing(function (mixed ...$arguments) use (&$logged): void {
            $logged[] = (string) json_encode($arguments, JSON_UNESCAPED_SLASHES);
        });
    $log->shouldReceive('channel')->andReturnSelf();

    $this->actingAs($user)
        ->from(url('/uz/payments'))
        ->get(route('payments.provider_invoice', ['locale' => 'uz', 'payment' => $payment->public_id]))
        ->assertRedirect(url('/uz/payments'))
        ->assertSessionHas('error');

    $loggedArguments = implode("\n", $logged);

    expect($loggedArguments)->toContain('lemon_squeezy.api_call_unreachable')
        ->and($loggedArguments)->toContain('"path":"orders')
        ->and($loggedArguments)->not->toContain('ls-test-api-key')
        ->and($loggedArguments)->not->toContain($transportSecret)
        ->and($loggedArguments)->not->toContain($previousSecret)
        ->and($loggedArguments)->toContain('ConnectionException')
        ->and($loggedArguments)->toContain('60');
});

/**
 * A renewal charge is a subscription invoice, and the provider names the buyer's copy of
 * it `urls.invoice_url` rather than the order's `urls.receipt`. The order key is proven by
 * the first case in this file; this is the other half, so neither key is a shared guess.
 */
it('reads the renewal document under the subscription-invoice key', function (): void {
    $url = 'https://app.lemonsqueezy.com/my-orders/order-uuid/subscription-invoice/4242';

    Http::fake([
        'api.lemonsqueezy.com/v1/subscription-invoices/*' => Http::response([
            'data' => ['attributes' => ['urls' => ['invoice_url' => $url]]],
        ], 200),
    ]);

    $result = app(LemonSqueezyClient::class)->invoiceUrl('subscription-invoices', '4242');

    expect($result['ok'])->toBeTrue()
        ->and($result['url'])->toBe($url);

    $call = collect(Http::recorded())
        ->first(fn (array $pair): bool => str_contains((string) $pair[0]->url(), 'subscription-invoices'));

    // The seller-side generator is never called: it renders from billing requisites this
    // application does not hold, and returns a link that answers 302 to the provider login.
    expect($call[0]->method())->toBe('GET')
        ->and($call[0]->url())->not->toContain('generate-invoice');
});

it('refuses a charge resource the provider serves no buyer document for', function (): void {
    $result = app(LemonSqueezyClient::class)->invoiceUrl('refunds', '4242');

    expect($result['ok'])->toBeFalse()
        ->and($result['error'])->toBe('invoice_resource_unsupported')
        ->and(Http::recorded())->toHaveCount(0);
});
