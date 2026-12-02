<?php

use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\Plan;
use App\Models\User;
use App\Services\Auth\IpLocationService;
use App\Support\RequestCountry;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
});

function ppcLookupReturns(array $byIp): void
{
    app()->instance(IpLocationService::class, new class($byIp) extends IpLocationService
    {
        public function __construct(private readonly array $byIp) {}

        public function details(string $ipAddress): array
        {
            return $this->byIp[$ipAddress] ?? [];
        }
    });

    app()->forgetInstance(RequestCountry::class);
}

it('indexes the purchase-time country for the queries the funnel issues', function (): void {
    expect(Schema::hasColumn('payment_intents', 'country_code'))->toBeTrue()
        ->and(Schema::hasColumn('payments', 'country_code'))->toBeTrue()
        ->and(Schema::hasIndex('payment_intents', 'payment_intents_created_country_idx'))->toBeTrue()
        ->and(Schema::hasIndex('payments', 'payments_status_paid_at_country_idx'))->toBeTrue();
});

it('creates the index on a re-run that already carries the column', function (): void {
    Schema::table('payments', function (Illuminate\Database\Schema\Blueprint $table): void {
        $table->dropIndex('payments_status_paid_at_country_idx');
    });

    expect(Schema::hasIndex('payments', 'payments_status_paid_at_country_idx'))->toBeFalse();

    ppcMigration()->up();

    expect(Schema::hasColumn('payments', 'country_code'))->toBeTrue()
        ->and(Schema::hasIndex('payments', 'payments_status_paid_at_country_idx'))->toBeTrue();
});

it('refuses to roll the purchase-country column back', function (): void {
    expect(fn () => ppcMigration()->down())
        ->toThrow(RuntimeException::class, 'forward-only');

    expect(Schema::hasColumn('payments', 'country_code'))->toBeTrue()
        ->and(Schema::hasColumn('payment_intents', 'country_code'))->toBeTrue();
});

it('stamps the resolved country on the intent and the payment at checkout', function (): void {
    ppcLookupReturns(['203.0.113.7' => ['country_code' => 'us']]);
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->post('/uz/checkout', ['plan_code' => $plan->code, 'payment_method' => 'paynet'])
        ->assertRedirect();

    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();
    $payment = Payment::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

    expect($intent->country_code)->toBe('US')
        ->and($payment->country_code)->toBe('US')
        ->and($intent->geoip_context['country_code'] ?? null)->toBe('us');
});

it('leaves the country null rather than guessing when the address does not resolve', function (): void {
    ppcLookupReturns([]);
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->post('/uz/checkout', ['plan_code' => $plan->code, 'payment_method' => 'paynet'])
        ->assertRedirect();

    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

    expect($intent->country_code)->toBeNull();
});

function ppcMigration(): object
{
    return require base_path('database/migrations/2026_10_24_120000_add_country_code_to_payment_tables.php');
}

it('backfills a historical row from the geo context it already carried', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'amount_minor' => 2900000,
        'currency' => 'UZS',
        'status' => 'pending',
        'client_ip' => '203.0.113.7',
        'geoip_context' => ['country_code' => 'hk'],
    ]);

    $intent->newQuery()->whereKey($intent->getKey())->update(['country_code' => null]);

    ppcMigration()->up();

    expect($intent->fresh()->country_code)->toBe('HK');
});

it('backfills every eligible row, not only the first chunk', function (): void {
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $user = User::factory()->create();
    $rows = [];

    for ($i = 0; $i < 1200; $i++) {
        $rows[] = [
            'public_id' => (string) Str::ulid(),
            'user_id' => $user->getKey(),
            'plan_id' => $plan->getKey(),
            'amount_minor' => 1000,
            'currency' => 'UZS',
            'status' => 'pending',
            'geoip_context' => json_encode(['country_code' => 'US']),
            'country_code' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    foreach (array_chunk($rows, 300) as $slice) {
        DB::table('payment_intents')->insert($slice);
    }

    ppcMigration()->up();

    expect(DB::table('payment_intents')->whereNull('country_code')->count())->toBe(0)
        ->and(DB::table('payment_intents')->where('country_code', 'US')->count())->toBe(1200);
});

it('stamps every distinct country of a chunk, not only the first', function (): void {
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $user = User::factory()->create();
    $codes = ['US', 'HK', 'UZ', 'DE'];
    $rows = [];

    for ($i = 0; $i < 800; $i++) {
        $rows[] = [
            'public_id' => (string) Str::ulid(),
            'user_id' => $user->getKey(),
            'plan_id' => $plan->getKey(),
            'amount_minor' => 1000,
            'currency' => 'UZS',
            'status' => 'pending',
            'geoip_context' => json_encode(['country_code' => $codes[$i % 4]]),
            'country_code' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    foreach (array_chunk($rows, 200) as $slice) {
        DB::table('payment_intents')->insert($slice);
    }

    ppcMigration()->up();

    expect(DB::table('payment_intents')->whereNull('country_code')->count())->toBe(0);

    foreach ($codes as $code) {
        expect(DB::table('payment_intents')->where('country_code', $code)->count())->toBe(200);
    }
});

it('leaves a backfilled payment null when the intent it names belongs to another account', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $owner->getKey(),
        'plan_id' => $plan->getKey(),
        'amount_minor' => 2900000,
        'currency' => 'UZS',
        'status' => 'pending',
        'country_code' => 'HK',
    ]);

    $payment = Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $stranger->getKey(),
        'plan_id' => $plan->getKey(),
        'amount_minor' => 2900000,
        'currency' => 'UZS',
        'status' => 'pending',
    ]);

    $payment->newQuery()->whereKey($payment->getKey())->update([
        'payment_intent_id' => $intent->getKey(),
        'country_code' => null,
    ]);

    ppcMigration()->up();

    expect($payment->fresh()->country_code)->toBeNull();
});

it('restores a payment country from the intent it belongs to when its own context has none', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'amount_minor' => 2900000,
        'currency' => 'UZS',
        'status' => 'pending',
        'country_code' => 'HK',
    ]);

    $payment = Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'amount_minor' => 2900000,
        'currency' => 'UZS',
        'status' => 'pending',
    ]);

    $payment->newQuery()->whereKey($payment->getKey())->update(['country_code' => null]);

    ppcMigration()->up();

    expect($payment->fresh()->country_code)->toBe('HK');
});
