<?php

use App\Models\Plan;
use App\Models\PremiumOffer;
use App\Models\PremiumOfferCampaign;
use App\Models\PremiumOfferSuppression;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Profile\AccountDeletionService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    $this->plan = Plan::query()->where('code', 'vip')->firstOrFail();

    $this->campaign = PremiumOfferCampaign::query()->create([
        'key' => 'ladder-2026-12',
        'plan_id' => $this->plan->getKey(),
        'is_active' => true,
        'rollout_percentage' => 100,
        'granted_cap' => 1000,
        'offer_lifetime_hours' => 72,
        'stage_gap_days' => 7,
        'cooldown_days' => 30,
        'min_charge_minor' => 1_000_000,
    ]);
});

function offerAged(User $user, PremiumOfferCampaign $campaign, Plan $plan, int $daysOld, int $stage = 1): PremiumOffer
{
    $promo = PromoCode::query()->create([
        'code' => strtoupper(bin2hex(random_bytes(12))),
        'type' => 'percent',
        'value_minor' => 3000,
        'currency' => 'UZS',
        'max_uses' => null,
        'per_user_limit' => 1,
        'starts_at' => now()->subDays($daysOld),
        'ends_at' => now()->subDays($daysOld)->addDays(3),
        'is_active' => true,
    ]);

    $promo->plans()->sync([$plan->getKey()]);

    return PremiumOffer::query()->create([
        'public_id' => bin2hex(random_bytes(12)),
        'user_id' => $user->getKey(),
        'campaign_id' => $campaign->getKey(),
        'plan_id' => $plan->getKey(),
        'stage' => $stage,
        'attempt' => 1,
        'discount_bps' => 3000,
        'promo_code_id' => $promo->getKey(),
        'status' => PremiumOffer::STATUS_EXPIRED,
        'granted_at' => now()->subDays($daysOld),
        'expires_at' => now()->subDays($daysOld)->addDays(3),
    ]);
}

it('prunes an offer past the retention window and the code nobody redeemed', function (): void {
    $user = User::factory()->create();
    $old = offerAged($user, $this->campaign, $this->plan, 400);
    $recent = offerAged($user, $this->campaign, $this->plan, 10, 2);

    PremiumOfferSuppression::query()->create([
        'user_id' => $user->getKey(),
        'reason' => PremiumOfferSuppression::REASON_LADDER_REFUSED,
        'silenced_until' => now()->addDays(20),
    ]);

    $this->artisan('billing:prune-premium-offers --apply')->assertExitCode(0);

    expect(PremiumOffer::query()->whereKey($old->getKey())->exists())->toBeFalse()
        ->and(PremiumOffer::query()->whereKey($recent->getKey())->exists())->toBeTrue()
        ->and(PromoCode::query()->whereKey($old->promo_code_id)->exists())->toBeFalse()
        ->and(PromoCode::query()->whereKey($recent->promo_code_id)->exists())->toBeTrue()
        ->and(PremiumOfferSuppression::query()->where('user_id', $user->getKey())->exists())->toBeTrue();
});

it('keeps a code a payment redeemed', function (): void {
    $user = User::factory()->create();
    $old = offerAged($user, $this->campaign, $this->plan, 400);

    DB::table('promo_code_redemptions')->insert([
        'promo_code_id' => $old->promo_code_id,
        'user_id' => $user->getKey(),
        'plan_id' => $this->plan->getKey(),
        'code' => $old->promoCode->code,
        'amount_before_minor' => 19_900_000,
        'discount_amount_minor' => 5_970_000,
        'amount_after_minor' => 13_930_000,
        'redeemed_at' => now()->subDays(399),
        'created_at' => now()->subDays(399),
        'updated_at' => now()->subDays(399),
    ]);

    $this->artisan('billing:prune-premium-offers --apply')->assertExitCode(0);

    expect(PromoCode::query()->whereKey($old->promo_code_id)->exists())->toBeTrue();
});

it('previews without deleting anything', function (): void {
    $user = User::factory()->create();
    $old = offerAged($user, $this->campaign, $this->plan, 400);

    $this->artisan('billing:prune-premium-offers')->assertExitCode(0);

    expect(PremiumOffer::query()->whereKey($old->getKey())->exists())->toBeTrue();
});

it('takes the cooldown of a deleted account out and keeps the offer evidence', function (): void {
    $user = User::factory()->create();
    $bystander = User::factory()->create();

    offerAged($user, $this->campaign, $this->plan, 5);
    offerAged($bystander, $this->campaign, $this->plan, 5);

    foreach ([$user, $bystander] as $holder) {
        PremiumOfferSuppression::query()->create([
            'user_id' => $holder->getKey(),
            'reason' => PremiumOfferSuppression::REASON_PURCHASED,
            'silenced_until' => null,
        ]);
    }

    app(AccountDeletionService::class)->delete($user);

    expect(PremiumOffer::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(PremiumOfferSuppression::query()->where('user_id', $user->getKey())->count())->toBe(0)
        ->and(PremiumOffer::query()->where('user_id', $bystander->getKey())->count())->toBe(1)
        ->and(PremiumOfferSuppression::query()->where('user_id', $bystander->getKey())->count())->toBe(1);
});
