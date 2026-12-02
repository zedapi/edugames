<?php

namespace App\Console\Commands;

use App\Models\Plan;
use App\Models\PlanProviderPrice;
use App\Services\Billing\Providers\LemonSqueezyPaymentProvider;
use App\Services\Billing\Providers\LemonSqueezyStores;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * The only writer of `plan_provider_prices` inside the application. The table carries no
 * effective dating, so a write here is an operator action with no scheduling primitive and
 * the intent snapshot is the price history; `--confirm` is what separates a read from it.
 */
class SetProviderPriceCommand extends Command
{
    protected $signature = 'billing:set-provider-price
        {plan : Plan code}
        {provider : Provider code}
        {--price-minor= : Absolute price in minor units, or "null" to clear it}
        {--currency= : Currency of the absolute price, or "null" to clear it}
        {--store-key= : Store that sells this plan}
        {--variant-id= : Provider variant id}
        {--markup-minor= : Delta in minor units, used when no absolute price is set}
        {--confirm : Write the row; without it nothing is saved}';

    protected $description = 'Read or set one plan\'s provider price row, refusing a half-written absolute price.';

    public function handle(): int
    {
        $plan = Plan::query()->where('code', strtolower(trim((string) $this->argument('plan'))))->first();

        if (! $plan instanceof Plan) {
            $this->error('No plan carries that code.');

            return self::FAILURE;
        }

        $providerCode = strtolower(trim((string) $this->argument('provider')));
        $row = PlanProviderPrice::forPlan((int) $plan->getKey(), $providerCode);

        if (! $row instanceof PlanProviderPrice) {
            $this->error('No provider price row exists for that plan and provider; the seed migration owns its creation.');

            return self::FAILURE;
        }

        $this->line('before: '.$this->describe($row));

        $changes = $this->changes();

        if ($changes === []) {
            return self::SUCCESS;
        }

        $storeKey = $changes['store_key'] ?? $row->store_key;

        if ($providerCode === LemonSqueezyPaymentProvider::CODE && ! in_array($storeKey, LemonSqueezyStores::configured(), true)) {
            $this->error('That store key is not a configured store, so nothing could sell this price.');

            return self::FAILURE;
        }

        $row->fill($changes);

        // `custom_price` is read in the store's currency, so a row whose unit the store does
        // not sell is not charged wrongly — the adapter refuses it — but it leaves the rail
        // dead with no buyer-visible reason, which is the quieter failure. A row carrying no
        // absolute price quotes `plans.price_minor`, which is soum, so it is the same
        // incoherence written without naming a currency at all.
        if ($providerCode === LemonSqueezyPaymentProvider::CODE) {
            $rowCurrency = $row->currency === null ? null : strtoupper(trim((string) $row->currency));
            $storeCurrency = LemonSqueezyStores::currency((string) $storeKey);

            if (($rowCurrency ?? 'UZS') !== $storeCurrency) {
                $this->error($rowCurrency === null
                    ? sprintf(
                        'Store %s sells %s, and a row with no absolute price quotes the plan\'s soum price: set --price-minor and --currency in the same write.',
                        $storeKey,
                        $storeCurrency,
                    )
                    : sprintf(
                        'Store %s sells %s, so a %s price on it would leave the rail refusing its own checkout.',
                        $storeKey,
                        $storeCurrency,
                        $rowCurrency,
                    ));

                return self::FAILURE;
            }
        }

        try {
            $this->previewOrSave($row);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (QueryException $exception) {
            // The table is unique on `(provider_code, provider_variant_id)`, so a variant id
            // already bound to another plan is an operator mistake, not a crash.
            $this->error('The database refused that row; a variant id already in use on this provider is the likely cause.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function previewOrSave(PlanProviderPrice $row): void
    {
        // The model holds the refusals, so a preview validates by the same rule a write
        // would: an operator never learns about a half-written pair only after saving it.
        $row->validateForWrite();

        if (! (bool) $this->option('confirm')) {
            $this->line('would write: '.$this->describe($row).' (pass --confirm to save)');

            return;
        }

        $row->save();
        $this->line('after: '.$this->describe($row->fresh()));
    }

    /**
     * @return array<string, mixed>
     */
    private function changes(): array
    {
        $changes = [];

        if ($this->option('price-minor') !== null) {
            $value = trim((string) $this->option('price-minor'));
            $changes['price_minor'] = $value === 'null' ? null : (int) $value;
        }

        if ($this->option('currency') !== null) {
            $value = strtoupper(trim((string) $this->option('currency')));
            $changes['currency'] = $value === 'NULL' ? null : $value;
        }

        if ($this->option('store-key') !== null) {
            $changes['store_key'] = trim((string) $this->option('store-key'));
        }

        if ($this->option('variant-id') !== null) {
            $changes['provider_variant_id'] = trim((string) $this->option('variant-id'));
        }

        if ($this->option('markup-minor') !== null) {
            $changes['markup_minor'] = max(0, (int) $this->option('markup-minor'));
        }

        return $changes;
    }

    private function describe(?PlanProviderPrice $row): string
    {
        if (! $row instanceof PlanProviderPrice) {
            return 'no row';
        }

        return sprintf(
            'price_minor=%s currency=%s store_key=%s variant=%s markup_minor=%d',
            $row->price_minor === null ? 'null' : (string) $row->price_minor,
            $row->currency === null ? 'null' : $row->currency,
            $row->store_key,
            $row->provider_variant_id === '' ? 'null' : $row->provider_variant_id,
            (int) $row->markup_minor,
        );
    }
}
