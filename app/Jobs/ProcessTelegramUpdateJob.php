<?php

namespace App\Jobs;

use App\Models\TelegramConnection;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Notifications\TelegramBotApiClient;
use App\Services\Notifications\TelegramLinkService;
use App\Support\Localization;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessTelegramUpdateJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        private readonly string $updateId,
        private readonly array $payload,
    ) {}

    public function handle(TelegramLinkService $links, TelegramBotApiClient $client): void
    {
        $update = TelegramUpdate::query()->where('update_id', $this->updateId)->first();

        if (! $update instanceof TelegramUpdate || $update->state === TelegramUpdate::STATE_PROCESSED) {
            return;
        }

        $message = $this->payload['message'] ?? $this->payload['edited_message'] ?? null;

        if (! is_array($message)) {
            $this->mark('ignored');

            return;
        }

        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $chatType = trim((string) ($chat['type'] ?? ''));
        $chatId = trim((string) ($chat['id'] ?? ''));
        $fromId = trim((string) ($from['id'] ?? ''));
        $text = trim((string) ($message['text'] ?? ''));

        if ($chatType !== 'private' || $chatId === '' || $fromId === '' || $chatId !== $fromId) {
            $this->mark('private_chat_required');

            return;
        }

        $connection = $links->activeConnectionForIdentity($fromId, $chatId);
        $locale = $this->resolveLocale($connection, (string) ($from['language_code'] ?? ''));

        [$command, $argument] = $this->parseCommand($text);

        if ($command === 'start') {
            if ($argument === null) {
                $client->sendMessage($chatId, $this->intro('telegram.bot.welcome', $connection, $locale));
                $this->mark('welcome');

                return;
            }

            $result = $links->consumeStartPayload($argument, $fromId, $chatId, $chatType);
            $client->sendMessage($chatId, $this->line(
                $links->resultMessageKey($result),
                $this->localeAfter($links, $result, $fromId, $chatId, $locale),
            ));
            $this->mark($result);

            return;
        }

        if ($command === 'help') {
            $client->sendMessage($chatId, $this->intro('telegram.bot.help', $connection, $locale));
            $this->mark('help');

            return;
        }

        if ($command === 'status') {
            $client->sendMessage($chatId, $this->statusText($connection, $locale));
            $this->mark('status');

            return;
        }

        if ($command === 'stop') {
            $this->handleStop($links, $client, $connection, $fromId, $chatId, $locale);

            return;
        }

        $result = $links->consumeManualCode($text, $fromId, $chatId, $chatType);
        $client->sendMessage($chatId, $this->line(
            $links->resultMessageKey($result),
            $this->localeAfter($links, $result, $fromId, $chatId, $locale),
        ));
        $this->mark($result);
    }

    private function handleStop(
        TelegramLinkService $links,
        TelegramBotApiClient $client,
        ?TelegramConnection $connection,
        string $fromId,
        string $chatId,
        string $locale,
    ): void {
        if (! $this->isUsable($connection)) {
            $client->sendMessage($chatId, $this->line('telegram.bot.status_unlinked', $locale));
            $this->mark('stop_not_linked');

            return;
        }

        // Only a second, unedited message revokes. The armed question lives on the
        // binding itself, so a re-link cannot inherit it and nothing outside this
        // row can arm it.
        $armedBy = trim((string) ($connection->stop_confirm_update_id ?? ''));

        if (! $this->isConfirmedStop($connection) || ! $links->revokeConfirmedStop($connection, $armedBy)) {
            $this->armStopConfirmation($links, $client, $connection, $chatId, $locale);

            return;
        }

        $client->sendMessage($chatId, $this->line('telegram.bot.unlinked', $locale));
        $this->mark('unlinked');
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function parseCommand(string $text): array
    {
        if (preg_match('/^\/start(?:@[A-Za-z0-9_]{1,32})?(?:\s+([A-Za-z0-9_-]{1,64}))?$/i', $text, $matches) === 1) {
            return ['start', $matches[1] ?? null];
        }

        if (preg_match('/^\/(help|status|stop)(?:@[A-Za-z0-9_]{1,32})?\b/i', $text, $matches) === 1) {
            return [strtolower($matches[1]), null];
        }

        return [null, null];
    }

    private function isConfirmedStop(TelegramConnection $connection): bool
    {
        $armedBy = trim((string) ($connection->stop_confirm_update_id ?? ''));
        $expiresAt = $connection->stop_confirm_expires_at;

        if ($armedBy === '' || $expiresAt === null || $expiresAt->isPast() || $this->isEdited()) {
            return false;
        }

        return $armedBy !== $this->updateId;
    }

    private function armStopConfirmation(
        TelegramLinkService $links,
        TelegramBotApiClient $client,
        TelegramConnection $connection,
        string $chatId,
        string $locale,
    ): void {
        $asked = $client->sendMessage($chatId, __('telegram.bot.stop_confirm', [
            'minutes' => (int) ceil($this->stopConfirmSeconds() / 60),
        ], $locale));

        if ($asked) {
            $links->armStopConfirmation($connection, $this->updateId, $this->stopConfirmSeconds());
        }

        $this->mark('stop_confirm_requested');
    }

    /**
     * A successful link creates the connection this reply should speak for, and
     * the locale resolved before the link knows nothing about it.
     */
    private function localeAfter(
        TelegramLinkService $links,
        string $result,
        string $fromId,
        string $chatId,
        string $locale,
    ): string {
        if ($result !== TelegramLinkService::RESULT_LINKED) {
            return $locale;
        }

        $linked = $links->activeConnectionForIdentity($fromId, $chatId);
        $stored = Localization::normalize($linked?->locale);

        return Localization::isEnabled($stored) ? (string) $stored : $locale;
    }

    private function isUsable(?TelegramConnection $connection): bool
    {
        return $connection instanceof TelegramConnection && $connection->disabled_at === null;
    }

    private function isEdited(): bool
    {
        return (bool) ($this->payload['edited'] ?? false);
    }

    private function stopConfirmSeconds(): int
    {
        return max(60, (int) config('edugames.notifications.telegram.stop_confirm_ttl_seconds', 300));
    }

    /**
     * Greeting, then where this chat actually stands, then the command list
     * built from the same strings the published menu uses.
     */
    private function intro(string $key, ?TelegramConnection $connection, string $locale): string
    {
        return implode("\n\n", [
            $this->line($key, $locale),
            $this->statusText($connection, $locale),
            $this->commandList($locale),
        ]);
    }

    private function commandList(string $locale): string
    {
        return implode("\n", array_map(
            static fn (string $command): string => '/'.$command.' — '.__('telegram.commands.'.$command, [], $locale),
            ['start', 'help', 'status', 'stop'],
        ));
    }

    private function statusText(?TelegramConnection $connection, string $locale): string
    {
        if (! $this->isUsable($connection)) {
            return $this->line('telegram.bot.status_unlinked', $locale);
        }

        $user = $connection->user;
        $account = $user instanceof User ? trim((string) $user->name) : '';

        return __('telegram.bot.status_linked', [
            'account' => $account !== '' ? $account : __('telegram.bot.status_account_fallback', [], $locale),
        ], $locale);
    }

    private function line(string $key, string $locale): string
    {
        return __($key, [], $locale);
    }

    private function resolveLocale(?TelegramConnection $connection, string $languageCode): string
    {
        $stored = Localization::normalize($connection?->locale);

        if (Localization::isEnabled($stored)) {
            return (string) $stored;
        }

        $reported = Localization::normalize($languageCode);

        if (Localization::isEnabled($reported)) {
            return (string) $reported;
        }

        return Localization::defaultLocale();
    }

    private function mark(string $resultCode): void
    {
        TelegramUpdate::query()
            ->where('update_id', $this->updateId)
            ->where('state', '!=', TelegramUpdate::STATE_PROCESSED)
            ->update([
                'state' => TelegramUpdate::STATE_PROCESSED,
                'result_code' => mb_substr($resultCode, 0, 80),
                'payload' => null,
                'processed_at' => now(),
                'updated_at' => now(),
            ]);
    }
}
