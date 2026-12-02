<?php

namespace App\Services\Mail;

use App\Enums\EmailDomainStatus;
use App\Models\EmailDomainVerdict;
use Illuminate\Support\Facades\Log;
use React\Dns\Config\Config;
use React\Dns\Model\Message;
use React\Dns\Query\Query;
use React\Dns\Query\TimeoutExecutor;
use React\Dns\Query\UdpTransportExecutor;
use React\EventLoop\Loop;
use Throwable;

class EmailDomainResolver
{
    public function lookup(string $domain): EmailDomainStatus
    {
        $domain = EmailDomainVerdict::normalizeDomain($domain);

        if ($domain === '' || ! str_contains($domain, '.')) {
            return EmailDomainStatus::Unknown;
        }

        try {
            $mx = $this->query($domain, Message::TYPE_MX);
        } catch (Throwable $e) {
            return $this->unknown($domain, $e);
        }

        if ($mx->rcode === Message::RCODE_NAME_ERROR) {
            return EmailDomainStatus::Dead;
        }

        if ($mx->rcode !== Message::RCODE_OK) {
            return EmailDomainStatus::Unknown;
        }

        $targets = $this->mxTargets($mx);

        if ($targets !== []) {
            return $this->allTargetsUndeliverable($targets) ? EmailDomainStatus::Dead : EmailDomainStatus::Ok;
        }

        try {
            $a = $this->query($domain, Message::TYPE_A);
            $aaaa = $this->query($domain, Message::TYPE_AAAA);
        } catch (Throwable $e) {
            return $this->unknown($domain, $e);
        }

        if ($a->rcode === Message::RCODE_NAME_ERROR && $aaaa->rcode === Message::RCODE_NAME_ERROR) {
            return EmailDomainStatus::Dead;
        }

        if ($a->rcode !== Message::RCODE_OK || $aaaa->rcode !== Message::RCODE_OK) {
            return EmailDomainStatus::Unknown;
        }

        return $this->addressRecords($a) === [] && $this->addressRecords($aaaa) === []
            ? EmailDomainStatus::Dead
            : EmailDomainStatus::Ok;
    }

    private function unknown(string $domain, Throwable $e): EmailDomainStatus
    {
        Log::info('mail.domain_lookup_unknown', [
            'domain' => $domain,
            'error_type' => $e::class,
        ]);

        return EmailDomainStatus::Unknown;
    }

    /**
     * @return list<string>
     */
    private function mxTargets(Message $message): array
    {
        $targets = [];

        foreach ($message->answers as $record) {
            if ($record->type !== Message::TYPE_MX || ! is_array($record->data)) {
                continue;
            }

            $targets[] = strtolower(trim((string) ($record->data['target'] ?? ''), " \t\n\r\0\x0B."));
        }

        return $targets;
    }

    /**
     * @return list<string>
     */
    private function addressRecords(Message $message): array
    {
        $addresses = [];

        foreach ($message->answers as $record) {
            if (in_array($record->type, [Message::TYPE_A, Message::TYPE_AAAA], true)
                && is_string($record->data)
                && $record->data !== ''
            ) {
                $addresses[] = $record->data;
            }
        }

        return $addresses;
    }

    /**
     * @param  list<string>  $targets
     */
    private function allTargetsUndeliverable(array $targets): bool
    {
        foreach ($targets as $target) {
            if (! $this->isUndeliverableTarget($target)) {
                return false;
            }
        }

        return true;
    }

    private function isUndeliverableTarget(string $target): bool
    {
        if ($target === '') {
            return true;
        }

        if ($target === 'localhost' || str_ends_with($target, '.localhost')) {
            return true;
        }

        if (filter_var($target, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        return false;
    }

    protected function query(string $domain, int $type): Message
    {
        $executor = new TimeoutExecutor(
            new UdpTransportExecutor($this->nameserver()),
            $this->timeoutSeconds(),
        );

        $message = null;
        $failure = null;

        $executor->query(new Query($domain, $type, Message::CLASS_IN))->then(
            function (Message $response) use (&$message): void {
                $message = $response;
                Loop::stop();
            },
            function (Throwable $e) use (&$failure): void {
                $failure = $e;
                Loop::stop();
            },
        );

        Loop::run();

        if ($failure !== null) {
            throw $failure;
        }

        if (! $message instanceof Message) {
            throw new \RuntimeException('The DNS query returned no response.');
        }

        return $message;
    }

    private function nameserver(): string
    {
        $configured = trim((string) config('edugames.mail.domain_nameserver', ''));

        if ($configured !== '') {
            return $configured;
        }

        $system = Config::loadSystemConfigBlocking()->nameservers;

        return $system === [] ? '8.8.8.8:53' : (string) reset($system);
    }

    private function timeoutSeconds(): float
    {
        $timeout = (float) config('edugames.mail.domain_lookup_timeout', 3.0);

        return $timeout > 0.0 ? min($timeout, 10.0) : 3.0;
    }
}
