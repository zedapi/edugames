<?php

use App\Models\Plan;
use App\Models\PlanSeatPrice;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    private const PLAN_CODE = 'team';

    /**
     * `min_seats => [max_seats, unit_price_minor]`.
     */
    private const BANDS = [
        3 => [9, 19_900_000],
        10 => [29, 17_910_000],
        30 => [99, 15_920_000],
    ];

    private const SUPERSEDED_BANDS = [
        3 => [9, 19_900_000],
        10 => [24, 17_900_000],
        25 => [49, 16_900_000],
        50 => [99, 15_900_000],
    ];

    public function up(): void
    {
        $this->apply(self::BANDS, [25, 50], true);
    }

    public function down(): void
    {
        $this->apply(self::SUPERSEDED_BANDS, [30], false);
    }

    /**
     * The superseded bands are deleted rather than left behind: `resolveBand()` takes the
     * highest matching `min_seats`, so a stale 50–99 row would keep answering above 50 and
     * the new top band would never be reached. Only those rows are removed — a band an
     * operator added by hand is reported, never destroyed by a price migration.
     *
     * @param  array<int, array{0:int|null, 1:int}>  $bands
     * @param  array<int, int>  $supersededMinSeats
     */
    private function apply(array $bands, array $supersededMinSeats, bool $published): void
    {
        $plan = Plan::query()->where('code', self::PLAN_CODE)->first();

        if (! $plan instanceof Plan) {
            echo 'apply_three_band_team_seat_ladder: plan ['.self::PLAN_CODE.'] is absent, nothing written'.PHP_EOL;

            return;
        }

        // Publishing the row is not opening the section: every entry point — pricing tab,
        // checkout, console, API, navigation — stays behind `organizations.enabled`, which the
        // owner flips per environment (O-5, O-9).
        $plan->forceFill(['is_public' => $published])->save();

        foreach ($bands as $minSeats => $band) {
            PlanSeatPrice::query()->updateOrCreate(
                ['plan_id' => $plan->getKey(), 'min_seats' => $minSeats],
                ['max_seats' => $band[0], 'unit_price_minor' => $band[1]],
            );
        }

        $removed = PlanSeatPrice::query()
            ->where('plan_id', $plan->getKey())
            ->whereIn('min_seats', $supersededMinSeats)
            ->delete();

        $foreign = PlanSeatPrice::query()
            ->where('plan_id', $plan->getKey())
            ->whereNotIn('min_seats', array_keys($bands))
            ->pluck('min_seats')
            ->all();

        echo 'apply_three_band_team_seat_ladder: '.count($bands).' band(s) written, '.$removed.' superseded band(s) removed'.PHP_EOL;

        if ($foreign !== []) {
            echo 'apply_three_band_team_seat_ladder: band(s) outside the published ladder left in place at min_seats '
                .implode(', ', $foreign).' — resolveBand() takes the highest match, so review them'.PHP_EOL;
        }
    }
};
