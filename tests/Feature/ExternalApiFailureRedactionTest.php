<?php

use App\Enums\MailSendResult;
use App\Models\Payment;
use App\Models\User;
use App\Services\Auth\GoogleProfileAvatarService;
use App\Services\Billing\PaymentReceiptMailService;
use App\Services\Billing\Providers\LemonSqueezyClient;
use App\Services\Mail\BrevoTransactionalMailService;
use App\Services\Media\CdnMediaClient;
use App\Services\Media\CdnMediaException;
use App\Services\Media\MediaUploadService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;

function captureExternalApiFailureLogs(Closure $action): string
{
    $logged = [];
    $log = Log::spy();
    $log->shouldReceive('debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency', 'log', 'write')
        ->andReturnUsing(function (mixed ...$arguments) use (&$logged): void {
            $logged[] = (string) json_encode($arguments, JSON_UNESCAPED_SLASHES);
        });
    $log->shouldReceive('channel')->andReturnSelf();

    $action();

    return implode("\n", $logged);
}

function configureExternalApiLemon(): void
{
    config([
        'edugames.payments.lemon_squeezy.api_key' => 'fake-lemon-api-key',
        'edugames.payments.lemon_squeezy.signing_secret' => 'fake-lemon-signing-secret',
        'edugames.payments.lemon_squeezy.store_id' => '1',
        'edugames.payments.lemon_squeezy.api_url' => 'https://api.lemonsqueezy.test/v1/',
    ]);
}

function lemonSqueezyErrorDocument(string $status, string $title, string $detail): array
{
    return [
        'jsonapi' => ['version' => '1.0'],
        'errors' => [[
            'detail' => $detail,
            'status' => $status,
            'title' => $title,
        ]],
    ];
}

it('keeps the Lemon error classification but not its detail text', function (): void {
    configureExternalApiLemon();
    $providerSecret = 'Bearer fake-lemon-response-secret private-buyer@example.test';

    Http::fake([
        'https://api.lemonsqueezy.test/v1/checkouts' => Http::response(
            lemonSqueezyErrorDocument('422', 'Unprocessable Entity', $providerSecret),
            422,
        ),
    ]);

    $result = null;
    $logged = captureExternalApiFailureLogs(function () use (&$result): void {
        $result = app(LemonSqueezyClient::class)->createCheckout([], 'variant-1');
    });

    expect($result)->toMatchArray(['ok' => false, 'error' => 'provider_response_unusable'])
        ->and($logged)->toContain('lemon_squeezy.checkout_failed')
        ->and($logged)->toContain('"http_status":422')
        ->and($logged)->toContain('"error_status":"422"')
        ->and($logged)->toContain('"error_title":"Unprocessable Entity"')
        ->and($logged)->not->toContain($providerSecret)
        ->and($logged)->not->toContain('private-buyer@example.test');
});

it('drops a Lemon error classification that is not a fixed token', function (): void {
    configureExternalApiLemon();
    $statusSecret = '422 token=fake-lemon-status-secret';
    $titleSecret = 'https://provider.example.test/?signature=fake-lemon-title-secret';

    Http::fake([
        'https://api.lemonsqueezy.test/v1/checkouts' => Http::response(
            lemonSqueezyErrorDocument($statusSecret, $titleSecret, 'detail'),
            422,
        ),
    ]);

    $logged = captureExternalApiFailureLogs(function (): void {
        app(LemonSqueezyClient::class)->createCheckout([], 'variant-1');
    });

    expect($logged)->toContain('lemon_squeezy.checkout_failed')
        ->and($logged)->toContain('"http_status":422')
        ->and($logged)->not->toContain('error_status')
        ->and($logged)->not->toContain('error_title')
        ->and($logged)->not->toContain('fake-lemon-status-secret')
        ->and($logged)->not->toContain('fake-lemon-title-secret');
});

it('does not retain Brevo transport text, recipient, or subject', function (): void {
    $originalEnvironment = app()->environment();
    app()['env'] = 'local';

    $transportSecret = 'Bearer fake-brevo-transport-secret';
    $recipient = 'private-recipient@example.test';
    $subject = 'Private reset code 123456';

    config([
        'mail.default' => 'unconfigured',
        'mail.mailers.smtp.host' => '',
        'edugames.brevo.api_key' => 'fake-brevo-api-key',
        'edugames.brevo.api_url' => 'https://api.brevo.test/v3/smtp/email',
        'edugames.brevo.smtp.from_address' => 'sender@example.test',
    ]);
    View::shouldReceive('make')->twice()->andReturn(new class
    {
        public function render(): string
        {
            return 'safe rendered mail';
        }
    });
    Http::fake(fn (): never => throw new ConnectionException($transportSecret));

    try {
        $sent = null;
        $logged = captureExternalApiFailureLogs(function () use (&$sent, $recipient, $subject): void {
            $sent = app(BrevoTransactionalMailService::class)->send(
                $recipient,
                'Private Person',
                $subject,
                'unused.html',
                'unused.text',
            );
        });
    } finally {
        app()['env'] = $originalEnvironment;
    }

    expect($sent)->toBe(MailSendResult::Failed)
        ->and($logged)->toContain('brevo api mail send failed')
        ->and($logged)->not->toContain($transportSecret)
        ->and($logged)->not->toContain($recipient)
        ->and($logged)->not->toContain($subject)
        ->and($logged)->toContain('ConnectionException')
        ->and($logged)->toContain(hash('sha256', $recipient));
});

