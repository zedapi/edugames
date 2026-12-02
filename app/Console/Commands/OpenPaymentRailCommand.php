<?php

namespace App\Console\Commands;

use App\Models\PaymentEvent;
use App\Models\PaymentProvider;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentEventRecorder;
use App\Services\Billing\Providers\LemonSqueezyClient;
use App\Services\Billing\Providers\LemonSqueezyPaymentProvider;
use App\Services\Billing\Providers\LemonSqueezyStoreCurrencyLedger;
use App\Services\Billing\Providers\LemonSqueezyStores;
use App\Services\Billing\Webhooks\WebhookSourceGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OpenPaymentRailCommand extends Command
{
    protected $signature = 'billing:open-rail
        {code?* : Provider codes to open}
        {--check : Report the state of every first-party rail; it opens and closes nothing, and records the currency the provider reports for each store}';

    protected $description = 'Open a first-party payment rail, or report which rails are open. The only writer of payment_providers.is_active outside a migration.';

    /**
     * Resolved per run, never injected: `isProviderAvailable()` memoises its answer for the life of
     * the instance, and this command changes the row that answer is read from.
     */
    private function checkout(): CheckoutService
    {
        return app(CheckoutService::class);
    }

    private function source(): WebhookSourceGate
    {
        return app(WebhookSourceGate::class);
    }

    public function handle(): int
    {
        if ((bool) $this->option('check')) {
            return $this->report();
        }

        /** @var array<int, string> $codes */
        $codes = (array) $this->argument('code');

        if ($codes === []) {
            $this->error('Name at least one rail, or pass --check.');

            return self::FAILURE;
        }

        // The allowlist is the platform's own rails and nothing else: an imported legacy code or
        // an audit-created row may never be opened from here, which is what keeps
        // `LegacyBillingSqlImporter` free to create every unknown provider closed.
        $unknown = array_values(array_diff($codes, array_keys(CheckoutService::PROVIDERS)));

        if ($unknown !== []) {
            $this->error(sprintf(
                'Not a first-party rail: %s. Allowed: %s.',
                implode(', ', $unknown),
                implode(', ', array_keys(CheckoutService::PROVIDERS)),
            ));

            return self::FAILURE;
        }

        // Every check runs before the first write. A rail opened and then reported unready is a
        // rail selling on a dead money path until somebody reads the exit code: the card renders
        // from `is_active` alone, and nothing re-closes it.
        $unconfigured = [];
        $blind = [];

        foreach ($codes as $code) {
            if (! $this->checkout()->providerConfigIsComplete($code)) {
                $unconfigured[] = $code;
            }

            if (($fault = $this->source()->fault($code)) !== null) {
                $blind[$code] = $fault;
            }
        }

        if ($unconfigured !== [] || $blind !== []) {
            return $this->refuseGaps(
                $unconfigured === [] ? null : sprintf(
                    'Not opened — configuration is missing for: %s. The card would not render.',
                    implode(', ', $unconfigured),
                ),
                $blind,
                'Not opened',
            );
        }

        DB::transaction(function () use ($codes): void {
            foreach ($codes as $code) {
                $provider = PaymentProvider::query()->firstOrNew(['code' => $code]);
                $existed = $provider->exists;

                $provider->forceFill([
                    'name' => $provider->name ?: CheckoutService::PROVIDERS[$code],
                    'is_active' => true,
                ])->save();

                $this->line(sprintf('%s: open (%s).', $code, $existed ? 'row updated' : 'row created'));
            }
        });

        return self::SUCCESS;
    }

    private function report(): int
    {
        $closed = [];
        $blind = [];
        $currencyMismatches = [];

        foreach (array_keys(CheckoutService::PROVIDERS) as $code) {
            $provider = PaymentProvider::query()->where('code', $code)->first();
            $open = $provider !== null && (bool) $provider->is_active;
            $purchasable = $this->checkout()->isProviderAvailable($code);

            $fault = $open ? $this->source()->fault($code) : null;

            $this->line(sprintf(
                '%s: %s, %s%s.',
                $code,
                $provider === null ? 'no row' : ($open ? 'open' : 'closed'),
                $purchasable ? 'purchasable' : 'not purchasable',
                $fault === null ? '' : ', webhook allowlist '.$fault,
            ));

            if ($code === LemonSqueezyPaymentProvider::CODE) {
                foreach (LemonSqueezyStores::keys() as $storeKey) {
                    $state = LemonSqueezyStores::state($storeKey);

                    if ($state === LemonSqueezyStores::STATE_ABSENT) {
                        continue;
                    }

                    $configuredCurrency = LemonSqueezyStores::currency($storeKey);
                    $providerCurrency = $this->providerStoreCurrency($storeKey, $state);

                    $this->line(sprintf(
                        '  store %s: %s, currency %s%s.',
                        $storeKey,
                        $state,
                        $configuredCurrency,
                        $providerCurrency === null ? ' (provider not asked)' : ', provider says '.$providerCurrency,
                    ));

                    // A store configured as dollars while its api key still points at the
                    // soum store passes the adapter's own check and charges 4.99 soum, so
                    // the configured value is proved against the account, not trusted. The
                    // answer is recorded either way: the adapter refuses a checkout on a
                    // contradiction this probe observed, and on nothing else.
                    if ($providerCurrency !== null) {
                        app(LemonSqueezyStoreCurrencyLedger::class)->observe($storeKey, $providerCurrency);
                    }

                    if ($providerCurrency !== null && $providerCurrency !== $configuredCurrency) {
                        $currencyMismatches[$storeKey] = $configuredCurrency.' vs '.$providerCurrency;

                        Log::error('billing.lemon_squeezy.store_currency_mismatch', [
                            'store_key' => $storeKey,
                            'configured_currency' => $configuredCurrency,
                            'provider_currency' => $providerCurrency,
                        ]);
                        // A log line reaches a file nobody opens; the invariant monitor's
                        // own violations are payment events for exactly that reason.
                        app(PaymentEventRecorder::class)->record(
                            PaymentEvent::STORE_CURRENCY_MISMATCH,
                            PaymentEvent::SEVERITY_ERROR,
                            providerCode: LemonSqueezyPaymentProvider::CODE,
                            context: [
                                'reason' => 'probe',
                                'store_key' => $storeKey,
                                'configured_currency' => $configuredCurrency,
                                'observed_currency' => $providerCurrency,
                            ],
                        );
                    }
                }
            }

            if (! $purchasable) {
                $closed[] = $code;
            }

            if ($fault !== null) {
                $blind[$code] = $fault;
            }
        }

        $exit = $this->refuseGaps(
            $closed === [] ? null : sprintf('Not purchasable: %s.', implode(', ', $closed)),
            $blind,
            'Open but deaf',
        );

        if ($currencyMismatches !== []) {
            $this->error(sprintf(
                'Store currency mismatch: %s. The configured currency is the unit `custom_price` is read in, so a mismatch charges the wrong amount.',
                implode(', ', array_map(
                    static fn (string $key, string $pair): string => $key.' '.$pair,
                    array_keys($currencyMismatches),
                    $currencyMismatches,
                )),
            ));

            return self::FAILURE;
        }

        return $exit;
    }

    /**
     * The provider is asked only for a complete store, and only on `--check`: a provider
     * outage may never be what decides whether a rail is open.
     */
    private function providerStoreCurrency(string $storeKey, string $state): ?string
    {
        if ($state !== LemonSqueezyStores::STATE_COMPLETE) {
            return null;
        }

        $response = app(LemonSqueezyClient::class)->forStore($storeKey)->providerStoreCurrency(10);

        return $response['ok'] ? (string) $response['currency'] : null;
    }

    /**
     * Both gaps are named in one run: an operator at the cutover window who fixes the credential
     * and re-runs must not then discover the allowlist.
     *
     * @param  array<string, string>  $blind
     */
    private function refuseGaps(?string $unpurchasable, array $blind, string $lead): int
    {
        if ($unpurchasable !== null) {
            $this->error($unpurchasable);
        }

        if ($blind !== []) {
            $this->error(sprintf(
                '%s — the webhook source gate is not a gate for: %s. Production either drops every callback before any signature check or admits every caller, so payers are charged and nothing is captured.',
                $lead,
                implode(', ', array_map(
                    static fn (string $code, string $fault): string => $code.' '.$fault,
                    array_keys($blind),
                    $blind,
                )),
            ));
        }

        return $unpurchasable === null && $blind === [] ? self::SUCCESS : self::FAILURE;
    }
}
