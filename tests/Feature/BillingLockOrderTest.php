<?php

use App\Enums\PaymentStatus;
use App\Jobs\SendPaymentReceiptEmailJob;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\PremiumOffer;
use App\Models\PremiumOfferCampaign;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Auth\AdminUserManagementService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\RefundRules;
use App\Services\Billing\RefundService;
use App\Services\Billing\SubscriptionQueue;
use App\Services\Profile\AccountDeletionService;
use App\Support\Money;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Billing\RowLockQueryLog;
use Tests\Feature\Billing\SubscriptionQueueTestSupport;

uses(RefreshDatabase::class, SubscriptionQueueTestSupport::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->bootQueueScenario();
    config(['broadcasting.default' => 'null', 'edugames.payments.click.merchant_id' => 'merchant-1']);
    PaymentProvider::query()->updateOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => true]);
    $this->openAdminPanel();
});

function lockBuyer(): User
{
    return User::factory()->create(['email_verified_at' => now()]);
}

function lockPay(User $user, string $plan): Payment
{
    $intent = app(CheckoutService::class)->createIntent($user->fresh(), $plan, 'click', null)['intent']->fresh();
    app(CheckoutService::class)->confirmPaid($intent, 'charge-'.$intent->public_id, []);

    return Payment::query()->where('payment_intent_id', $intent->getKey())->firstOrFail();
}

function unlockedReads(Closure $action): array
{
    DB::connection()->setQueryGrammar(new class(DB::connection()) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value)
        {
            return $value ? '/* locked */' : '';
        }
    });
    DB::flushQueryLog();
    DB::enableQueryLog();
    $action();
    DB::disableQueryLog();
    $reads = collect(DB::getQueryLog())->pluck('query')
        ->filter(fn (string $sql): bool => preg_match('/^select .*? from "(payments|promo_code_redemptions)"/', $sql) === 1);
    expect($reads)->not->toBeEmpty();

    return $reads->reject(fn (string $sql): bool => str_contains($sql, '/* locked */'))->values()->all();
}

it('expires pending orders in a transaction of their own that ends before the account closure begins', function (string $door): void {
    $user = lockBuyer();
    $intent = app(CheckoutService::class)->createIntent($user, 'plus', 'click', null)['intent'];
    $baseline = DB::transactionLevel();
    $opened = 0;
    $writes = [];
    Event::listen(TransactionBeginning::class, function () use (&$opened, $baseline): void {
        $opened += DB::transactionLevel() === $baseline + 1 ? 1 : 0;
    });
    DB::listen(function ($query) use (&$writes, &$opened, $baseline): void {
        if (preg_match('/^update "(payment_intents|payments|users)"/', $query->sql, $table) === 1) {
            $writes[DB::transactionLevel() > $baseline ? $opened : 0][] = $table[1];
        }
    });

    $door === 'admin'
        ? app(AdminUserManagementService::class)->softDeleteByAdmin(auth('admin')->user(), $user)
        : app(AccountDeletionService::class)->delete($user);

    $order = collect($writes)->filter(fn (array $tables): bool => in_array('payment_intents', $tables, true));
    $closure = collect($writes)->filter(fn (array $tables): bool => in_array('users', $tables, true));

    expect($intent->fresh()->status)->toBe('expired')
        ->and($intent->payment->fresh()->status)->toBe(PaymentStatus::Expired)
        ->and($order->values()->all())->toBe([['payment_intents', 'payments']])
        ->and($order->keys()->first())->toBeGreaterThan(0)
        ->and($closure)->not->toBeEmpty()
        ->and($closure->keys()->min())->toBeGreaterThan($order->keys()->first());
})->with(['self', 'admin']);

