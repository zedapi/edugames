<?php

use App\Models\DailyUserActivityStat;
use App\Models\Payment;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
});

function frdActivity(User $user, string $event, string $contextKey): void
{
    DailyUserActivityStat::query()->create([
        'stat_date' => '2026-10-20',
        'actor_key' => 'u:'.$user->getKey(),
        'user_id' => $user->getKey(),
        'event_key' => $event,
        'context_key' => $contextKey,
        'total_count' => 1,
    ]);
}

function frdPayment(User $user, string $providerCode, string $planCode, int $amountMinor, string $currency): void
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();

    Payment::query()->create([
        'public_id' => 'pay-frd-'.$providerCode.'-'.$planCode.'-'.$amountMinor,
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => PaymentProvider::query()->firstOrCreate(
            ['code' => $providerCode],
            ['name' => $providerCode, 'is_active' => true],
        )->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => $currency,
        'status' => 'paid',
        'paid_at' => '2026-10-20 10:00:00',
    ]);
}

/** @return array<string, mixed> */
function frdReport(array $options = []): array
{
    $status = Artisan::call('analytics:country-funnel', array_merge([
        '--json' => true,
        '--from' => '2026-10-20',
        '--to' => '2026-10-20',
    ], $options));

    expect($status)->toBe(0);

    return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The elasticity control the price change needs: a per-rail, per-plan checkout-start → paid
 * comparison taken before and after. Only two of the five steps carry a rail in their stored
 * context, so the others stay unfiltered rather than reporting three zeros.
 */
it('counts only the named rail on the steps whose context carries one', function (): void {
    $local = User::factory()->create();
    $foreign = User::factory()->create();

    frdActivity($local, DailyAnalyticsService::EVENT_PRICING_VIEWED, '');
    frdActivity($local, DailyAnalyticsService::EVENT_CHECKOUT_START, 'paynet:premium');
    frdActivity($local, DailyAnalyticsService::EVENT_PAYMENT_SUCCESS, 'paynet');
    frdActivity($foreign, DailyAnalyticsService::EVENT_PRICING_VIEWED, '');
    frdActivity($foreign, DailyAnalyticsService::EVENT_CHECKOUT_START, 'lemon_squeezy:premium');
    frdActivity($foreign, DailyAnalyticsService::EVENT_PAYMENT_SUCCESS, 'lemon_squeezy');

    frdPayment($local, 'paynet', 'premium', 6_900_000, 'UZS');
    frdPayment($foreign, 'lemon_squeezy', 'premium', 1199, 'USD');

    $report = frdReport(['--provider' => 'lemon_squeezy']);
    $row = collect($report['rows'])->firstWhere('country', '');

    expect((int) $row['checkout_start'])->toBe(1)
        ->and((int) $row['payment_success'])->toBe(1)
        ->and((int) $row['pricing_viewed'])->toBe(2)
        ->and((int) $row['cash_payments'])->toBe(1)
        ->and($report['plans'])->toHaveCount(1)
        ->and($report['plans'][0]['plan_code'])->toBe('premium')
        ->and($report['plans'][0]['currency'])->toBe('USD')
        ->and((int) $report['plans'][0]['amount_minor'])->toBe(1199)
        ->and($report['notes']['provider'])->toContain('rail');
});

it('reports every rail when none is named', function (): void {
    $local = User::factory()->create();
    $foreign = User::factory()->create();

    frdActivity($local, DailyAnalyticsService::EVENT_CHECKOUT_START, 'paynet:premium');
    frdActivity($foreign, DailyAnalyticsService::EVENT_CHECKOUT_START, 'lemon_squeezy:premium');
    frdPayment($local, 'paynet', 'premium', 6_900_000, 'UZS');

    $report = frdReport();
    $row = collect($report['rows'])->firstWhere('country', '');

    expect((int) $row['checkout_start'])->toBe(2)
        ->and($report['plans'] ?? [])->toBe([]);
});
