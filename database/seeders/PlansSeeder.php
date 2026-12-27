<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;

class PlansSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->plans() as $planData) {
            // The schema-baseline migration runs this seeder before the later
            // seat-column migration exists, so a team plan cannot be written on
            // that first pass. It is created by the next explicit seeder run.
            if (($planData['is_team'] ?? false) && ! Schema::hasColumn('plans', 'is_team')) {
                continue;
            }

            $features = $planData['features'];
            unset($planData['features']);
            $seatPrices = $planData['seat_prices'] ?? [];
            unset($planData['seat_prices']);
            $price = (int) $planData['price'];
            unset($planData['price']);
            $planData['price_minor'] = $price * 100;

            $plan = Plan::unguarded(fn (): Plan => Plan::query()->updateOrCreate(
                ['code' => $planData['code']],
                Arr::except($planData, ['code']),
            ),
            );

            $featureKeys = array_keys($features);

            foreach ($features as $featureKey => $feature) {
                $plan->features()->updateOrCreate(
                    ['feature_key' => $featureKey],
                    [
                        'limit_value' => $feature['unlimited'] ? null : $feature['limit_value'],
                        'unlimited' => $feature['unlimited'],
                        'period' => $feature['period'],
                    ],
                );
            }

            $plan->features()
                ->whereNotIn('feature_key', $featureKeys)
                ->delete();

