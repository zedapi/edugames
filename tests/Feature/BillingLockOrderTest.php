<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Auth\AdminUserManagementService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\RefundRules;
use App\Services\Billing\RefundService;
use App\Services\Billing\SubscriptionQueue;
use App\Services\Profile\AccountDeletionService;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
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

it('expires pending orders before the closure transaction opens', function (string $door): void {
    $user = lockBuyer();
    $intent = app(CheckoutService::class)->createIntent($user, 'plus', 'click', null)['intent'];
    $baseline = DB::transactionLevel();
    $levels = [];
    DB::listen(function ($query) use (&$levels): void {
        if (preg_match('/^update "(payment_intents|payments)"/', $query->sql) === 1) {
            $levels[] = DB::transactionLevel();
        }
    });

    $door === 'admin'
        ? app(AdminUserManagementService::class)->softDeleteByAdmin(auth('admin')->user(), $user)
        : app(AccountDeletionService::class)->delete($user);

    expect($intent->fresh()->status)->toBe('expired')
        ->and($levels)->not->toBeEmpty()
        ->and(array_unique($levels))->toBe([$baseline]);
})->with(['self', 'admin']);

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

    expect(fn () => app(CheckoutService::class)->chargeWithToken($user, 'plus', $card, null, false))->toThrow(RuntimeException::class);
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
