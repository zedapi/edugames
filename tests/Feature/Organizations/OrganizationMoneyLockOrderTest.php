<?php

use App\Enums\OrganizationRole;
use App\Jobs\SendLicenceReviewAlertJob;
use App\Models\OrganizationInvoice;
use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\RefundService;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\ReceivedMoney;
use App\Services\Organizations\SeatService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2026, 12, 29)->setTime(10, 0));
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
    config()->set('organizations.enabled', true);
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();
    Bus::fake([SendLicenceReviewAlertJob::class]);
});

/**
 * SQLite compiles a row lock to the empty string, so every select is compiled a second time
 * with the MySQL grammar; a write takes the same exclusive lock.
 */
final class MoneyLockRecorder extends SQLiteGrammar
{
    /** @var array<int, list<string>> the tables locked in each transaction, in order */
    public array $locks = [];

    public int $transaction = 0;

    public bool $open = false;

    public function compileSelect(QueryBuilder $query): string
    {
        $this->note($query, str_contains((new MySqlGrammar($this->connection))->compileSelect($query), 'for update'));

        return parent::compileSelect($query);
    }

    public function compileUpdate(QueryBuilder $query, array $values): string
    {
        $this->note($query, true);

        return parent::compileUpdate($query, $values);
    }

    public function compileInsert(QueryBuilder $query, array $values): string
    {
        $this->note($query, (MONEY_LOCK_ORDER[$query->from][1] ?? 0) > 0);

        return parent::compileInsert($query, $values);
    }

    private function note(QueryBuilder $query, bool $locking): void
    {
        if ($locking && $this->open && is_string($query->from) && isset(MONEY_LOCK_ORDER[$query->from])) {
            $this->locks[$this->transaction][] = $query->from;
        }
    }
}

const MONEY_LOCK_ORDER = [
    'organization_invoices' => ['invoice', 0],
    'payments' => ['payment', 0],
    'payment_transactions' => ['refund', 0],
    'payment_intents' => ['order', 0],
    'organizations' => ['school', 1],
    'organization_subscriptions' => ['licence', 2],
    'organization_licence_entries' => ['rows', 3],
    'organization_invites' => ['invitations', 4],
    'organization_members' => ['members', 5],
    'users' => ['users', 6],
    'subscriptions' => ['subscriptions', 7],
];

/**
 * @return list<list<string>> for each transaction, the tables in the order of their first lock
 */
function moneyLocks(Closure $act): array
{
    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();
    $outermost = $connection->transactionLevel();
    $recorder = new MoneyLockRecorder($connection);
    $connection->setQueryGrammar($recorder);
    $follow = static function () use ($connection, $outermost, $recorder): void {
        $open = $connection->transactionLevel() > $outermost;
        $recorder->transaction += $open && ! $recorder->open ? 1 : 0;
        $recorder->open = $open;
    };
    Event::listen([TransactionBeginning::class, TransactionCommitted::class, TransactionRolledBack::class], $follow);

    try {
        $act();
    } finally {
        $connection->setQueryGrammar($grammar);
    }

    return array_values(array_map(static fn (array $tables): array => array_values(array_unique($tables)), $recorder->locks));
}

