<?php

use App\Enums\MailSendResult;
use App\Models\User;
use App\Services\Auth\WelcomeMailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->app['env'] = 'staging';

    config([
        'mail.mailers.smtp' => [
            'transport' => 'smtp',
            'host' => '127.0.0.1',
            'port' => 9,
            'username' => 'relay',
            'password' => 'relay-secret',
            'timeout' => 1,
        ],
        'edugames.brevo.api_key' => 'brevo-test-key',
        'edugames.brevo.api_url' => 'https://api.brevo.test/v3/smtp/email',
        'edugames.brevo.smtp.from_address' => 'noreply@edugames.test',
    ]);

    Http::fake(['*' => Http::response(['messageId' => 'x'], 201)]);
});

afterEach(function (): void {
    $this->app['env'] = 'testing';
});

it('keeps transactional mail inside a non-delivering default mailer', function (string $mailer): void {
    config(['mail.default' => $mailer]);
    $user = User::factory()->create(['email' => 'teacher@example.com']);

    expect(app(WelcomeMailService::class)->send($user, 'uz'))->toBe(MailSendResult::Sent);

    Http::assertNothingSent();

    if ($mailer === 'array') {
        expect(Mail::mailer('array')->getSymfonyTransport()->messages())->toHaveCount(1);
    }
})->with(['array', 'log']);

it('still relays through the configured rails when the default mailer delivers', function (): void {
    config(['mail.default' => 'smtp']);
    $user = User::factory()->create(['email' => 'teacher@example.com']);

    expect(app(WelcomeMailService::class)->send($user, 'uz'))->toBe(MailSendResult::Sent);

    Http::assertSentCount(1);
});
