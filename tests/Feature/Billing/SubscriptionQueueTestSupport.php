<?php

namespace Tests\Feature\Billing;

use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Services\Billing\CheckoutService;
use App\Support\Money;
use Closure;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use ReflectionClass;

trait SubscriptionQueueTestSupport
{
    protected Carbon $now;

    protected User $admin;

    private ?array $clickReplies = null;

    protected function bootQueueScenario(): void
    {
        $this->now = Carbon::parse('2026-06-30 10:00:00');
        $this->travelTo($this->now);
        $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
        Queue::fake();
        Cache::flush();
        publishLegalArchive();
        config([
            'edugames.payments.click.recurring_enabled' => true,
            'edugames.payments.click.service_id' => '12345',
            'edugames.payments.click.merchant_user_id' => 'muid',
            'edugames.payments.click.secret_key' => 'secret-key',
            'edugames.payments.click.allowed_ips' => [],
            'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
            'edugames.payments.click.recurring_max_failures' => 3,
            'edugames.payments.click.recurring_renew_before_days' => 1,
        ]);

        $this->admin = User::factory()->admin()->create();
        $this->admin->assignRole(config('admin.roles.superadmin'));
        $this->actingAs($this->admin);
    }

    protected function fakeClick(array|Closure|null $byId = null, array|Closure|null $byMti = null, int $chargeStatus = 2): void
    {
        $answer = fn (array|Closure|null $reply): Closure => match (true) {
            $reply === null => clickAnswer(errorCode: -5014, errorNote: 'Not found'),
            $reply instanceof Closure => $reply,
            default => fn () => Http::response($reply),
        };
        $first = $this->clickReplies === null;
        $this->clickReplies = ['id' => $answer($byId), 'mti' => $answer($byMti), 'charge' => $chargeStatus];

        if (! $first) {
            return;
        }

        Http::fake([
            '*card_token/payment' => fn () => Http::response(['payment_id' => 987654, 'payment_status' => $this->clickReplies['charge'], 'error_code' => 0, 'error_note' => 'Success']),
            '*payment/status_by_mti/*' => fn (Request $request) => ($this->clickReplies['mti'])($request),
            '*payment/status/*' => fn (Request $request) => ($this->clickReplies['id'])($request),
            '*' => Http::response([], 200),
        ]);
    }

    protected function fakeClickPaidById(): void
    {
        $this->fakeClick(clickAnswer(987654, 2));
    }

    protected function clickReportsCharge(int|string $paymentId, int $paymentStatus): void
    {
        $this->fakeClick(clickAnswer($paymentId, $paymentStatus), clickAnswer($paymentId, $paymentStatus));
    }

    protected function clickReportsNotFound(): void
    {
        config(['edugames.payments.click.not_found_error_codes' => [-5014]]);
    }

    protected function grantPlan(User $user, string $planCode, array $extra = []): Subscription
    {
        return app(AdminSubscriptionManagementService::class)->createForUser($user, [
            'plan_id' => Plan::query()->where('code', $planCode)->value('id'),
            'status' => 'active',
            'source' => 'admin',
            ...$extra,
        ]);
    }

    protected function grantPaidPlan(User $user, string $planCode): Subscription
    {
        return $this->grantPlan($user, $planCode, ['payment_amount' => Money::major((int) Plan::query()->where('code', $planCode)->value('price_minor'))]);
    }

    protected function activePlanCode(User $user): ?string
    {
        return $user->fresh()->activeSubscription?->plan?->code;
    }

    protected function cardRow(User $user, Carbon $startsAt, Carbon $endsAt, int $failures = 0, string $planCode = 'plus'): Subscription
    {
        $plan = Plan::query()->where('code', $planCode)->firstOrFail();
        $card = PaymentMethod::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'click_card',
            'card_token' => 'TOK-'.$user->getKey(),
            'card_number_masked' => '**** **** **** 1234',
            'card_type' => 'uzcard',
            'status' => PaymentMethod::STATUS_ACTIVE,
            'verified_at' => now(),
        ]);

        return Subscription::query()->create([
            'user_id' => $user->getKey(),
            'plan_id' => $plan->getKey(),
            'status' => 'active',
            'source' => 'payment',
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'current_period_starts_at' => $startsAt,
            'current_period_ends_at' => $endsAt,
            'auto_renew' => true,
            'auto_renew_failures' => $failures,
            'payment_method_id' => $card->getKey(),
            'renewal_amount_minor' => (int) $plan->price_minor,
        ]);
    }

    protected function cardCharges(): int
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), 'card_token/payment'))->count();
    }

    protected function clickLookups(string $path): int
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), $path))->count();
    }

    protected function unsentRenewalIntent(Subscription $card, User $user): PaymentIntent
    {
        $checkout = app(CheckoutService::class);
        $reflect = new ReflectionClass($checkout);
        $claimed = $reflect->getMethod('claimRenewal')->invoke($checkout, $card);
        $quote = $reflect->getMethod('renewalQuote')->invoke($checkout, $claimed, $claimed->plan, $user);

        return $reflect->getMethod('createTokenIntent')->invoke($checkout, $user, $claimed->plan, $quote, PaymentMethod::query()->findOrFail($claimed->payment_method_id), true, null, [
            'renewal_subscription_id' => $claimed->getKey(),
            'renewal_period' => $claimed->renewal_claimed_period,
            'renewal_origin' => true,
        ]);
    }

    protected function processingRenewal(User $user): array
    {
        $card = $this->cardRow($user, now()->subMonth(), now()->addHours(6));
        $this->artisan('billing:charge-renewals')->assertExitCode(0);
        $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

        expect((bool) data_get($intent->metadata, 'charge_pending'))->toBeTrue()
            ->and((string) data_get($intent->metadata, 'click_payment_id'))->toBe('987654');

        return [$card, $intent];
    }

    protected function clickCompletes(PaymentIntent $intent, int $clickTransId): TestResponse
    {
        $transaction = PaymentTransaction::query()->create([
            'payment_id' => $intent->payment->getKey(),
            'provider_id' => $intent->provider_id,
            'external_id' => (string) $clickTransId,
            'type' => 'charge',
            'status' => 'prepared',
            'amount_minor' => $intent->amount_minor,
            'payload' => ['merchant_trans_id' => $intent->public_id],
        ]);
        $payload = [
            'click_trans_id' => $clickTransId,
            'service_id' => '12345',
            'click_paydoc_id' => $clickTransId + 1,
            'merchant_trans_id' => $intent->public_id,
            'merchant_prepare_id' => $transaction->getKey(),
            'amount' => Money::major((int) $intent->amount_minor),
            'action' => 1,
            'error' => 0,
            'sign_time' => (string) now()->timestamp,
        ];
        $payload['sign_string'] = signClickWebhook($payload, 'secret-key', true);

        return $this->postJson('/payments/click/webhook', $payload);
    }

    protected function openAdminPanel(): void
    {
        $this->actingAs($this->admin, 'admin');
        Filament::setCurrentPanel('admin');
    }

    protected function resolveHeldAction(PaymentIntent $intent): TestAction
    {
        return TestAction::make('resolve_held_renewal')->table($intent->payment);
    }

    protected function resolveHeld(PaymentIntent $intent, string $outcome, string $clickId = ''): string
    {
        return app(CheckoutService::class)->resolveHeldRenewal($this->admin, $intent->payment()->firstOrFail(), $outcome, 'Checked the Click cabinet.', $clickId);
    }
}