function expiringOrder(string $path): array
{
    $user = lockBuyer();
    $intent = app(CheckoutService::class)->createIntent($user, 'plus', 'click', null)['intent']->fresh();
    $service = app(CheckoutService::class);

    if ($path === 'campaign') {
        $intent->forceFill(['metadata' => array_merge((array) $intent->metadata, ['campaign_discount_minor' => 100])])->save();
        $keep = $service->createIntent($user, 'plus', 'click', null)['intent']->fresh();
    }

    if ($path === 'overdue') {
        $intent->forceFill(['expires_at' => now()->subMinute()])->save();
    }

    return [$intent, match ($path) {
        'closed account' => fn () => $service->expireOrdersFor((int) $user->getKey()),
        'campaign' => fn () => (new ReflectionMethod($service, 'expireOtherPendingCampaignIntents'))->invoke($service, $user, $keep),
        'overdue' => fn () => $service->expirePendingIntents(),
    }];
}

it('keeps an order open when its payment cannot be expired with it', function (string $path): void {
    [$intent, $expire] = expiringOrder($path);
    DB::statement('CREATE TRIGGER refuse_payment_expiry BEFORE UPDATE OF status ON payments BEGIN SELECT RAISE(ABORT, \'payment write failed\'); END');

    expect($expire)->toThrow(QueryException::class, 'payment write failed');
    DB::statement('DROP TRIGGER refuse_payment_expiry');

    expect($intent->fresh()->status)->toBe('pending')
        ->and($intent->payment->fresh()->status)->toBe(PaymentStatus::Pending);

    $expire();

    expect($intent->fresh()->status)->toBe('expired')
        ->and($intent->payment->fresh()->status)->toBe(PaymentStatus::Expired);
})->with(['closed account', 'campaign', 'overdue']);

it('leaves a payment that is already paid as paid when its order expires', function (string $path): void {
    [$intent, $expire] = expiringOrder($path);
    $intent->payment->forceFill(['status' => PaymentStatus::Paid->value])->save();

    $expire();

    expect($intent->fresh()->status)->toBe('expired')
        ->and($intent->payment->fresh()->status)->toBe(PaymentStatus::Paid);
})->with(['closed account', 'campaign', 'overdue']);

it('locks the payment before it expires the order', function (string $path): void {
    [$intent, $expire] = expiringOrder($path);

    $statements = RowLockQueryLog::capture($expire);

    $paymentLock = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "payments"') && str_contains($sql, RowLockQueryLog::MARKER));
    $orderWrite = collect($statements)->search(fn (string $sql): bool => str_starts_with($sql, 'update "payment_intents"'));

    expect($intent->fresh()->status)->toBe('expired')
        ->and($paymentLock)->toBeInt()
        ->and($orderWrite)->toBeInt()
        ->and($paymentLock)->toBeLessThan($orderWrite);
})->with(['closed account', 'campaign', 'overdue']);

it('asks for three attempts and settles the same on a second run', function (): void {
    $user = lockBuyer();
    $intent = app(CheckoutService::class)->createIntent($user, 'plus', 'click', null)['intent']->fresh();
    $manager = DB::getFacadeRoot();
    $proxy = new class($manager)
    {
        public array $asked = [];

        public function __construct(private readonly object $manager) {}

        public function transaction(Closure $callback, int $attempts = 1): mixed
        {
            $this->asked[] = $attempts;
            $connection = $this->manager->connection();

            if ($attempts === 3) {
                $connection->beginTransaction();
                $callback($connection);
                $connection->rollBack();
            }

            return $connection->transaction($callback);
        }

        public function __call(string $method, array $arguments): mixed
        {
            return $this->manager->{$method}(...$arguments);
        }
    };
    DB::swap($proxy);
    $settled = null;

    app(CheckoutService::class)->confirmPaid($intent, 'retry-1', [], settled: $settled);
    DB::swap($manager);

    expect($proxy->asked[0])->toBe(3)
        ->and($settled)->toBeTrue()
        ->and($intent->fresh()->status)->toBe('paid')
        ->and(Subscription::query()->where('user_id', $user->getKey())->where('source', 'payment')->count())->toBe(1);
});

