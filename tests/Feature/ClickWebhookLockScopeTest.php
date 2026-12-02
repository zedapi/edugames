<?php

use App\Models\PaymentTransaction;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Billing\RowLockQueryLog;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);
});

/**
 * SQLite compiles no lock clause, so the grammar is swapped for one that marks it.
 *
 * @return list<string>
 */
function clickLockScopeQueries(callable $callback): array
{
    $connection = DB::connection();
    $originalGrammar = $connection->getQueryGrammar();
    $queries = [];

    $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value): string
        {
            return $value ? '/* for update */' : '';
        }
    });

    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    try {
        $callback();
    } finally {
        $connection->setQueryGrammar($originalGrammar);
    }

    return $queries;
}

// The locked read is served by payment_transactions_provider_id_external_id_unique only when
// the provider is a predicate on the row; an EXISTS the optimizer may not turn into a
// semi-join leaves a scan that next-key-locks the table for the whole Complete.
it('locks the click transaction through the provider-scoped unique key alone', function (): void {
    [, $plan, $provider, , $payment] = idempotencyBoundIntent('click', [
        'merchant_trans_id' => 'CLICK-LOCK-SCOPE',
        'transaction_param' => 'CLICK-LOCK-SCOPE',
        'order_id' => 'CLICK-LOCK-SCOPE',
    ], 'CLICK-LOCK-SCOPE');

    $transaction = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => '30021',
        'type' => 'charge',
        'status' => 'prepared',
        'amount_minor' => $plan->price_minor,
        'payload' => ['merchant_trans_id' => 'CLICK-LOCK-SCOPE'],
    ]);

    $payload = [
        'click_trans_id' => 30021,
        'service_id' => 'service-1',
        'click_paydoc_id' => 20021,
        'merchant_trans_id' => 'CLICK-LOCK-SCOPE',
        'merchant_prepare_id' => $transaction->getKey(),
        'amount' => Money::major((int) $plan->price_minor),
        'action' => 1,
        'error' => 0,
        'sign_time' => (string) now()->timestamp,
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'click-secret', true);

    $queries = clickLockScopeQueries(function () use ($payload): void {
        postJson('/payments/click/webhook', $payload)
            ->assertOk()
            ->assertJsonPath('error', 0);
    });

    $locked = collect($queries)->first(fn (string $sql): bool => str_contains($sql, 'from "payment_transactions"')
        && str_contains($sql, '/* for update */'));

    expect($locked)->not->toBeNull()
        ->and($locked)->toContain('"provider_id" in (')
        ->and($locked)->not->toContain('exists (select');
});

/**
 * The one order both Click actions take their row locks in. Complete() already held it;
 * prepare() took the intent before the transaction, which is the other half of the
 * deadlock pair a concurrent Prepare and Complete of one order form.
 *
 * @return list<string>
 */
function clickLockOrder(): array
{
    return ['payment_transactions', 'payments', 'payment_intents'];
}

/**
 * @param  list<string>  $statements
 * @return list<string>
 */
function clickLockedTables(array $statements): array
{
    return collect(RowLockQueryLog::locked($statements))
        ->map(fn (string $sql): string => preg_match('/from "([a-z_]+)"/', $sql, $match) === 1 ? $match[1] : $sql)
        ->filter(fn (string $table): bool => in_array($table, clickLockOrder(), true))
        ->unique()
        ->values()
        ->all();
}

// retro-13: DB-03 fixed the Paynet half of this seam and left Click's open, so both actions
// are driven here. SQLite holds no row locks, so the compiled statement order under the
// lock-marking grammar is the only channel able to show a lock order at all (retro-11).
it('takes the click row locks in one order on both webhook actions', function (string $action, array $expected): void {
    [, $plan, $provider, , $payment] = idempotencyBoundIntent('click', [
        'merchant_trans_id' => 'CLICK-LOCK-ORDER',
        'transaction_param' => 'CLICK-LOCK-ORDER',
        'order_id' => 'CLICK-LOCK-ORDER',
    ], 'CLICK-LOCK-ORDER');

    $transaction = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => '30031',
        'type' => 'charge',
        'status' => 'prepared',
        'amount_minor' => $plan->price_minor,
        'payload' => ['merchant_trans_id' => 'CLICK-LOCK-ORDER'],
    ]);

    $payload = [
        'click_trans_id' => $action === 'complete' ? 30031 : 30032,
        'service_id' => 'service-1',
        'click_paydoc_id' => 20031,
        'merchant_trans_id' => 'CLICK-LOCK-ORDER',
        'merchant_prepare_id' => $transaction->getKey(),
        'amount' => Money::major((int) $plan->price_minor),
        'action' => $action === 'complete' ? 1 : 0,
        'error' => 0,
        'sign_time' => now()->format('Y-m-d H:i:s'),
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'click-secret', $action === 'complete');

    $statements = RowLockQueryLog::capture(function () use ($payload): void {
        postJson('/payments/click/webhook', $payload)
            ->assertOk()
            ->assertJsonPath('error', 0);
    });

    // The dataset row itself is held to the one order, so an expectation cannot be
    // "corrected" into the order the finding names.
    expect(clickLockedTables($statements))->toBe($expected)
        ->and($expected)->toBe(array_values(array_intersect(clickLockOrder(), $expected)));
})->with([
    'prepare opening a new click_trans_id' => ['prepare', ['payment_transactions', 'payments', 'payment_intents']],
    'complete of the prepared transaction' => ['complete', ['payment_transactions', 'payments', 'payment_intents']],
]);
