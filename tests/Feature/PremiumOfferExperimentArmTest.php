<?php

use App\Models\Plan;
use App\Models\PremiumOffer;
use App\Models\PremiumOfferCampaign;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Billing\PremiumOfferService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);

    Plan::query()->where('code', 'vip')->update(['price_minor' => 19_900_000]);

    config(['edugames.payments.premium_offer.rollout_salt' => 'salt-a']);

    $this->plan = Plan::query()->where('code', 'vip')->firstOrFail();
    $this->campaign = PremiumOfferCampaign::query()->create([
        'key' => 'arm-test',
        'plan_id' => $this->plan->getKey(),
        'is_active' => true,
        'rollout_percentage' => 50,
        'rollout_salt' => 'salt-a',
        'granted_cap' => 1000,
        'offer_lifetime_hours' => 72,
        'stage_gap_days' => 7,
        'cooldown_days' => 30,
        'min_charge_minor' => 1_000_000,
    ]);

    $this->recorded = [];
    $recorded = &$this->recorded;
    $this->partialMock(DailyAnalyticsService::class, function ($mock) use (&$recorded): void {
        $mock->shouldReceive('recordUserEvent')->andReturnUsing(
            function (string $event, $user = null, ?string $context = null) use (&$recorded): void {
                $recorded[] = [$event, $user?->getKey(), $context];
            },
        );
    });
});

function armOffers(): PremiumOfferService
{
    return app(PremiumOfferService::class);
}