it('leaves a taken card charge for the reconcile when recording it fails', function (): void {
    $user = lockBuyer();
    $card = PaymentMethod::query()->create(['user_id' => $user->getKey(), 'provider' => 'click_card', 'card_token' => 'TOK-LOCK', 'card_number_masked' => '**** 1234', 'card_type' => 'uzcard', 'status' => PaymentMethod::STATUS_ACTIVE, 'verified_at' => now()]);
    $this->fakeClick(clickAnswer(987654, 2), clickAnswer(987654, 2));
    $failures = 2;
    Subscription::creating(function () use (&$failures): void {
        if ($failures > 0) {
            $failures--;

            throw new RuntimeException('lock wait');
        }
    });

    expect(app(CheckoutService::class)->chargeWithToken($user, 'plus', $card, null, false)['status'])->toBe('pending');
    $intent = App\Models\PaymentIntent::query()->where('user_id', $user->getKey())->sole();
    expect(data_get($intent->metadata, 'charge_pending'))->toBeTrue();

    $this->travel(30)->minutes();
    app(CheckoutService::class)->reconcilePendingCardCharges();
    $this->travel(30)->minutes();
    app(CheckoutService::class)->reconcilePendingCardCharges();

    expect($intent->fresh()->status)->toBe('paid')
        ->and($intent->payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::CARD_CHARGE_UNCONFIRMED)->count())->toBe(1);
});

it('reads payments and redemptions under a lock after a lock wait', function (string $path): void {
    $user = lockBuyer();
    $first = lockPay($user, 'plus');
    $second = lockPay($user, 'premium');
    $row = Subscription::query()->findOrFail($second->subscription_id);
    $promo = App\Models\PromoCode::query()->create(['code' => 'LOCK', 'discount_type' => 'percent', 'discount_value' => 10, 'per_user_limit' => 1, 'is_active' => true]);
    $end = $row->current_period_ends_at->copy()->addDays(10);
    $row->forceFill(['current_period_ends_at' => $end, 'ends_at' => $end])->save();
    $intent = $second->intent;
    $intent->metadata = array_merge((array) $intent->metadata, ['promo' => ['id' => $promo->getKey()]]);
    $call = function (string $class, ?object $on, string $method, array $arguments): void {
        DB::transaction(fn () => (new ReflectionMethod($class, $method))->invoke($on, ...$arguments));
    };

    $unlocked = unlockedReads(match ($path) {
        'moved periods' => fn () => $call(SubscriptionQueue::class, null, 'movePaidPeriods', [(int) $row->getKey(), 60]),
        'upgrade basis' => fn () => $call(RefundRules::class, null, 'settledBefore', [$second, true]),
        'second purchase' => fn () => $call(CheckoutService::class, app(CheckoutService::class), 'awaitsProviderLink', [$row, $intent]),
        'refunded time' => fn () => $call(RefundService::class, app(RefundService::class), 'removeRefundedTime', [$row, $second, RefundRules::freePlan(), 'refund']),
    });

    expect($unlocked)->toBe([]);
})->with(['moved periods', 'upgrade basis', 'second purchase', 'refunded time']);

it('locks the per-user redemption count and looks the order up without a lock', function (): void {
    $intent = app(CheckoutService::class)->createIntent(lockBuyer(), 'plus', 'click', null)['intent']->fresh();
    $promo = App\Models\PromoCode::query()->create(['code' => 'LOCK', 'type' => 'percent', 'value_minor' => 1000, 'currency' => 'UZS', 'per_user_limit' => 1, 'is_active' => true]);
    $intent->metadata = array_merge((array) $intent->metadata, ['promo' => ['id' => $promo->getKey()]]);

    $unlocked = unlockedReads(fn () => DB::transaction(fn () => (new ReflectionMethod(CheckoutService::class, 'promoUserLimitReached'))->invoke(app(CheckoutService::class), $intent)));

    expect($unlocked)->toHaveCount(1)
        ->and($unlocked[0])->toContain('"payment_intent_id"');
});