it('does not retain Brevo rejection text, unsafe code, or mail subject', function (): void {
    $originalEnvironment = app()->environment();
    app()['env'] = 'local';

    $providerSecret = 'https://brevo.test/message?token=fake-brevo-response-secret';
    $codeSecret = 'token=fake-brevo-code-secret';
    $subject = 'Private security subject';

    config([
        'mail.default' => 'unconfigured',
        'mail.mailers.smtp.host' => '',
        'edugames.brevo.api_key' => 'fake-brevo-api-key',
        'edugames.brevo.api_url' => 'https://api.brevo.test/v3/smtp/email',
        'edugames.brevo.smtp.from_address' => 'sender@example.test',
    ]);
    View::shouldReceive('make')->twice()->andReturn(new class
    {
        public function render(): string
        {
            return 'safe rendered mail';
        }
    });
    Http::fake([
        'https://api.brevo.test/*' => Http::response(['code' => $codeSecret, 'message' => $providerSecret], 400),
    ]);

    try {
        $sent = null;
        $logged = captureExternalApiFailureLogs(function () use (&$sent, $subject): void {
            $sent = app(BrevoTransactionalMailService::class)->send(
                'private-recipient@example.test',
                'Private Person',
                $subject,
                'unused.html',
                'unused.text',
            );
        });
    } finally {
        app()['env'] = $originalEnvironment;
    }

    expect($sent)->toBe(MailSendResult::Failed)
        ->and($logged)->toContain('brevo api mail send rejected')
        ->and($logged)->toContain('"error_code":null')
        ->and($logged)->toContain('400')
        ->and($logged)->not->toContain($providerSecret)
        ->and($logged)->not->toContain($codeSecret)
        ->and($logged)->not->toContain($subject);
});

it('keeps the documented Brevo error code and HTTP status but not its message', function (): void {
    $originalEnvironment = app()->environment();
    app()['env'] = 'local';

    $providerSecret = 'Invalid email address private-recipient@example.test';

    config([
        'mail.default' => 'unconfigured',
        'mail.mailers.smtp.host' => '',
        'edugames.brevo.api_key' => 'fake-brevo-api-key',
        'edugames.brevo.api_url' => 'https://api.brevo.test/v3/smtp/email',
        'edugames.brevo.smtp.from_address' => 'sender@example.test',
    ]);
    View::shouldReceive('make')->twice()->andReturn(new class
    {
        public function render(): string
        {
            return 'safe rendered mail';
        }
    });
    Http::fake([
        'https://api.brevo.test/*' => Http::response(['code' => 'invalid_parameter', 'message' => $providerSecret], 400),
    ]);

    try {
        $logged = captureExternalApiFailureLogs(function (): void {
            app(BrevoTransactionalMailService::class)->send(
                'private-recipient@example.test',
                'Private Person',
                'Private subject',
                'unused.html',
                'unused.text',
            );
        });
    } finally {
        app()['env'] = $originalEnvironment;
    }

    expect($logged)->toContain('brevo api mail send rejected')
        ->and($logged)->toContain('"status":400')
        ->and($logged)->toContain('"error_code":"invalid_parameter"')
        ->and($logged)->not->toContain($providerSecret)
        ->and($logged)->not->toContain('private-recipient@example.test');
});

