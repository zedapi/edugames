<?php

namespace App\Console\Commands;

use App\Services\Notifications\TelegramBotApiClient;
use App\Services\Notifications\TelegramLinkService;
use Illuminate\Console\Command;

class TelegramWebhookCommand extends Command
{
    protected $signature = 'telegram:webhook
        {action=info : info, set or delete}
        {--url= : Public HTTPS webhook URL; defaults to PUBLIC_APP_URL (or APP_URL) + the webhook route}
        {--drop-pending : Discard updates Telegram queued while no webhook was registered}';

    protected $description = 'Inspect, register or remove the Telegram bot webhook.';

    public function handle(TelegramLinkService $links, TelegramBotApiClient $client): int
    {
        if (! $links->isConfigured()) {
            $this->error('Telegram is not configured. Set the bot token, username, webhook secret and enable it in Admin -> Settings.');

            return self::FAILURE;
        }

        return match ((string) $this->argument('action')) {
            'info' => $this->showInfo($client),
            'set' => $this->setWebhook($client),
            'delete' => $this->deleteWebhook($client),
            default => $this->invalidAction(),
        };
    }

    private function showInfo(TelegramBotApiClient $client): int
    {
        $info = $client->webhookInfo();

        if ($info === []) {
            $this->error('Could not read the webhook status from Telegram.');

            return self::FAILURE;
        }

        $url = trim((string) ($info['url'] ?? ''));

        $this->table(['Field', 'Value'], [
            ['url', $url === '' ? '(not registered)' : $url],
            ['pending_update_count', (string) ($info['pending_update_count'] ?? 0)],
            ['max_connections', (string) ($info['max_connections'] ?? '-')],
            ['allowed_updates', implode(', ', (array) ($info['allowed_updates'] ?? [])) ?: '(all)'],
            ['last_error_message', (string) ($info['last_error_message'] ?? '-')],
            ['last_error_date', isset($info['last_error_date']) ? date('c', (int) $info['last_error_date']) : '-'],
        ]);

        if ($url === '') {
            $this->warn('No webhook registered: Telegram has nowhere to deliver /start, so the bot will never reply.');
            $this->line('Run: php artisan telegram:webhook set');
        }

        return self::SUCCESS;
    }

    private function setWebhook(TelegramBotApiClient $client): int
    {
        $url = $this->resolveUrl();

        if ($url === null) {
            return self::FAILURE;
        }

        $secret = trim((string) config('edugames.notifications.telegram.webhook_secret'));
        $result = $client->setWebhook($url, $secret, (bool) $this->option('drop-pending'));

        if (! ($result['ok'] ?? false)) {
            $this->error('Telegram rejected the webhook: '.((string) ($result['description'] ?? 'unknown error')));

            return self::FAILURE;
        }

        $this->info('Webhook registered: '.$url);

        return self::SUCCESS;
    }

    private function deleteWebhook(TelegramBotApiClient $client): int
    {
        $result = $client->deleteWebhook((bool) $this->option('drop-pending'));

        if (! ($result['ok'] ?? false)) {
            $this->error('Telegram rejected the request: '.((string) ($result['description'] ?? 'unknown error')));

            return self::FAILURE;
        }

        $this->info('Webhook removed.');

        return self::SUCCESS;
    }

    /**
     * Telegram only delivers to a public HTTPS endpoint, so a localhost or plain
     * HTTP base URL is rejected here rather than silently registering a target
     * Telegram can never reach.
     */
    private function resolveUrl(): ?string
    {
        $explicit = trim((string) $this->option('url'));
        $base = $explicit !== ''
            ? $explicit
            : rtrim((string) (config('app.public_url') ?: config('app.url')), '/').'/webhooks/telegram';

        // parse_url keeps the brackets on an IPv6 literal, so [::1] would slip past
        // a bare '::1' comparison.
        $host = trim((string) (parse_url($base, PHP_URL_HOST) ?: ''), '[]');

        if (! str_starts_with(strtolower($base), 'https://') || $host === '') {
            $this->error('The webhook URL must be an absolute HTTPS URL. Got: '.$base);

            return null;
        }

        if (in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true)) {
            $this->error('Telegram cannot reach '.$host.'. Deploy first, or expose the app through an HTTPS tunnel and pass --url=.');

            return null;
        }

        return $base;
    }

    private function invalidAction(): int
    {
        $this->error('Unknown action. Use: info, set or delete.');

        return self::FAILURE;
    }
}