it('locks the teacher row before it reserves an AI generation', function (): void {
    Illuminate\Support\Facades\Queue::fake();
    $user = lockBuyer();
    DB::connection()->setQueryGrammar(new class(DB::connection()) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value)
        {
            return $value ? '/* locked */' : '';
        }
    });
    $baseline = DB::transactionLevel();
    $inside = [];
    DB::listen(function ($query) use (&$inside, $baseline): void {
        if (DB::transactionLevel() > $baseline) {
            $inside[] = $query->sql;
        }
    });

    app(App\Services\Materials\AiGenerationAdmission::class)->admit($user, App\Models\AiMaterialAttempt::KIND_CROSSWORD, 'uz', ['topic' => 'Tabiat', 'word_count' => 5, 'custom_words' => []], []);

    expect($inside)->not->toBeEmpty()
        ->and($inside[0])->toContain('from "users"')
        ->and($inside[0])->toContain('/* locked */');
});

it('repeats the bought period migration after a partial run', function (): void {
    $migration = require database_path('migrations/2026_12_23_100000_add_bought_period_to_payments_table.php');
    Schema::table('payments', fn ($table) => $table->dropColumn('period_ends_at'));

    $migration->up();
    $migration->up();

    expect(Schema::hasColumns('payments', ['period_starts_at', 'period_ends_at']))->toBeTrue();

    $migration->down();
    $migration->down();

    expect(Schema::hasColumn('payments', 'period_starts_at'))->toBeFalse();
});

it('locks the owner row before it claims a renewal', function (): void {
    $user = lockBuyer();
    $payment = lockPay($user, 'plus');
    $subscription = Subscription::query()->findOrFail($payment->subscription_id);
    DB::connection()->setQueryGrammar(new class(DB::connection()) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value)
        {
            return $value ? '/* locked */' : '';
        }
    });
    $baseline = DB::transactionLevel();
    $inside = [];
    DB::listen(function ($query) use (&$inside, $baseline): void {
        if (DB::transactionLevel() > $baseline) {
            $inside[] = $query->sql;
        }
    });

    (new ReflectionMethod(CheckoutService::class, 'claimRenewal'))->invoke(app(CheckoutService::class), $subscription);

    expect($inside)->not->toBeEmpty()
        ->and($inside[0])->toContain('from "users"')
        ->and($inside[0])->toContain('/* locked */');
});

function retryOutermostTransactions(Closure $action): mixed
{
    $manager = DB::getFacadeRoot();
    DB::swap(new class($manager, $manager->connection()->transactionLevel())
    {
        public function __construct(private readonly object $manager, private readonly int $outermost) {}

        public function transaction(Closure $callback, int $attempts = 1): mixed
        {
            $connection = $this->manager->connection();

            if ($connection->transactionLevel() !== $this->outermost) {
                return $connection->transaction($callback, $attempts);
            }

            for ($attempt = 1; ; $attempt++) {
                $connection->beginTransaction();

                try {
                    $result = $callback($connection);
                    $connection->commit();

                    return $result;
                } catch (Throwable $exception) {
                    $connection->rollBack($this->outermost);

                    if ($attempt >= $attempts || ! str_contains($exception->getMessage(), 'Deadlock found')) {
                        throw $exception;
                    }
                }
            }
        }

        public function __call(string $method, array $arguments): mixed
        {
            return $this->manager->{$method}(...$arguments);
        }
    });

    try {
        return $action();
    } finally {
        DB::swap($manager);
    }
}

function deadlockOnCreating(string $model, int $times): Closure
{
    $thrown = 0;
    $model::creating(function () use (&$thrown, $times): void {
        if ($thrown < $times) {
            $thrown++;

            throw new QueryException('sqlite', 'insert', [], new PDOException('Deadlock found when trying to get lock'));
        }
    });

    return function () use (&$thrown): int {
        return $thrown;
    };
}

