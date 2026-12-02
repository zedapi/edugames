<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Reports whether the sending domain publishes the three records Gmail and
 * Yahoo require from a bulk sender. It reports; it never flips the flag.
 */
class CheckMailAuthenticationCommand extends Command
{
    protected $signature = 'notifications:check-mail-authentication {--domain= : Override the domain taken from the configured from address}';

    protected $description = 'Check that the sending domain publishes SPF, DKIM and DMARC before broadcast e-mail is enabled.';

    public function handle(): int
    {
        $domain = $this->resolveDomain();

        if ($domain === '') {
            $this->error('No sending domain: set MAIL_FROM_ADDRESS or pass --domain.');

            return self::FAILURE;
        }

        if (! function_exists('dns_get_record')) {
            $this->error('dns_get_record() is unavailable in this PHP build; check the records manually.');

            return self::FAILURE;
        }

        $this->line('domain: '.$domain);

        $spf = $this->firstTxtMatching($domain, '/^v=spf1\b/i');
        $dmarc = $this->firstTxtMatching('_dmarc.'.$domain, '/^v=DMARC1\b/i');
        $dkim = $this->dkimSelector($domain);

        $ok = $this->report('SPF', $spf !== null, $spf)
            && $this->report('DKIM', $dkim !== null, $dkim === null ? null : 'selector '.$dkim)
            && $this->report('DMARC', $dmarc !== null, $dmarc);

        if ($dmarc !== null && ! preg_match('/\bp=(quarantine|reject)\b/i', $dmarc)) {
            $this->warn('DMARC policy is p=none: publish quarantine or reject before sending bulk mail.');
            $ok = false;
        }

        if (! $ok) {
            $this->error('Broadcast e-mail must stay disabled until every record above is published.');

            return self::FAILURE;
        }

        $this->info('All three records are published.');

        return self::SUCCESS;
    }

    private function report(string $label, bool $present, ?string $value): bool
    {
        $present
            ? $this->info(sprintf('%-5s ok   %s', $label, $value ?? ''))
            : $this->error(sprintf('%-5s missing', $label));

        return $present;
    }

    private function resolveDomain(): string
    {
        $override = trim((string) $this->option('domain'));

        if ($override !== '') {
            return ltrim($override, '@');
        }

        $from = trim((string) (config('mail.from.address') ?: config('edugames.brevo.smtp.from_address')));

        return str_contains($from, '@') ? substr(strrchr($from, '@'), 1) : '';
    }

    private function firstTxtMatching(string $host, string $pattern): ?string
    {
        foreach ($this->txt($host) as $record) {
            if (preg_match($pattern, $record) === 1) {
                return $record;
            }
        }

        return null;
    }

    /**
     * Selectors are provider-specific and cannot be enumerated over DNS, so the
     * common ones are probed and the first that answers is reported.
     */
    private function dkimSelector(string $domain): ?string
    {
        foreach (['mail', 'brevo1', 'brevo2', 'default', 'selector1', 'selector2', 's1', 's2', 'google', 'k1'] as $selector) {
            if ($this->txt($selector.'._domainkey.'.$domain) !== []) {
                return $selector;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function txt(string $host): array
    {
        $records = @dns_get_record($host, DNS_TXT);

        if (! is_array($records)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (array $record): string => trim((string) ($record['txt'] ?? '')),
            $records,
        )));
    }
}
