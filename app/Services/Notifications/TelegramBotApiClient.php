<?php

namespace App\Services\Notifications;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class TelegramBotApiClient
{
    private ?int $lastStatus = null;

    /**
     * @param  array<string, mixed>|null  $replyMarkup
     */
    public function sendMessage(
        string $chatId,
        string $text,
        ?string $parseMode = null,
        ?array $replyMarkup = null,
    ): bool
    {
        $this->lastStatus = null;
        $token = trim((string) config('edugames.notifications.telegram.bot_token'));

        if ($token === '' || trim($chatId) === '' || trim($text) === '') {
            return false;
        }

        try {
            $payload = [
                'chat_id' => $chatId,
                'text' => $this->limitText($text),
                'disable_web_page_preview' => true,
            ];

            if ($parseMode !== null && trim($parseMode) !== '') {
                $payload['parse_mode'] = $parseMode;
            }

            if ($replyMarkup !== null && $replyMarkup !== []) {
                $payload['reply_markup'] = $replyMarkup;
            }

            $response = $this->request($token)->post('/sendMessage', $payload);
        } catch (Throwable $e) {
            // The bot token is part of the request URL, so the original exception
            // (and any chained `previous`) must never reach logs or failed_jobs.
            Log::warning('telegram.bot_api.request_failed', [
                'exception' => $e::class,
                'code' => (int) $e->getCode(),
            ]);

            throw new RuntimeException('telegram_bot_api_request_failed');
        }

        return $this->successful($response);
    }

    public function lastStatus(): ?int
    {
        return $this->lastStatus;
    }

    /**
     * Registers the webhook and the secret Telegram must echo back in the
     * X-Telegram-Bot-Api-Secret-Token header that TelegramWebhookController
     * verifies. `allowed_updates` is narrowed to what ProcessTelegramUpdateJob
     * actually handles so the bot never receives more than it needs.
     *
     * @return array{ok: bool, description: string|null}
     */
    public function setWebhook(string $url, string $secret, bool $dropPendingUpdates = false): array
    {
        return $this->call('/setWebhook', [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => ['message', 'edited_message'],
            'drop_pending_updates' => $dropPendingUpdates,
            'max_connections' => 40,
        ]);
    }

    /**
     * @param  array<int, array{command: string, description: string}>  $commands
     * @return array{ok: bool, description: string|null}
     */
    public function setMyCommands(array $commands, ?string $languageCode = null): array
    {
        $payload = ['commands' => array_values($commands)];

        if ($languageCode !== null && $languageCode !== '') {
            $payload['language_code'] = $languageCode;
        }

        return $this->call('/setMyCommands', $payload);
    }

    /**
     * @return array{ok: bool, description: string|null}
     */
    public function setMyDescription(string $description, ?string $languageCode = null): array
    {
        return $this->call('/setMyDescription', $this->describePayload('description', $description, $languageCode));
    }

    /**
     * @return array{ok: bool, description: string|null}
     */
    public function setMyShortDescription(string $shortDescription, ?string $languageCode = null): array
    {
        return $this->call('/setMyShortDescription', $this->describePayload('short_description', $shortDescription, $languageCode));
    }

    /**
     * @return array<string, string>
     */
    private function describePayload(string $field, string $value, ?string $languageCode): array
    {
        $payload = [$field => $value];

        if ($languageCode !== null && $languageCode !== '') {
            $payload['language_code'] = $languageCode;
        }

        return $payload;
    }

    /**
     * @return array{ok: bool, description: string|null}
     */
    public function deleteWebhook(bool $dropPendingUpdates = false): array
    {
        return $this->call('/deleteWebhook', ['drop_pending_updates' => $dropPendingUpdates]);
    }

    /**
     * @return array<string, mixed>
     */
    public function webhookInfo(): array
    {
        return $this->call('/getWebhookInfo')['result'] ?? [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function call(string $endpoint, array $payload = []): array
    {
        $this->lastStatus = null;
        $token = trim((string) config('edugames.notifications.telegram.bot_token'));

        if ($token === '') {
            return ['ok' => false, 'description' => 'telegram_bot_token_missing'];
        }

        try {
            $response = $this->request($token)->post($endpoint, $payload);
        } catch (Throwable $e) {
            // The token is embedded in the request URL, so nothing from the
            // original exception may surface here.
            Log::warning('telegram.bot_api.request_failed', [
                'endpoint' => $endpoint,
                'exception' => $e::class,
            ]);

            return ['ok' => false, 'description' => 'telegram_bot_api_request_failed'];
        }

        $this->lastStatus = $response->status();

        return [
            'ok' => $response->successful() && (bool) $response->json('ok', false),
            'description' => $response->json('description'),
            'result' => $response->json('result'),
        ];
    }

    private function request(string $token): \Illuminate\Http\Client\PendingRequest
    {
        $caBundle = trim((string) config('edugames.notifications.telegram.ca_bundle'));
        $verify = (bool) config('edugames.notifications.telegram.http_verify', true);

        return Http::baseUrl(rtrim((string) config('edugames.notifications.telegram.api_url'), '/').'/bot'.$token)
            ->timeout((int) config('edugames.notifications.telegram.timeout_seconds', 10))
            ->withOptions([
                'allow_redirects' => false,
                'verify' => $verify && $caBundle !== '' ? $caBundle : $verify,
            ])
            ->acceptJson();
    }

    private function successful(Response $response): bool
    {
        $this->lastStatus = $response->status();

        if ($response->successful() && (bool) $response->json('ok', true)) {
            return true;
        }

        Log::warning('telegram.bot_api.rejected', [
            'status' => $response->status(),
            'error_code' => $response->json('error_code'),
        ]);

        return false;
    }

    private function limitText(string $text): string
    {
        $text = trim($text);

        return mb_strlen($text) > 3900 ? mb_substr($text, 0, 3897).'...' : $text;
    }
}