function retryClickOrder(): array
{
    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);
    PaymentProvider::query()->where('code', 'click')->delete();
    [$user, $plan, , $intent] = idempotencyBoundIntent('click', ['merchant_trans_id' => 'CLICK-RETRY', 'transaction_param' => 'CLICK-RETRY', 'order_id' => 'CLICK-RETRY'], 'CLICK-RETRY');
    $prepare = ['click_trans_id' => 61001, 'service_id' => 'service-1', 'click_paydoc_id' => 62001, 'merchant_trans_id' => 'CLICK-RETRY', 'amount' => Money::major((int) $plan->price_minor), 'action' => 0, 'sign_time' => (string) now()->timestamp];
    $prepare['sign_string'] = signClickWebhook($prepare, 'click-secret');

    return [$user, $intent, $prepare];
}

function retryClickComplete(array $prepare, int $prepareId): array
{
    $complete = array_merge($prepare, ['merchant_prepare_id' => $prepareId, 'action' => 1, 'error' => 0]);
    $complete['sign_string'] = signClickWebhook($complete, 'click-secret', true);

    return $complete;
}

function expectSingleSettlement(User $user, PaymentIntent $intent): void
{
    expect($intent->fresh()->status)->toBe('paid')
        ->and(Payment::query()->where('user_id', $user->getKey())->where('status', PaymentStatus::Paid)->count())->toBe(1)
        ->and(Subscription::query()->where('user_id', $user->getKey())->where('source', 'payment')->count())->toBe(1)
        ->and(PaymentTransaction::query()->where('type', 'charge')->count())->toBe(1);
}

it('retries a click prepare that deadlocks once', function (): void {
    [, , $prepare] = retryClickOrder();
    $thrown = deadlockOnCreating(PaymentTransaction::class, 1);

    retryOutermostTransactions(fn () => $this->postJson('/payments/click/webhook', $prepare))
        ->assertOk()
        ->assertJsonPath('error', 0);

    expect($thrown())->toBe(1)
        ->and(PaymentTransaction::query()->where('type', 'charge')->where('status', 'prepared')->count())->toBe(1);
});

it('retries a click complete that deadlocks once and settles it once', function (): void {
    [$user, $intent, $prepare] = retryClickOrder();
    $prepareId = $this->postJson('/payments/click/webhook', $prepare)->assertJsonPath('error', 0)->json('merchant_prepare_id');
    $thrown = deadlockOnCreating(Subscription::class, 1);

    retryOutermostTransactions(fn () => $this->postJson('/payments/click/webhook', retryClickComplete($prepare, $prepareId)))
        ->assertOk()
        ->assertJsonPath('error', 0);

    expect($thrown())->toBe(1);
    expectSingleSettlement($user, $intent);
});

it('settles once when the closing audit write of a click complete deadlocks', function (): void {
    [$user, $intent, $prepare] = retryClickOrder();
    $prepareId = $this->postJson('/payments/click/webhook', $prepare)->assertJsonPath('error', 0)->json('merchant_prepare_id');
    $outside = DB::transactionLevel();
    $thrown = 0;
    WebhookEvent::saving(function (WebhookEvent $event) use (&$thrown, $outside): void {
        if ($event->status === 'processed' && DB::transactionLevel() > $outside && $thrown++ === 0) {
            throw new QueryException('sqlite', 'update', [], new PDOException('Deadlock found when trying to get lock'));
        }
    });

    retryOutermostTransactions(fn () => $this->postJson('/payments/click/webhook', retryClickComplete($prepare, $prepareId)))
        ->assertOk()
        ->assertJsonPath('error', 0);

    expect($thrown)->toBe(2)
        ->and(WebhookEvent::query()->where('status', 'processed')->count())->toBe(2);
    expectSingleSettlement($user, $intent);
});

