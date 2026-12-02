<?php

use App\Jobs\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use App\Services\Notifications\TelegramBotApiClient;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.notifications.telegram.enabled', true);
    config()->set('edugames.notifications.telegram.bot_token', '123456:test-token');
    config()->set('edugames.notifications.telegram.bot_username', 'EduGamesTestBot');
    config()->set('edugames.notifications.telegram.webhook_secret', str_repeat('s', 32));
});

function telegramWebhookHeaders(): array
{
    return ['X-Telegram-Bot-Api-Secret-Token' => str_repeat('s', 32)];
}

function telegramWebhookPayload(int $updateId, string $text = '/stop'): array
{
    return [
        'update_id' => $updateId,
        'message' => [
            'chat' => ['id' => 77, 'type' => 'private'],
            'from' => ['id' => 77, 'username' => 'someone'],
            'text' => $text,
        ],
    ];
}

it('requires the Telegram webhook secret header', function (): void {
    $payload = ['update_id' => 1001];

    $this->postJson('/webhooks/telegram', $payload)->assertForbidden();

    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'wrong-secret')
        ->postJson('/webhooks/telegram', $payload)
        ->assertForbidden();
});

it('deduplicates Telegram update ids before queueing work', function (): void {
    Queue::fake();

    $payload = telegramWebhookPayload(1002);

    $this->withHeaders(telegramWebhookHeaders())->postJson('/webhooks/telegram', $payload)
        ->assertOk()
        ->assertJsonPath('accepted', true);

    $this->withHeaders(telegramWebhookHeaders())->postJson('/webhooks/telegram', $payload)
        ->assertOk()
        ->assertJsonPath('accepted', false);

    expect(TelegramUpdate::query()->where('update_id', '1002')->count())->toBe(1);
    Queue::assertPushed(ProcessTelegramUpdateJob::class, 1);
});

it('encrypts the Telegram update queue payload', function (): void {
    expect(new ProcessTelegramUpdateJob('1', []))->toBeInstanceOf(ShouldBeEncrypted::class);
});

it('stores only the minimal Telegram payload and encrypts it at rest', function (): void {
    Queue::fake();

    $payload = telegramWebhookPayload(1003, 'ABCD2345');
    $payload['message']['from']['first_name'] = 'Real Name';
    $payload['message']['from']['language_code'] = 'ru';
    $payload['message']['entities'] = [['type' => 'bot_command']];

    $this->withHeaders(telegramWebhookHeaders())->postJson('/webhooks/telegram', $payload)->assertOk();

    $stored = DB::table('telegram_updates')->where('update_id', '1003')->value('payload');
    $update = TelegramUpdate::query()->where('update_id', '1003')->sole();

    expect($stored)->not->toContain('ABCD2345')
        ->and($stored)->not->toContain('Real Name')
        ->and($update->payload)->toBe([
            'edited' => false,
            'message' => [
                'chat' => ['id' => '77', 'type' => 'private'],
                'from' => ['id' => '77', 'language_code' => 'ru'],
                'text' => 'ABCD2345',
            ],
        ]);
});

it('re-dispatches an accepted update when the first queue dispatch fails', function (): void {
    config()->set('queue.default', 'unconfigured-connection');

    $payload = telegramWebhookPayload(1004);

    $this->withHeaders(telegramWebhookHeaders())->postJson('/webhooks/telegram', $payload)
        ->assertOk()
        ->assertJsonPath('accepted', false);

    expect(TelegramUpdate::query()->where('update_id', '1004')->sole()->state)
        ->toBe(TelegramUpdate::STATE_RECEIVED);

    Queue::fake();

    $this->withHeaders(telegramWebhookHeaders())->postJson('/webhooks/telegram', $payload)
        ->assertOk()
        ->assertJsonPath('accepted', true);

    expect(TelegramUpdate::query()->where('update_id', '1004')->sole()->state)
        ->toBe(TelegramUpdate::STATE_QUEUED);

    Queue::assertPushed(ProcessTelegramUpdateJob::class, 1);
});

it('recovers an accepted update that was never queued through the scheduler', function (): void {
    config()->set('queue.default', 'unconfigured-connection');

    $this->withHeaders(telegramWebhookHeaders())
        ->postJson('/webhooks/telegram', telegramWebhookPayload(1005))
        ->assertOk();

    Queue::fake();

    $this->artisan('notifications:dispatch-pending-deliveries')->assertSuccessful();

    expect(TelegramUpdate::query()->where('update_id', '1005')->sole()->state)
        ->toBe(TelegramUpdate::STATE_QUEUED);

    Queue::assertPushed(ProcessTelegramUpdateJob::class, 1);
});

it('never re-dispatches an already processed Telegram update', function (): void {
    Queue::fake();

    $payload = telegramWebhookPayload(1006);

    $this->withHeaders(telegramWebhookHeaders())->postJson('/webhooks/telegram', $payload)->assertOk();

    TelegramUpdate::query()->where('update_id', '1006')->update([
        'state' => TelegramUpdate::STATE_PROCESSED,
        'processed_at' => now(),
    ]);

    $this->withHeaders(telegramWebhookHeaders())->postJson('/webhooks/telegram', $payload)
        ->assertOk()
        ->assertJsonPath('accepted', false);

    $this->artisan('notifications:dispatch-pending-deliveries')->assertSuccessful();

    Queue::assertPushed(ProcessTelegramUpdateJob::class, 1);
});

it('never leaks the Telegram bot token through client exceptions', function (): void {
    $token = '987654:super-secret-bot-token';
    config()->set('edugames.notifications.telegram.bot_token', $token);

    Http::fake(function () use ($token): void {
        throw new ConnectionException('cURL error 28: timeout for https://api.telegram.org/bot'.$token.'/sendMessage');
    });

    $thrown = null;

    try {
        app(TelegramBotApiClient::class)->sendMessage('7001', 'hello');
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($thrown->getPrevious())->toBeNull()
        ->and($thrown->getMessage())->not->toContain('super-secret-bot-token')
        ->and((string) $thrown)->not->toContain('super-secret-bot-token');
});