function moneyAct(string $name): Closure
{
    test()->seed(RolesAndPermissionsSeeder::class);
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    $staff = $staff->fresh();
    $owner = User::factory()->create();
    $school = OrganizationTestSupport::organization($owner);
    $licence = OrganizationTestSupport::licence($school, 6);
    $plan = OrganizationTestSupport::teamPlan();
    $licences = app(OrganizationLicenceService::class);
    $checkout = app(CheckoutService::class);
    $quotes = app(OrganizationQuoteService::class);
    app(SeatService::class)->activate(OrganizationTestSupport::member($school));
    app(InviteService::class)->issue($school, ['a@school.test'], OrganizationRole::Teacher, $owner);

    $order = fn (array $quote): PaymentIntent => $checkout->createOrganizationIntent($owner, $licence, $plan, $quote, 'click')['intent'];
    $pay = fn (PaymentIntent $intent): PaymentIntent => $checkout->confirmPaid($intent, 'ext-'.$intent->getKey(), []);
    $year = fn (int $seats = 6): PaymentIntent => $order($quotes->quote($plan, $seats));
    $seats = fn (): PaymentIntent => $order($licences->seatsQuote($licence->fresh(), $plan, 2));
    $return = fn (PaymentIntent $intent): Closure => fn () => DB::transaction(fn () => $licences->reverseForPayment($intent->fresh()->payment, 'refund'));
    $endsAt = $licence->current_period_ends_at->copy();

    return match ($name) {
        'buy on the page' => fn () => test()->actingAs($owner)->post('/uz/checkout/team', [
            'organization' => $school->uuid, 'seats' => 6, 'name' => 'School', 'type' => 'school', 'region_label' => 'Toshkent',
            'district_label' => 'Chilonzor', 'contact_phone' => '+998901234567', 'payment_method' => 'click',
        ])->assertSessionHasNoErrors(),
        'buy as a first school' => (function (): Closure {
            $buyer = User::factory()->create();

            return fn () => test()->actingAs($buyer)->post('/uz/checkout/team', [
                'seats' => 6, 'name' => 'New school', 'type' => 'school', 'region_label' => 'Toshkent',
                'district_label' => 'Chilonzor', 'contact_phone' => '+998901234567', 'payment_method' => 'click',
            ])->assertSessionHasNoErrors();
        })(),
        'plan the next number' => fn () => $licences->setSeatsNext($licence, 5),
        'pay a year ahead' => (fn (PaymentIntent $intent): Closure => fn () => $pay($intent))($year()),
        'pay after the end' => (function () use ($licences, $licence, $year, $pay): Closure {
            $licences->expire(OrganizationTestSupport::runOut($licence));
            $intent = $year();

            return fn () => $pay($intent);
        })(),
        'pay for added seats' => (fn (PaymentIntent $intent): Closure => fn () => $pay($intent))($seats()),
        'pay what must be held' => (function () use ($year, $pay, $licence): Closure {
            $intent = $year(4);
            $licence->forceFill(['seats_used' => 5])->save();

            return fn () => $pay($intent);
        })(),
        'confirm a bank transfer' => (function () use ($school, $licence, $quotes, $plan, $staff): Closure {
            OrganizationTestSupport::openInvoices();
            $invoices = app(OrganizationInvoiceService::class);
            $invoice = $invoices->issue($school, $licence, $quotes->quote($plan, 6, 'invoice'), OrganizationInvoice::KIND_RENEWAL);

            return fn () => $invoices->markPaid($invoice, $staff, 'MT-940');
        })(),
        'grant' => fn () => $licences->grantByAdmin($school, $plan, 6, 12, $staff, 'window'),
        'grant paid off the site' => fn () => $licences->grantByAdmin($school, $plan, 6, 12, $staff, 'window', ReceivedMoney::entered(1000, 'cash', now()->toDateString(), null)),
        'enter money for a licence' => (function () use ($licences, $licence, $school, $staff): Closure {
            $licence->forceFill(['granted_by_admin_id' => $staff->getKey()])->save();
            test()->artisan('organizations:record-licence-entries', ['--write' => true])->run();
            $entry = $licence->entries()->sole();

            return fn () => $licences->enterPaymentFor($school, $entry->getKey(), ReceivedMoney::entered(1000, 'cash', now()->toDateString(), null), $staff);
        })(),
        'grant after the end' => (function () use ($licences, $licence, $school, $plan, $staff): Closure {
            $licences->expire(OrganizationTestSupport::runOut($licence));

            return fn () => $licences->grantByAdmin($school, $plan, 6, 12, $staff, 'window');
        })(),
        'end by the job' => (function () use ($licences, $licence): Closure {
            $ended = OrganizationTestSupport::runOut($licence);

            return fn () => $licences->expire($ended);
        })(),
        'begin the next year by the job' => (function () use ($year, $pay, $licences, $endsAt): Closure {
            $pay($year(3));
            test()->travelTo($endsAt);

            return fn () => $licences->advancePeriods();
        })(),
        'repair the counter' => (function () use ($licence): Closure {
            $licence->forceFill(['seats_used' => 4])->save();

            return fn () => test()->artisan('organizations:maintain')->run();
        })(),
        'write the rows of a licence' => fn () => test()->artisan('organizations:record-licence-entries', ['--write' => true])->run(),
        'return added seats' => $return($pay($seats())),
        'return the next year' => $return($pay($year())),
        'return the running year' => (function () use ($licences, $licence, $year, $pay, $return): Closure {
            $licences->expire(OrganizationTestSupport::runOut($licence));

            return $return($pay($year()));
        })(),
        'refund at the provider' => (function () use ($licences, $licence, $year, $pay): Closure {
            $licences->expire(OrganizationTestSupport::runOut($licence));
            $payment = $pay($year())->fresh()->payment;

            return function () use ($payment): void {
                app(RefundService::class)->recordProviderInitiatedRefund($payment, (int) $payment->amount_minor, 'refund-1', 'refund', 'refund-1');
                expect($payment->fresh()->status->value)->toBe('refunded');
            };
        })(),
        'refund in the panel' => (function () use ($seats, $pay, $staff): Closure {
            $payment = $pay($seats())->fresh()->payment;
            test()->actingAs($staff);

            return function () use ($payment): void {
                $refund = app(RefundService::class)->refund($payment, 'refund');

                if ($refund->fresh()->status !== 'refunded') {
                    app(RefundService::class)->settleManually($refund, 'hand-1');
                }

                expect($payment->fresh()->status->value)->toBe('refunded');
            };
        })(),
        'try a held refund again', 'confirm a refund at the provider', 'give up a held refund' => (function () use ($seats, $pay, $staff, $name): Closure {
            $payment = $pay($seats())->fresh()->payment;
            test()->actingAs($staff);
            $refund = $payment->transactions()->create([
                'provider_id' => $payment->provider_id, 'type' => 'refund', 'idempotency_key' => 'held-1', 'status' => 'pending_manual_review',
                'amount_minor' => $payment->amount_minor,
                'payload' => $name === 'confirm a refund at the provider'
                    ? ['reason' => 'refund', 'stale_processing' => ['detected_at' => now()->toIso8601String()]]
                    : ['reason' => 'refund', 'gateway' => ['review_reason' => 'provider_not_supported']],
            ]);

            return match ($name) {
                'try a held refund again' => fn () => app(RefundService::class)->retryPending($refund),
                'confirm a refund at the provider' => fn () => app(RefundService::class)->confirmStaleSettlement($staff, $refund, 'REF-1'),
                default => fn () => app(RefundService::class)->abandonHeld($staff, $refund, 'the school changed its mind'),
            };
        })(),
        'apply a held payment', 'close a held payment' => (function () use ($year, $pay, $licence, $licences, $staff, $name): Closure {
            $intent = $year(4);
            $licence->forceFill(['seats_used' => 5])->save();
            $pay($intent);
            $entry = $licence->entries()->awaitingDecision()->sole();
            $name === 'close a held payment' && $entry->payment->forceFill(['status' => 'refunded'])->save();

            return fn () => $licences->decide($entry, $staff, $name === 'apply a held payment');
        })(),
        'cover a held payment' => (function () use ($year, $pay, $licence, $licences, $staff): Closure {
            $intent = $year(4);
            $licence->forceFill(['seats_used' => 5])->save();
            $pay($intent);
            $entry = $licence->entries()->awaitingDecision()->sole();
            test()->travel(1)->hours();
            $licences->grantByAdmin($licence->organization, OrganizationTestSupport::teamPlan(), 6, 12, $staff);
            $grant = $licences->grantsCovering($entry->fresh())->sole();

            return fn () => $licences->coverByGrant($entry, $staff, (int) $grant->getKey());
        })(),
        'cover a held bank transfer' => (function () use ($school, $licence, $licences, $quotes, $plan, $staff): Closure {
            OrganizationTestSupport::openInvoices();
            $invoices = app(OrganizationInvoiceService::class);
            $invoice = $invoices->issue($school, $licence, $quotes->quote($plan, 6, 'invoice'), OrganizationInvoice::KIND_RENEWAL);
            test()->travel(1)->hours();
            $licences->grantByAdmin($school, $plan, 6, 12, $staff);
            $invoices->markPaid($invoice, $staff, 'MT-940');
            $entry = $licence->entries()->awaitingDecision()->sole();
            $grant = $licences->grantsCovering($entry)->sole();

            return fn () => $licences->coverByGrant($entry, $staff, (int) $grant->getKey());
        })(),
    };
}