it('answers -7 when a click complete deadlocks on every attempt', function (): void {
    [, $intent, $prepare] = retryClickOrder();
    $prepareId = $this->postJson('/payments/click/webhook', $prepare)->assertJsonPath('error', 0)->json('merchant_prepare_id');
    $thrown = deadlockOnCreating(Subscription::class, PHP_INT_MAX);

    retryOutermostTransactions(fn () => $this->postJson('/payments/click/webhook', retryClickComplete($prepare, $prepareId)))
        ->assertOk()
        ->assertJsonPath('error', -7);

    expect($thrown())->toBe(3)
        ->and($intent->fresh()->status)->toBe('pending')
        ->and(Subscription::query()->where('source', 'payment')->count())->toBe(0);
});

it('retries a paynet perform that deadlocks once and settles it once', function (): void {
    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);
    PaymentProvider::query()->where('code', 'paynet')->delete();
    [$user, $plan, , $intent] = idempotencyBoundIntent('paynet', ['account' => 'PAYNET-RETRY', 'order_id' => 'PAYNET-RETRY'], 'PAYNET-RETRY');
    $payload = ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'PerformTransaction', 'params' => ['serviceId' => 'paynet-service', 'transactionId' => '990500', 'amount' => (int) $plan->price_minor, 'fields' => ['account' => 'PAYNET-RETRY', 'order_id' => 'PAYNET-RETRY', 'username' => $user->username]]];
    $thrown = deadlockOnCreating(Subscription::class, 1);

    retryOutermostTransactions(fn () => $this->withBasicAuth('paynet-user', 'paynet-pass')->postJson('/payments/paynet/webhook', $payload))
        ->assertOk()
        ->assertJsonPath('result.providerTrnId', Payment::query()->where('payment_intent_id', $intent->getKey())->value('id'));

    expect($thrown())->toBe(1);
    expectSingleSettlement($user, $intent);
});

it('asks for three attempts when a paynet cancel opens its transaction', function (): void {
    config([
        'edugames.payments.paynet.service_id' => 'paynet-service',
        'edugames.payments.paynet.basic_auth_username' => 'paynet-user',
        'edugames.payments.paynet.basic_auth_password' => 'paynet-pass',
        'edugames.payments.paynet.allowed_ips' => [],
    ]);
    PaymentProvider::query()->where('code', 'paynet')->delete();
    [, $plan, $provider, $intent, $payment] = idempotencyBoundIntent('paynet', ['account' => 'PAYNET-UNDO', 'order_id' => 'PAYNET-UNDO'], 'PAYNET-UNDO');
    PaymentTransaction::query()->create(['payment_id' => $payment->getKey(), 'provider_id' => $provider->getKey(), 'external_id' => '990600', 'type' => 'charge', 'status' => 'prepared', 'amount_minor' => $plan->price_minor]);
    $thrown = 0;
    PaymentTransaction::updating(function () use (&$thrown): void {
        if ($thrown++ === 0) {
            throw new QueryException('sqlite', 'update', [], new PDOException('Deadlock found when trying to get lock'));
        }
    });

    retryOutermostTransactions(fn () => $this->withBasicAuth('paynet-user', 'paynet-pass')->postJson('/payments/paynet/webhook', [
        'jsonrpc' => '2.0', 'id' => 6, 'method' => 'CancelTransaction', 'params' => ['serviceId' => 'paynet-service', 'transactionId' => '990600'],
    ]))
        ->assertOk()
        ->assertJsonPath('result.transactionState', 2);

    expect($thrown)->toBe(2)
        ->and($intent->fresh()->status)->toBe('cancelled');
});

function hostedOrder(): array
{
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
    $user = lockBuyer();
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    return [$user, $intent, LemonSqueezyTestSupport::orderCreated($intent)];
}

