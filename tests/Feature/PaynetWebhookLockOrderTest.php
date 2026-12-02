<?php

use App\Enums\PaymentStatus;
use App\Models\PaymentTransaction;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);

    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);
});

/**
 * SQLite compiles no lock clause, so the grammar is swapped for one that marks it.
 *
 * @return list<string>
 */
function paynetLockOrderQueries(callable $callback): array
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

// Perform locks intent, payment, transaction; a Cancel taking the same rows in the opposite
// order deadlocks with a concurrent Perform retry of the settled transaction.
it('locks intent, payment and transaction in the perform order when cancelling', function (): void {
    [, $plan, $provider, $intent, $payment] = idempotencyBoundIntent('paynet', [
        'account' => 'PAYNET-LOCK-ORDER',
        'order_id' => 'PAYNET-LOCK-ORDER',
    ], 'PAYNET-LOCK-ORDER');

    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => '778901',
        'type' => 'charge',
        'status' => 'prepared',
        'amount_minor' => $plan->price_minor,
        'payload' => ['prepared' => true],
    ]);

    $queries = paynetLockOrderQueries(function (): void {
        test()->withBasicAuth('paynet-user', 'paynet-pass')
            ->postJson('/payments/paynet/webhook', [
                'jsonrpc' => '2.0',
                'id' => 8,
                'method' => 'CancelTransaction',
                'params' => ['serviceId' => 'paynet-service', 'transactionId' => '778901'],
            ])
            ->assertOk()
            ->assertJsonPath('result.transactionState', 2);
    });

    $lockedTables = collect($queries)
        ->filter(fn (string $sql): bool => str_contains($sql, '/* for update */'))
        ->map(fn (string $sql): string => preg_match('/from "([a-z_]+)"/', $sql, $match) === 1 ? $match[1] : $sql)
        ->unique()
        ->values()
        ->all();

    expect($lockedTables)->toBe(['payment_intents', 'payments', 'payment_transactions'])
        ->and($intent->fresh()->status)->toBe('cancelled')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Cancelled);
});