it('takes the locks of a money act in the one order', function (string $act, string $expected): void {
    $transactions = moneyLocks(moneyAct($act));

    expect(implode(', then ', array_map(
        static fn (array $tables): string => implode(' ', array_map(static fn (string $table): string => MONEY_LOCK_ORDER[$table][0], $tables)),
        $transactions,
    )))->toBe($expected);

    foreach (array_filter($transactions, static fn (array $tables): bool => array_intersect(['organizations', 'payments', 'payment_transactions'], $tables) !== []) as $tables) {
        // A first purchase makes its own school: nobody else can hold what does not exist.
        if ($act === 'buy as a first school') {
            continue;
        }

        $ranks = array_map(static fn (string $table): int => MONEY_LOCK_ORDER[$table][1], $tables);
        $sorted = $ranks;
        sort($sorted);

        expect($ranks)->toBe($sorted);
    }
})->with([
    ['buy on the page', 'school licence'],
    ['buy as a first school', 'users school members licence'],
    ['try a held refund again', 'payment refund school, then payment refund, then users subscriptions'],
    ['confirm a refund at the provider', 'payment refund school, then payment refund school licence rows invitations members users subscriptions, then users subscriptions'],
    ['give up a held refund', 'payment refund school'],
    ['plan the next number', 'school licence'],
    ['pay a year ahead', 'payment order school licence rows invitations members subscriptions'],
    ['pay after the end', 'payment order school licence rows invitations members users subscriptions'],
    ['pay for added seats', 'payment order school licence rows'],
    ['pay what must be held', 'payment order school licence rows'],
    ['confirm a bank transfer', 'invoice school licence rows invitations members subscriptions'],
    ['grant', 'school licence rows invitations members subscriptions'],
    ['grant paid off the site', 'school licence rows invitations members subscriptions'],
    ['enter money for a licence', 'school licence rows'],
    ['grant after the end', 'school licence rows invitations members users subscriptions'],
    ['end by the job', 'school licence rows invitations members users subscriptions'],
    ['begin the next year by the job', 'school licence rows invitations members subscriptions'],
    ['repair the counter', 'school licence'],
    ['write the rows of a licence', 'school licence rows'],
    ['return added seats', 'school licence rows invitations members users subscriptions'],
    ['return the next year', 'school licence rows invitations members users subscriptions'],
    ['return the running year', 'school licence rows invitations members users subscriptions'],
    ['refund at the provider', 'payment refund school licence rows invitations members users subscriptions'],
    ['refund in the panel', 'payment refund school, then payment refund, then users subscriptions, then payment refund school, then payment refund school licence rows invitations members users subscriptions, then users subscriptions'],
    ['apply a held payment', 'payment school licence rows invitations members subscriptions'],
    ['close a held payment', 'payment school licence rows'],
    ['cover a held payment', 'payment school licence rows'],
    ['cover a held bank transfer', 'invoice payment school licence rows'],
]);