it('does not retain Brevo SMTP transport text, recipient, or subject', function (): void {
    $originalEnvironment = app()->environment();
    app()['env'] = 'local';

    $transportSecret = 'Bearer fake-brevo-smtp-secret';
    $recipient = 'private-smtp-recipient@example.test';
    $subject = 'Private SMTP subject';
    $mailer = Mockery::mock();
    $mailer->shouldReceive('send')->once()->andThrow(new RuntimeException($transportSecret, 55));

    config([
        'mail.default' => 'smtp',
        'mail.mailers.smtp' => [
            'transport' => 'smtp',
            'host' => 'smtp.example.test',
            'port' => 587,
            'username' => 'smtp-user',
            'password' => 'smtp-password',
        ],
        'edugames.brevo.api_key' => '',
    ]);
    Mail::shouldReceive('mailer')->with('smtp')->once()->andReturn($mailer);
    View::shouldReceive('make')->twice()->andReturn(new class
    {
        public function render(): string
        {
            return 'safe rendered mail';
        }
    });

    try {
        $sent = null;
        $logged = captureExternalApiFailureLogs(function () use (&$sent, $recipient, $subject): void {
            $sent = app(BrevoTransactionalMailService::class)->send(
                $recipient,
                'Private Person',
                $subject,
                'unused.html',
                'unused.text',
            );
        });
    } finally {
        app()['env'] = $originalEnvironment;
    }

    expect($sent)->toBe(MailSendResult::Failed)
        ->and($logged)->toContain('smtp mail send failed')
        ->and($logged)->toContain(RuntimeException::class)
        ->and($logged)->toContain('55')
        ->and($logged)->toContain(hash('sha256', $recipient))
        ->and($logged)->not->toContain($transportSecret)
        ->and($logged)->not->toContain($recipient)
        ->and($logged)->not->toContain($subject);
});

it('does not retain Google avatar transport text', function (): void {
    $transportSecret = 'https://lh3.googleusercontent.com/private?token=fake-google-secret';
    $user = new User;
    $user->forceFill(['id' => 912]);
    $user->setRelation('profile', null);

    Http::fake(fn (): never => throw new ConnectionException($transportSecret));

    $synced = null;
    $logged = captureExternalApiFailureLogs(function () use (&$synced, $user): void {
        $synced = app(GoogleProfileAvatarService::class)->sync($user, [
            'picture' => 'https://lh3.googleusercontent.com/a/avatar',
            'sub' => 'provider-user-1',
        ]);
    });

    expect($synced)->toBeFalse()
        ->and($logged)->toContain('google avatar sync failed')
        ->and($logged)->not->toContain($transportSecret)
        ->and($logged)->toContain('ConnectionException')
        ->and($logged)->toContain('912');
});

it('does not retain CDN transport text in logs or a wrapper exception', function (): void {
    $transportSecret = 'Bearer fake-cdn-service-secret';
    $previousSecret = 'https://cdn.test/private?signature=fake-cdn-wrapper-secret';
    $cdn = Mockery::mock(CdnMediaClient::class);
    $cdn->shouldReceive('enabled')->once()->andReturnTrue();
    $cdn->shouldReceive('uploadContents')->once()->andThrow(
        new ConnectionException($transportSecret, 28, new RuntimeException($previousSecret)),
    );
    $user = new User;
    $user->forceFill(['id' => 913]);

    $caught = null;
    $logged = captureExternalApiFailureLogs(function () use (&$caught, $cdn, $user): void {
        try {
            (new MediaUploadService($cdn))->storeBinary(
                $user,
                'binary',
                'image.webp',
                'image/webp',
                'content-set-cover',
                'public',
                fn () => throw new RuntimeException('local fallback must not run'),
            );
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }
    });

    expect($caught)->toBeInstanceOf(RuntimeException::class)
        ->and($caught?->getMessage())->toBe('cdn_media_upload_failed')
        ->and($caught?->getPrevious())->toBeNull()
        ->and($logged)->toContain('cdn media binary upload failed')
        ->and($logged)->not->toContain($transportSecret)
        ->and($logged)->not->toContain($previousSecret)
        ->and($logged)->toContain('ConnectionException');
});

it('keeps only a typed CDN status failure behind the upload wrapper', function (): void {
    $cdn = Mockery::mock(CdnMediaClient::class);
    $cdn->shouldReceive('enabled')->once()->andReturnTrue();
    $cdn->shouldReceive('uploadContents')->once()->andThrow(CdnMediaException::http(413));
    $user = new User;
    $user->forceFill(['id' => 919]);

    $caught = null;
    $logged = captureExternalApiFailureLogs(function () use (&$caught, $cdn, $user): void {
        try {
            (new MediaUploadService($cdn))->storeBinary(
                $user,
                'binary',
                'image.webp',
                'image/webp',
                'content-set-cover',
                'public',
                fn () => throw new RuntimeException('local fallback must not run'),
            );
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }
    });

    expect($caught?->getMessage())->toBe('cdn_media_upload_failed')
        ->and($caught?->getCode())->toBe(413)
        ->and($caught?->getPrevious())->toBeInstanceOf(CdnMediaException::class)
        ->and($caught?->getPrevious()?->getCode())->toBe(413)
        ->and($logged)->toContain('"code":413')
        ->and($logged)->toContain('"reason":"cdn_media_http_413"');
});