            $this->syncSeatPrices($plan, $seatPrices);
        }
    }

    /**
     * @param  array<int, array{min_seats:int, max_seats:int|null, unit_price:int}>  $bands
     */
    private function syncSeatPrices(Plan $plan, array $bands): void
    {
        if ($bands === [] || ! Schema::hasTable('plan_seat_prices')) {
            return;
        }

        $this->assertLadderIsSound($plan, $bands);

        foreach ($bands as $band) {
            $plan->seatPrices()->updateOrCreate(
                ['min_seats' => $band['min_seats']],
                [
                    'max_seats' => $band['max_seats'],
                    'unit_price_minor' => $band['unit_price'] * 100,
                ],
            );
        }

        $plan->seatPrices()
            ->whereNotIn('min_seats', array_column($bands, 'min_seats'))
            ->delete();
    }

    /**
     * A gap or an inversion in the ladder silently mis-prices a licence, so the
     * seeder refuses to write one.
     *
     * @param  array<int, array{min_seats:int, max_seats:int|null, unit_price:int}>  $bands
     */
    private function assertLadderIsSound(Plan $plan, array $bands): void
    {
        usort($bands, static fn (array $a, array $b): int => $a['min_seats'] <=> $b['min_seats']);

        if ($bands[0]['min_seats'] !== (int) $plan->seat_min) {
            throw new \RuntimeException("Seat ladder for plan [{$plan->code}] must start at seat_min.");
        }

        $previous = null;

        foreach ($bands as $band) {
            if ($previous !== null) {
                if ($previous['max_seats'] === null || $band['min_seats'] !== $previous['max_seats'] + 1) {
                    throw new \RuntimeException("Seat ladder for plan [{$plan->code}] is not contiguous.");
                }

                if ($band['unit_price'] > $previous['unit_price']) {
                    throw new \RuntimeException("Seat ladder for plan [{$plan->code}] must not increase with volume.");
                }
            }

            if ($band['max_seats'] !== null && $band['max_seats'] < $band['min_seats']) {
                throw new \RuntimeException("Seat ladder band for plan [{$plan->code}] is inverted.");
            }

            $previous = $band;
        }
    }

    private function plans(): array
    {
        return [
            [
                'code' => 'free',
                'name' => 'FREE',
                'description' => 'Bepul',
                'price' => 0,
                'currency' => 'UZS',
                'billing_period' => 'free',
                'duration_months' => 0,
                'is_public' => true,
                'is_active' => true,
                'is_recommended' => false,
                'sort_order' => 10,
                'features' => [
                    // The free grant is one-time and never rolls forward, so these
                    // allowances cover a single 30-day period and only reset on an
                    // upgrade to a paid plan.
                    'worksheet' => $this->limited(10),
                    'math_crossword' => $this->limited(10),
                    'crossword' => $this->limited(3),
                    'topic' => $this->limited(3),
                    'presentation' => $this->limited($this->presentations('free'), 'lifetime'),
                    'game_set' => $this->limited(1, 'lifetime'),
                    'game_free' => $this->unlimited(),
                    'support' => $this->unlimited(),
                    // Library reading is omitted on FREE. Owner decision 2026-12-05.
                ],
            ],
            [
                'code' => 'plus',
                'name' => 'PLUS',
                'description' => '1 - oylik',
                'price' => 48000,
                'currency' => 'UZS',
                'billing_period' => 'monthly',
                'duration_months' => 1,
                'is_public' => true,
                'is_active' => true,
                'is_recommended' => false,
                'sort_order' => 20,
                'features' => [
                    'worksheet' => $this->limited(100),
                    'math_crossword' => $this->limited(100),
                    'crossword' => $this->limited(15),
                    'topic' => $this->limited(15),
                    'presentation' => $this->limited($this->presentations('plus'), 'monthly'),
                    'game_set' => $this->limited($this->monthlyGameSets('plus'), 'monthly'),
                    'game_free' => $this->unlimited(),
                    'support' => $this->unlimited(),
                    'library' => $this->unlimited(),
                    'lesson' => $this->unlimited(),
                ],
            ],
            [
                'code' => 'premium',
                'name' => 'PREMIUM',
                'description' => '3 - oylik',
                'price' => 96000,
                'currency' => 'UZS',
                'billing_period' => 'quarterly',
                'duration_months' => 3,
                'is_public' => true,
                'is_active' => true,
                'is_recommended' => true,
                'sort_order' => 30,
                'features' => [
                    'worksheet' => $this->limited(200),
                    'math_crossword' => $this->limited(200),
                    'crossword' => $this->limited(25),
                    'topic' => $this->limited(25),
                    'presentation' => $this->limited($this->presentations('premium'), 'monthly'),
                    'game_set' => $this->limited($this->monthlyGameSets('premium'), 'monthly'),
                    'game_free' => $this->unlimited(),
                    'support' => $this->unlimited(),
                    'library' => $this->unlimited(),
                    'lesson' => $this->unlimited(),
                ],
            ],
            [
                'code' => 'vip',
                'name' => 'VIP',
                'description' => '12 - oylik',
                'price' => 259000,
                'currency' => 'UZS',
                'billing_period' => 'yearly',
                'duration_months' => 12,
                'is_public' => true,
                'is_active' => true,
                'is_recommended' => false,
                'sort_order' => 40,
                'features' => [
                    'worksheet' => $this->limited(300),
                    'math_crossword' => $this->limited(300),
                    'crossword' => $this->limited(40),
                    'topic' => $this->limited(40),
                    'presentation' => $this->limited($this->presentations('vip'), 'monthly'),
                    'game_set' => $this->unlimited('subscription'),
                    'game_free' => $this->unlimited(),
                    'support' => $this->unlimited(),
                    'library' => $this->unlimited(),
                    'lesson' => $this->unlimited(),
                ],
            ],
            [
                // Seat licence for schools and learning centres. Entitlements equal VIP;
                // the organization value is the admin console and the invoice documents.
                // Published; every entry point stays behind `organizations.enabled`, which is
                // the flag the owner opens staging with and production separately (O-5, O-9).
                'code' => 'team',
                'name' => 'TEAM',
                'description' => 'Maktab / Jamoa',
                'price' => 199000,
                'currency' => 'UZS',
                'billing_period' => 'yearly',
                'duration_months' => 12,
                'is_public' => true,
                'is_active' => true,
                'is_recommended' => false,
                'is_team' => true,
                'seat_min' => 3,
                'seat_max' => 99,
                'sort_order' => 50,
                'features' => [
                    'worksheet' => $this->limited(300),
                    'math_crossword' => $this->limited(300),
                    'crossword' => $this->limited(40),
                    'topic' => $this->limited(40),
                    'presentation' => $this->limited($this->presentations('team'), 'monthly'),
                    'game_set' => $this->limited($this->monthlyGameSets('team'), 'monthly'),
                    'game_free' => $this->unlimited(),
                    'support' => $this->unlimited(),
                    'library' => $this->unlimited(),
                    'lesson' => $this->unlimited(),
                ],
                'seat_prices' => [
                    ['min_seats' => 3, 'max_seats' => 9, 'unit_price' => 199000],
                    ['min_seats' => 10, 'max_seats' => 29, 'unit_price' => 179100],
                    ['min_seats' => 30, 'max_seats' => 99, 'unit_price' => 159200],
                ],
            ],
            [
                'code' => 'gift',
                'name' => 'GIFT',
                'description' => 'Doimiy mijozlar uchun',
                'price' => 0,
                'currency' => 'UZS',
                'billing_period' => 'gift',
                'duration_months' => 0,
                'is_public' => false,
                'is_active' => true,
                'is_recommended' => false,
                'sort_order' => 90,
                'features' => [
                    'worksheet' => $this->limited(10),
                    'math_crossword' => $this->limited(10),
                    'crossword' => $this->limited(10),
                    'topic' => $this->limited(10),
                    'presentation' => $this->limited($this->presentations('gift')),
                    'game_set' => $this->limited(10),
                    'game_free' => $this->unlimited(),
                    'support' => $this->unlimited(),
                    // Library reading is omitted on GIFT. Owner decision 2026-12-05.
                ],
            ],
        ];
    }

    private function presentations(string $code): int
    {
        return max(0, (int) config('plans.presentation_quotas.'.$code, 0));
    }

    private function monthlyGameSets(string $code): int
    {
        return max(0, (int) config('plans.game_set_monthly_quotas.'.$code, 0));
    }

    private function limited(int $value, string $period = 'subscription'): array
    {
        return [
            'limit_value' => $value,
            'unlimited' => false,
            'period' => $period,
        ];
    }

    private function unlimited(string $period = 'lifetime'): array
    {
        return [
            'limit_value' => null,
            'unlimited' => true,
            'period' => $period,
        ];
    }
}