function armBuyer(array $overrides = []): User
{
    $user = User::factory()->create(array_merge(['last_login_at' => now()], $overrides));

    DB::table('daily_user_activity_stats')->insert([
        'stat_date' => now()->subDays(2)->toDateString(),
        'actor_key' => 'u:'.$user->getKey(),
        'user_id' => $user->getKey(),
        'event_key' => DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT,
        'context_key' => '',
        'total_count' => 3,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user;
}

function armBucket(int $userId, string $key, string $salt): int
{
    return crc32($userId.'|'.$key.'|'.$salt) % 100;
}

function armEvents(array $recorded, string $event): array
{
    return array_values(array_filter($recorded, fn (array $row): bool => $row[0] === $event));
}

it('records the control arm for an eligible buyer the rollout refused', function (): void {
    $buyer = null;

    foreach (range(1, 40) as $ignored) {
        $candidate = armBuyer();

        if (armBucket((int) $candidate->getKey(), 'arm-test', 'salt-a') >= 50) {
            $buyer = $candidate;

            break;
        }
    }

    expect($buyer)->not->toBeNull();

    expect(armOffers()->offerFor($buyer))->toBeNull();
    expect(PremiumOffer::query()->where('user_id', $buyer->getKey())->count())->toBe(0);

    $events = armEvents($this->recorded, 'offer_arm_control');
    expect($events)->toHaveCount(1);
    expect($events[0][1])->toBe($buyer->getKey());
    expect($events[0][2])->toBe('arm-test');
});

it('records the treatment arm for a buyer the rollout admitted', function (): void {
    $buyer = null;

    foreach (range(1, 40) as $ignored) {
        $candidate = armBuyer();

        if (armBucket((int) $candidate->getKey(), 'arm-test', 'salt-a') < 50) {
            $buyer = $candidate;

            break;
        }
    }

    expect($buyer)->not->toBeNull();

    expect(armOffers()->offerFor($buyer))->toBeInstanceOf(PremiumOffer::class);

    expect(armEvents($this->recorded, 'offer_arm_treatment'))->toHaveCount(1);
    expect(armEvents($this->recorded, 'offer_arm_control'))->toHaveCount(0);
});

it('counts a buyer once a day however many pages they open', function (): void {
    $buyer = null;

    foreach (range(1, 40) as $ignored) {
        $candidate = armBuyer();

        if (armBucket((int) $candidate->getKey(), 'arm-test', 'salt-a') >= 50) {
            $buyer = $candidate;

            break;
        }
    }

    expect($buyer)->not->toBeNull();

    foreach (range(1, 3) as $ignored) {
        // A fresh service each time: the per-request offer cache would otherwise answer the
        // second and third render without reaching the arm at all.
        app()->forgetInstance(PremiumOfferService::class);
        armOffers()->offerFor($buyer->fresh());
    }

    expect(armEvents($this->recorded, 'offer_arm_control'))->toHaveCount(1);
});

it('counts neither arm for a buyer who is not eligible', function (): void {
    $buyer = null;

    foreach (range(1, 40) as $ignored) {
        $candidate = armBuyer(['last_login_at' => now()->subDays(90)]);

        if (armBucket((int) $candidate->getKey(), 'arm-test', 'salt-a') >= 50) {
            $buyer = $candidate;

            break;
        }
    }

    expect($buyer)->not->toBeNull();

    expect(armOffers()->offerFor($buyer))->toBeNull();
    expect(armEvents($this->recorded, 'offer_arm_control'))->toHaveCount(0);
    expect(armEvents($this->recorded, 'offer_arm_treatment'))->toHaveCount(0);
});

it('counts no arm while the campaign is parked at zero', function (): void {
    $this->campaign->forceFill(['rollout_percentage' => 0])->save();

    $buyer = armBuyer();

    expect(armOffers()->offerFor($buyer))->toBeNull();
    expect($this->recorded)->toBe([]);
});

it('draws the bucket from the campaign salt, not the environment', function (): void {
    $buyer = armBuyer();
    $id = (int) $buyer->getKey();

    $admitting = null;
    $refusing = null;

    foreach (range(1, 200) as $candidate) {
        $salt = 'probe-'.$candidate;
        $bucket = armBucket($id, 'arm-test', $salt);

        if ($bucket < 50 && $admitting === null) {
            $admitting = $salt;
        }

        if ($bucket >= 50 && $refusing === null) {
            $refusing = $salt;
        }
    }

    expect($admitting)->not->toBeNull()->and($refusing)->not->toBeNull();

    // The environment answers with the salt that would refuse, so a grant can only have come
    // from the campaign's own column.
    config(['edugames.payments.premium_offer.rollout_salt' => $refusing]);
    $this->campaign->forceFill(['rollout_salt' => $admitting])->save();

    app()->forgetInstance(PremiumOfferService::class);
    expect(armOffers()->offerFor($buyer->fresh()))->toBeInstanceOf(PremiumOffer::class);
});

it('falls back to the environment salt for a campaign that carries none', function (): void {
    $this->campaign->forceFill(['rollout_salt' => null])->save();

    $expected = [];
    $seen = [];

    foreach (range(1, 12) as $ignored) {
        $candidate = armBuyer();
        $expected[(int) $candidate->getKey()] = armBucket((int) $candidate->getKey(), 'arm-test', 'salt-a') < 50;
    }

    foreach (array_keys($expected) as $id) {
        app()->forgetInstance(PremiumOfferService::class);
        $seen[$id] = armOffers()->offerFor(User::query()->findOrFail($id)) instanceof PremiumOffer;
    }

    expect($seen)->toBe($expected);
});

it('backfills a campaign that predates the column without touching one that has a salt', function (): void {
    $pinned = PremiumOfferCampaign::query()->create([
        'key' => 'already-pinned',
        'plan_id' => $this->plan->getKey(),
        'is_active' => false,
        'rollout_percentage' => 10,
        'rollout_salt' => 'kept',
        'granted_cap' => 10,
        'offer_lifetime_hours' => 72,
        'stage_gap_days' => 7,
        'cooldown_days' => 30,
        'min_charge_minor' => 1_000_000,
    ]);

    DB::table('premium_offer_campaigns')->where('key', 'arm-test')->update(['rollout_salt' => null]);

    (require base_path('database/migrations/2026_12_22_140000_add_rollout_salt_to_premium_offer_campaigns.php'))->up();

    expect(DB::table('premium_offer_campaigns')->where('key', 'arm-test')->value('rollout_salt'))->toBe('salt-a');
    expect(DB::table('premium_offer_campaigns')->where('id', $pinned->getKey())->value('rollout_salt'))->toBe('kept');
});

it('refuses a salt change once the campaign has granted an offer', function (): void {
    $buyer = null;

    foreach (range(1, 40) as $ignored) {
        $candidate = armBuyer();

        if (armBucket((int) $candidate->getKey(), 'arm-test', 'salt-a') < 50) {
            $buyer = $candidate;

            break;
        }
    }

    expect($buyer)->not->toBeNull();
    expect(armOffers()->offerFor($buyer))->toBeInstanceOf(PremiumOffer::class);

    $campaign = $this->campaign->fresh();

    expect(fn () => $campaign->forceFill(['rollout_salt' => 'redrawn'])->save())
        ->toThrow(RuntimeException::class);

    expect(DB::table('premium_offer_campaigns')->where('key', 'arm-test')->value('rollout_salt'))->toBe('salt-a');
});

it('still allows every other field to move on a running campaign', function (): void {
    $buyer = null;

    foreach (range(1, 40) as $ignored) {
        $candidate = armBuyer();

        if (armBucket((int) $candidate->getKey(), 'arm-test', 'salt-a') < 50) {
            $buyer = $candidate;

            break;
        }
    }

    expect($buyer)->not->toBeNull();
    expect(armOffers()->offerFor($buyer))->toBeInstanceOf(PremiumOffer::class);

    $campaign = $this->campaign->fresh();
    $campaign->forceFill(['rollout_percentage' => 50, 'is_active' => false])->save();

    expect($campaign->fresh()->is_active)->toBeFalse();
});

function armAdmittedBuyer(array $overrides = []): ?User
{
    foreach (range(1, 40) as $ignored) {
        $candidate = armBuyer($overrides);

        if (armBucket((int) $candidate->getKey(), 'arm-test', 'salt-a') < 50) {
            return $candidate;
        }
    }

    return null;
}

it('tests eligibility once a day for the holder of an open offer', function (): void {
    $buyer = armAdmittedBuyer();

    expect($buyer)->not->toBeNull();
    expect(armOffers()->offerFor($buyer))->toBeInstanceOf(PremiumOffer::class);

    app()->forgetInstance(PremiumOfferService::class);

    DB::enableQueryLog();
    armOffers()->offerFor($buyer->fresh());
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    // `ai_material_attempts` is read by the activity probe and by nothing else on this path, so
    // its absence is the eligibility test standing down on the holder's second render.
    $probes = array_values(array_filter(
        $queries,
        fn (string $sql): bool => str_contains($sql, 'ai_material_attempts'),
    ));

    expect($probes)->toBe([]);
    expect(armEvents($this->recorded, 'offer_arm_treatment'))->toHaveCount(1);
});

it('spends the treatment claim on a holder who does not yet qualify', function (): void {
    $buyer = armAdmittedBuyer(['last_login_at' => now()->subDays(90)]);

    expect($buyer)->not->toBeNull();

    PremiumOffer::query()->create([
        'public_id' => bin2hex(random_bytes(12)),
        'user_id' => $buyer->getKey(),
        'campaign_id' => $this->campaign->getKey(),
        'plan_id' => $this->plan->getKey(),
        'stage' => 1,
        'attempt' => 1,
        'discount_bps' => 3000,
        'status' => PremiumOffer::STATUS_GRANTED,
        'granted_at' => now()->subHour(),
        'expires_at' => now()->addDay(),
    ]);

    expect(armOffers()->offerFor($buyer))->toBeInstanceOf(PremiumOffer::class);
    expect(armEvents($this->recorded, 'offer_arm_treatment'))->toHaveCount(0);

    $buyer->forceFill(['last_login_at' => now()])->save();
    app()->forgetInstance(PremiumOfferService::class);

    expect(armOffers()->offerFor($buyer->fresh()))->toBeInstanceOf(PremiumOffer::class);
    expect(armEvents($this->recorded, 'offer_arm_treatment'))->toHaveCount(0);
});

it('spends the treatment claim before the grant path tests eligibility', function (): void {
    $buyer = armAdmittedBuyer(['last_login_at' => now()->subDays(90)]);

    expect($buyer)->not->toBeNull();
    expect(armOffers()->offerFor($buyer))->toBeNull();
    expect(armEvents($this->recorded, 'offer_arm_treatment'))->toHaveCount(0);

    $buyer->forceFill(['last_login_at' => now()])->save();
    app()->forgetInstance(PremiumOfferService::class);

    expect(armOffers()->offerFor($buyer->fresh()))->toBeInstanceOf(PremiumOffer::class);
    expect(armEvents($this->recorded, 'offer_arm_treatment'))->toHaveCount(0);
});
