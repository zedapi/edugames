<?php

namespace App\Services\Mail;

use App\Enums\EmailDomainStatus;
use App\Enums\EmailGuardVerdict;
use App\Models\EmailDomainVerdict;
use App\Support\EmailTypoSuggester;
use Illuminate\Support\Facades\Log;
use Throwable;

class EmailDomainGuard
{
    /** @var array<string, EmailGuardVerdict> */
    private array $cache = [];

    public function verdictFor(string $address): EmailGuardVerdict
    {
        try {
            return $this->resolveVerdict($address);
        } catch (Throwable $e) {
            Log::warning('mail.domain_guard_failed', [
                'error_type' => $e::class,
            ]);

            return EmailGuardVerdict::Allowed;
        }
    }

    public function isBlocked(string $address): bool
    {
        return $this->verdictFor($address)->isBlocked();
    }

    protected function resolveVerdict(string $address): EmailGuardVerdict
    {
        $domain = EmailDomainVerdict::domainOf($address);

        if ($domain === '') {
            return EmailGuardVerdict::Allowed;
        }

        if (array_key_exists($domain, $this->cache)) {
            return $this->cache[$domain];
        }

        if (EmailTypoSuggester::isKnownTypo($domain)) {
            return $this->cache[$domain] = EmailGuardVerdict::BlockedTypo;
        }

        if (! (bool) config('edugames.mail.domain_guard_enabled', false)) {
            return $this->cache[$domain] = EmailGuardVerdict::Allowed;
        }

        $stored = EmailDomainVerdict::query()->where('domain', $domain)->first();

        $verdict = $stored !== null && $stored->domain === $domain && EmailDomainStatus::normalize($stored->verdict) === EmailDomainStatus::Dead
            ? EmailGuardVerdict::BlockedDead
            : EmailGuardVerdict::Allowed;

        return $this->cache[$domain] = $verdict;
    }
}
