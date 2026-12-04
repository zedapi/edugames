<?php

namespace App\Console\Commands;

use App\Models\PremiumOffer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PrunePremiumOffersCommand extends Command
{
    private const CHUNK = 500;

    private const MAX_CHUNKS = 2000;

    /**
     * One year from the grant (owner, 2026-12-04): a year covers the whole life of the one-time
     * yearly purchase an offer sells, so the campaign stays measurable against what it sold. The
     * configured value may only lengthen the window, never shorten it.
     */
    public const MINIMUM_RETENTION_DAYS = 365;

    protected $signature = 'billing:prune-premium-offers
        {--chunk=500}
        {--apply : Delete the rows instead of only reporting them}';

    protected $description = 'Report premium offer rows past the one-year retention window, and delete them with --apply. Previews by default.';

    /**
     * The suppression rows are never touched here: one of them is the cooldown that keeps a buyer
     * who refused the ladder from being offered it again, and a prune that removed it would
     * re-open the ladder for exactly the people who said no.
     *
     * The generated promo row is deleted with its offer, because a code nobody redeemed is not
     * evidence of anything; one that carries a redemption is payment evidence and is kept, which
     * is also why the offer's own foreign key nulls rather than cascades.
     */
    public function handle(): int
    {
        $days = max(
            self::MINIMUM_RETENTION_DAYS,
            (int) config('edugames.payments.premium_offer.retention_days', self::MINIMUM_RETENTION_DAYS),
        );
        $cutoff = now()->subDays($days);
        $chunk = max(1, min(5000, (int) ($this->option('chunk') ?: self::CHUNK)));

        if (! $this->option('apply')) {
            $due = PremiumOffer::query()->where('granted_at', '<', $cutoff)->count();

            $this->info(sprintf('billing.premium_offers_prune_preview retention_days=%d rows=%d', $days, $due));

            return self::SUCCESS;
        }

        $removed = 0;
        $codesRemoved = 0;
        $chunks = 0;

        do {
            $rows = PremiumOffer::query()
                ->where('granted_at', '<', $cutoff)
                ->orderBy('id')
                ->limit($chunk)
                ->get(['id', 'promo_code_id']);

            if ($rows->isEmpty()) {
                break;
            }

            $codeIds = $rows->pluck('promo_code_id')->filter()->unique()->values();

            // Resolved before the offers go: the offer row is the only way back to its code, so
            // an interruption between the two deletes would orphan every code in this chunk.
            $deletable = $codeIds->isEmpty()
                ? $codeIds
                : $codeIds->diff(
                    DB::table('promo_code_redemptions')
                        ->whereIn('promo_code_id', $codeIds)
                        ->pluck('promo_code_id')
                        ->unique()
                );

            DB::transaction(function () use ($rows, $deletable, &$removed, &$codesRemoved): void {
                $removed += PremiumOffer::query()->whereIn('id', $rows->pluck('id'))->delete();

                if ($deletable->isNotEmpty()) {
                    $codesRemoved += DB::table('promo_codes')->whereIn('id', $deletable)->delete();
                }
            });

            $chunks++;
        } while ($chunks < self::MAX_CHUNKS);

        if ($chunks >= self::MAX_CHUNKS) {
            Log::warning('billing.premium_offers_prune_capped', ['retention_days' => $days, 'removed' => $removed]);
        }

        Log::info('billing.premium_offers_pruned', [
            'retention_days' => $days,
            'removed' => $removed,
            'codes_removed' => $codesRemoved,
        ]);
        $this->info(sprintf(
            'billing.premium_offers_pruned retention_days=%d removed=%d codes_removed=%d',
            $days,
            $removed,
            $codesRemoved,
        ));

        return self::SUCCESS;
    }
}
