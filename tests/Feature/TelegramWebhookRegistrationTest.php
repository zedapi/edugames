<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.notifications.telegram.enabled', true);
    config()->set('edugames.notifications.telegram.bot_token', '123456:test-token');
    config()->set('edugames.notifications.telegram.bot_username', '@EduGamesTestBot');
    config()->set('edugames.notifications.telegram.webhook_secret', str_repeat('s', 40));
    config()->set('app.public_url', 'https://edugames.example.test');
});

it('registers the webhook with the configured secret and only the handled update types', function (): void {
    Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200)]);

    $this->artisan('telegram:webhook set')->assertSuccessful();

    Http::assertSent(function ($request): bool {
        $data = $request->data();

        return str_contains($request->url(), '/setWebhook')
            && $data['url'] === 'https://edugames.example.test/webhooks/telegram'
            && $data['secret_token'] === str_repeat('s', 40)
            && $data['allowed_updates'] === ['message', 'edited_message'];
    });
});

it('refuses to register a webhook Telegram could never reach', function (): void {
    Http::fake();

    config()->set('app.public_url', null);
    config()->set('app.url', 'http://127.0.0.1:8000');

    $this->artisan('telegram:webhook set')->assertFailed();

    $this->artisan('telegram:webhook', ['action' => 'set', '--url' => 'http://example.test/webhooks/telegram'])
        ->assertFailed();

    $this->artisan('telegram:webhook', ['action' => 'set', '--url' => 'https://localhost/webhooks/telegram'])
        ->assertFailed();

    Http::assertNothingSent();
});

it('reports an unregistered webhook instead of reporting success', function (): void {
    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['url' => '', 'pending_update_count' => 3]], 200),
    ]);

    $this->artisan('telegram:webhook info')
        ->expectsOutputToContain('No webhook registered')
        ->assertSuccessful();
});

it('fails clearly when Telegram is not configured', function (): void {
    Http::fake();
    config()->set('edugames.notifications.telegram.webhook_secret', '');

    $this->artisan('telegram:webhook set')->assertFailed();

    Http::assertNothingSent();
});

it('surfaces a Telegram rejection as a command failure', function (): void {
    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Request: bad webhook'], 400),
    ]);

    $this->artisan('telegram:webhook set')->assertFailed();
});

it('never puts the bot token in the webhook command output', function (): void {
    config()->set('edugames.notifications.telegram.bot_token', '987654:super-secret-bot-token');
    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Unauthorized'], 401),
    ]);

    $this->artisan('telegram:webhook set')
        ->doesntExpectOutputToContain('super-secret-bot-token')
        ->assertFailed();
});
