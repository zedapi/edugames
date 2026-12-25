<?php

namespace App\Jobs;

use App\Models\EmailDomainVerdict;
use App\Services\Mail\EmailDomainResolver;
use App\Support\PlaceholderEmail;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class CheckEmailDomainJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 300;

    public function __construct(private readonly string $domain) {}

    public static function forAddress(?string $address): ?self
    {
        if (PlaceholderEmail::isUndeliverable($address)) {
            return null;
        }

        $domain = EmailDomainVerdict::domainOf($address);

        return $domain === '' ? null : new self($domain);
    }

    public static function dispatchFor(?string $address): void
    {
        $job = self::forAddress($address);

        if ($job === null) {
            return;
        }

        try {
            $job->dispatchSelf();
        } catch (Throwable $exception) {
            // The verdict is a background nicety; a queue that refuses the job must
            // never take the registration or the address change down with it.
            Log::warning('mail.domain_check_dispatch_failed', [
                'error_type' => $exception::class,
            ]);
        }
    }

    private function dispatchSelf(): void
    {
        dispatch($this);
    }

    public function handle(EmailDomainResolver $resolver): void
    {
        $domain = EmailDomainVerdict::normalizeDomain($this->domain);

        if ($domain === '') {
            return;
        }

        $record = EmailDomainVerdict::query()->firstOrCreate(['domain' => $domain]);
        $record->recordLookup($resolver->lookup($domain));
    }

    public function uniqueId(): string
    {
        return $this->domain;
    }
}