it('locks the payment before the order when a hosted order is settled', function (): void {
    [, $intent, $payload] = hostedOrder();

    $statements = RowLockQueryLog::capture(fn () => LemonSqueezyTestSupport::post($this, $payload)->assertOk()->assertJsonPath('result', 'activated'));

    $tables = collect(RowLockQueryLog::locked($statements))
        ->map(fn (string $sql): string => preg_match('/ from "(\w+)"/', $sql, $table) === 1 ? $table[1] : '')
        ->filter(fn (string $table): bool => in_array($table, ['payments', 'payment_intents'], true))
        ->values();

    expect($intent->fresh()->status)->toBe('paid')
        ->and($tables->take(2)->all())->toBe(['payments', 'payment_intents']);
});

it('settles a hosted order once when its last write deadlocks once', function (): void {
    [$user, $intent, $payload] = hostedOrder();
    $campaign = PremiumOfferCampaign::query()->create(['key' => 'lock-order', 'plan_id' => $intent->plan_id, 'is_active' => true, 'rollout_percentage' => 100, 'granted_cap' => 1000, 'offer_lifetime_hours' => 72, 'stage_gap_days' => 7, 'cooldown_days' => 30, 'min_charge_minor' => 1_000_000]);
    PremiumOffer::query()->create([
        'public_id' => 'lock-order-offer',
        'user_id' => $user->getKey(),
        'campaign_id' => $campaign->getKey(),
        'plan_id' => $intent->plan_id,
        'stage' => 1,
        'attempt' => 1,
        'discount_bps' => 3000,
        'status' => PremiumOffer::STATUS_CLICKED,
        'granted_at' => now(),
        'expires_at' => now()->addDay(),
        'payment_intent_id' => $intent->getKey(),
    ]);
    $analytics = $this->spy(DailyAnalyticsService::class);
    $thrown = deadlockOnCreating(PaymentTransaction::class, 1);

    retryOutermostTransactions(fn () => LemonSqueezyTestSupport::post($this, $payload))
        ->assertOk()
        ->assertJsonPath('result', 'activated');

    expect($thrown())->toBe(1)
        ->and(Notification::query()->where('message_key', 'like', 'notifications.billing.payment_success%')->count())->toBe(1);
    expectSingleSettlement($user, $intent);
    Queue::assertPushed(SendPaymentReceiptEmailJob::class, 1);
    $analytics->shouldHaveReceived('recordUserEvent')->withArgs(fn (string $event): bool => $event === 'payment_success')->once();
    $analytics->shouldHaveReceived('recordUserEvent')->withArgs(fn (string $event): bool => $event === 'offer_purchased')->once();
});

it('leaves a hosted order open for the next delivery when it deadlocks on every attempt', function (): void {
    [$user, $intent, $payload] = hostedOrder();
    $thrown = deadlockOnCreating(PaymentTransaction::class, 3);

    retryOutermostTransactions(fn () => LemonSqueezyTestSupport::post($this, $payload))->assertServerError();

    expect($thrown())->toBe(3)
        ->and($intent->fresh()->status)->toBe('pending')
        ->and($intent->payment->fresh()->status)->toBe(PaymentStatus::Pending)
        ->and(Subscription::query()->where('user_id', $user->getKey())->where('source', 'payment')->count())->toBe(0);
    Queue::assertNotPushed(SendPaymentReceiptEmailJob::class);

    LemonSqueezyTestSupport::post($this, $payload)->assertOk()->assertJsonPath('result', 'activated');
    expectSingleSettlement($user, $intent);
});

it('queues the receipt of a hosted order whose settlement had to be repeated', function (): void {
    [$user, $intent, $payload] = hostedOrder();
    config(['queue.default' => 'database']);
    Queue::swap(Queue::getFacadeRoot()->queue);
    Queue::connection('database');
    $thrown = deadlockOnCreating(PaymentTransaction::class, 1);

    retryOutermostTransactions(fn () => LemonSqueezyTestSupport::post($this, $payload))->assertOk();

    expect($thrown())->toBe(1)
        ->and(DB::table('jobs')->where('payload', 'like', '%SendPaymentReceiptEmailJob%')->count())->toBe(1);
    expectSingleSettlement($user, $intent);
});
