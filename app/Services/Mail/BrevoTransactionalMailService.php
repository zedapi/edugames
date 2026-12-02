<?php

namespace App\Services\Mail;

use App\Enums\MailSendResult;
use App\Support\MailType;
use App\Support\PlaceholderEmail;
use App\Support\SafeExternalFailure;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Throwable;

class BrevoTransactionalMailService
{
    public function __construct(
        private readonly EmailDomainGuard $domainGuard = new EmailDomainGuard,
    ) {}

    public function send(
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlView,
        string $textView,
        array $data = [],
        string $mailType = MailType::TRANSACTIONAL,
        ?int $expiresAt = null,
    ): MailSendResult {
        $verdict = $this->domainGuard->verdictFor($toEmail);

        if ($verdict->isBlocked()) {
            Log::info('mail.skipped_undeliverable_recipient', [
                'reason' => $verdict->reasonCode(),
                'to_hash' => $this->hashRecipient($toEmail),
            ]);

            return MailSendResult::Blocked;
        }

        if (app()->environment('testing') || PlaceholderEmail::isUndeliverable($toEmail)) {
            return MailSendResult::Sent;
        }

        $default = (string) config('mail.default');
        if ($this->isCaptureMailer($default)) {
            return $this->sendViaMailer($default, $toEmail, $toName, $subject, $htmlView, $textView, $data, $mailType, $expiresAt)
                ? MailSendResult::Sent
                : MailSendResult::Failed;
        }

        // Primary: own domain SMTP
        if ($this->canUseMailer('smtp')
            && $this->sendViaMailer('smtp', $toEmail, $toName, $subject, $htmlView, $textView, $data, $mailType, $expiresAt)) {
            return MailSendResult::Sent;
        }

        try {
            $html = View::make($htmlView, $data)->render();
            $text = trim(View::make($textView, $data)->render());
        } catch (Throwable $e) {
            Log::warning('transactional mail template render failed', [
                'error_type' => $e::class,
                'to_hash' => $this->hashRecipient($toEmail),
            ]);

            return MailSendResult::Failed;
        }

        return $this->sendViaBrevoApi($toEmail, $toName, $subject, $html, $text)
            ? MailSendResult::Sent
            : MailSendResult::Failed;
    }

    private function sendViaBrevoApi(
        string $toEmail,
        string $toName,
        string $subject,
        string $html,
        string $text
    ): bool {
        $apiKey = trim((string) config('edugames.brevo.api_key', ''));
        $apiUrl = trim((string) config('edugames.brevo.api_url'));
        $fromEmail = trim((string) config('edugames.brevo.smtp.from_address'));
        $fromName = trim((string) config('edugames.brevo.smtp.from_name'));

        if ($apiKey === '' || $apiUrl === '' || $fromEmail === '') {
            return false;
        }

        try {
            $response = Http::timeout(15)
                ->withOptions(['verify' => $this->shouldVerifyHttpTls()])
                ->acceptJson()
                ->withHeaders([
                    'api-key' => $apiKey,
                    'content-type' => 'application/json',
                ])
                ->post($apiUrl, [
                    'sender' => [
                        'name' => $fromName !== '' ? $fromName : config('app.name', 'EduGames.uz'),
                        'email' => $fromEmail,
                    ],
                    'to' => [[
                        'email' => $toEmail,
                        'name' => $toName !== '' ? $toName : $this->defaultRecipientName($toEmail),
                    ]],
                    'subject' => $subject,
                    'htmlContent' => $html,
                    'textContent' => $text,
                ]);
        } catch (Throwable $e) {
            Log::warning('brevo api mail send failed', [
                ...SafeExternalFailure::context($e),
                'to_hash' => $this->hashRecipient($toEmail),
            ]);

            return false;
        }

        if ($response->successful()) {
            return true;
        }

        Log::warning('brevo api mail send rejected', [
            'status' => $response->status(),
            'to_hash' => $this->hashRecipient($toEmail),
            'error_code' => $this->providerErrorCode($response),
        ]);

        return false;
    }

    private function sendViaMailer(
        string $mailer,
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlView,
        string $textView,
        array $data,
        string $mailType = MailType::TRANSACTIONAL,
        ?int $expiresAt = null,
    ): bool {
        try {
            Mail::mailer($mailer)->send(['html' => $htmlView, 'text' => $textView], $data, function ($message) use ($toEmail, $toName, $subject, $mailType, $expiresAt) {
                $message->to($toEmail, $toName !== '' ? $toName : $this->defaultRecipientName($toEmail))
                    ->subject($subject);

                MailType::stamp($message->getSymfonyMessage(), $mailType, $expiresAt);
            });
        } catch (Throwable $e) {
            Log::warning('smtp mail send failed', [
                'mailer' => $mailer,
                ...SafeExternalFailure::context($e),
                'to_hash' => $this->hashRecipient($toEmail),
            ]);

            return false;
        }

        return true;
    }

    private function defaultRecipientName(string $toEmail): string
    {
        $local = trim((string) strtok($toEmail, '@'));

        return $local !== '' ? $local : 'User';
    }

    /**
     * Redact a recipient address for logs (SHA-256), matching the project's
     * PII-hashing convention. Never log raw email addresses.
     */
    private function hashRecipient(string $toEmail): string
    {
        return hash('sha256', mb_strtolower(trim($toEmail)));
    }

    private function isCaptureMailer(string $mailer): bool
    {
        return in_array(config("mail.mailers.{$mailer}.transport"), ['array', 'log'], true);
    }

    private function canUseMailer(string $mailer): bool
    {
        $config = (array) config("mail.mailers.{$mailer}", []);
        if (($config['transport'] ?? null) !== 'smtp') {
            return false;
        }

        $host = trim((string) ($config['host'] ?? ''));
        $port = (int) ($config['port'] ?? 0);
        $username = trim((string) ($config['username'] ?? ''));
        $password = trim((string) ($config['password'] ?? ''));

        if ($host === '') {
            return false;
        }

        // Laravel defaults should not be treated as a real relay config.
        if ($host === '127.0.0.1' && $port === 2525 && $username === '' && $password === '') {
            return false;
        }

        return true;
    }

    private function shouldVerifyHttpTls(): bool
    {
        return (bool) config('edugames.mail.http_verify', true);
    }

    private function providerErrorCode(Response $response): ?string
    {
        $code = $response->json('code');

        if (! is_string($code) || preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $code) !== 1) {
            return null;
        }

        return $code;
    }
}
