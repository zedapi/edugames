<?php

namespace App\Console\Commands;

use App\Services\Notifications\TelegramBotApiClient;
use App\Services\Notifications\TelegramLinkService;
use App\Support\Localization;
use Illuminate\Console\Command;

class TelegramPublishProfileCommand extends Command
{
    protected $signature = 'telegram:publish-profile';

    protected $description = 'Publish the bot command list, description and short description to Telegram in every enabled locale.';

    public function handle(TelegramLinkService $links, TelegramBotApiClient $client): int
    {
        if (! $links->isConfigured()) {
            $this->error('Telegram is not configured. Set the bot token, username, webhook secret and enable it in Admin -> Settings.');

            return self::FAILURE;
        }

        $default = Localization::defaultLocale();
        $failed = 0;

        foreach ([null, ...Localization::enabledLocales()] as $languageCode) {
            $locale = $languageCode ?? $default;
            $rows = [];

            foreach ($this->publish($client, $locale, $languageCode) as $call => $result) {
                $ok = $result['ok'];
                $failed += $ok ? 0 : 1;
                $rows[] = [$languageCode ?? '(default)', $call, $ok ? 'ok' : (string) ($result['description'] ?? 'failed')];
            }

            $this->table(['language_code', 'call', 'result'], $rows);
        }

        if ($failed > 0) {
            $this->error($failed.' Telegram call(s) failed. The bot profile is only partly published.');

            return self::FAILURE;
        }

        $this->info('Bot commands and descriptions published for: (default), '.implode(', ', Localization::enabledLocales()).'.');

        return self::SUCCESS;
    }

    /**
     * @return array<string, array{ok: bool, description: string|null}>
     */
    private function publish(TelegramBotApiClient $client, string $locale, ?string $languageCode): array
    {
        return [
            'setMyCommands' => $client->setMyCommands($this->commands($locale), $languageCode),
            'setMyDescription' => $client->setMyDescription(__('telegram.profile.description', [], $locale), $languageCode),
            'setMyShortDescription' => $client->setMyShortDescription(__('telegram.profile.short_description', [], $locale), $languageCode),
        ];
    }

    /**
     * @return array<int, array{command: string, description: string}>
     */
    private function commands(string $locale): array
    {
        return array_map(
            static fn (string $command): array => [
                'command' => $command,
                'description' => __('telegram.commands.'.$command, [], $locale),
            ],
            ['start', 'help', 'status', 'stop'],
        );
    }
}