it('does not retain uploaded-file CDN transport text in logs or a wrapper exception', function (): void {
    $transportSecret = 'Bearer fake-cdn-upload-secret';
    $previousSecret = 'https://cdn.test/private?signature=fake-cdn-upload-wrapper-secret';
    $cdn = Mockery::mock(CdnMediaClient::class);
    $cdn->shouldReceive('enabled')->once()->andReturnTrue();
    $cdn->shouldReceive('uploadFile')->once()->andThrow(
        new ConnectionException($transportSecret, 29, new RuntimeException($previousSecret)),
    );
    $user = new User;
    $user->forceFill(['id' => 918]);
    $file = UploadedFile::fake()->create('private.webp', 10, 'image/webp');

    $caught = null;
    $logged = captureExternalApiFailureLogs(function () use (&$caught, $cdn, $file, $user): void {
        try {
            (new MediaUploadService($cdn))->storeUploadedFile(
                $user,
                $file,
                'content-set-cover',
                'public',
                fn () => throw new RuntimeException('local fallback must not run'),
            );
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }
    });

    expect($caught)->toBeInstanceOf(RuntimeException::class)
        ->and($caught?->getMessage())->toBe('cdn_media_upload_failed')
        ->and($caught?->getPrevious())->toBeNull()
        ->and($logged)->toContain('cdn media upload failed')
        ->and($logged)->not->toContain($transportSecret)
        ->and($logged)->not->toContain($previousSecret)
        ->and($logged)->toContain('ConnectionException');
});

it('does not retain SMTP failure text in payment receipt logs', function (): void {
    $transportSecret = 'Bearer fake-payment-smtp-secret';
    $payment = new Payment;
    $payment->forceFill(['id' => 914]);
    $user = new User;
    $user->forceFill(['id' => 915, 'email' => 'private-payer@example.test']);
    Mail::shouldReceive('send')->once()->andThrow(new RuntimeException($transportSecret, 41));

    $sent = null;
    $logged = captureExternalApiFailureLogs(function () use (&$sent, $payment, $user): void {
        $method = new ReflectionMethod(PaymentReceiptMailService::class, 'sendViaSmtp');
        $sent = $method->invoke(app(PaymentReceiptMailService::class), $payment, $user, '/tmp/not-read.pdf', ['subject' => 'Private receipt subject']);
    });

    expect($sent)->toBeFalse()
        ->and($logged)->toContain('payment receipt mail send failed')
        ->and($logged)->toContain(RuntimeException::class)
        ->and($logged)->toContain('914')
        ->and($logged)->toContain('915')
        ->and($logged)->not->toContain($transportSecret)
        ->and($logged)->not->toContain('private-payer@example.test');
});

it('does not retain Brevo fallback transport text in payment receipt logs', function (): void {
    $transportSecret = 'https://brevo.test/private?token=fake-payment-brevo-secret';
    $payment = new Payment;
    $payment->forceFill(['id' => 916]);
    $user = new User;
    $user->forceFill(['id' => 917, 'email' => 'private-fallback-payer@example.test']);
    $receiptPath = tempnam(sys_get_temp_dir(), 'receipt-');
    file_put_contents($receiptPath, 'fake pdf');

    config([
        'edugames.brevo.api_key' => 'fake-brevo-api-key',
        'edugames.brevo.api_url' => 'https://api.brevo.test/v3/smtp/email',
        'edugames.brevo.smtp.from_address' => 'sender@example.test',
    ]);
    View::shouldReceive('make')->twice()->andReturn(new class
    {
        public function render(): string
        {
            return 'safe rendered receipt';
        }
    });
    Http::fake(fn (): never => throw new ConnectionException($transportSecret, 56));

    try {
        $sent = null;
        $logged = captureExternalApiFailureLogs(function () use (&$sent, $payment, $user, $receiptPath): void {
            $method = new ReflectionMethod(PaymentReceiptMailService::class, 'sendViaBrevoApi');
            $sent = $method->invoke(app(PaymentReceiptMailService::class), $payment, $user, $receiptPath, ['subject' => 'Private receipt subject']);
        });
    } finally {
        unlink($receiptPath);
    }

    expect($sent)->toBeFalse()
        ->and($logged)->toContain('payment receipt brevo fallback failed')
        ->and($logged)->toContain('ConnectionException')
        ->and($logged)->toContain('56')
        ->and($logged)->toContain('916')
        ->and($logged)->toContain('917')
        ->and($logged)->not->toContain($transportSecret)
        ->and($logged)->not->toContain('private-fallback-payer@example.test');
});
