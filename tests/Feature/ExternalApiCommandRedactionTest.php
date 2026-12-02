<?php

use App\Console\Commands\SendTestEmailsCommand;
use App\Services\Geoip\GeoipDatabaseUpdater;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Console\OutputStyle;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * @return array{SendTestEmailsCommand, BufferedOutput}
 */
function externalApiTestMailCommand(): array
{
    $command = new SendTestEmailsCommand;
    $buffer = new BufferedOutput;
    $command->setOutput(new OutputStyle(new ArrayInput([]), $buffer));

    return [$command, $buffer];
}

it('continues GeoIP editions with stable failure output', function (): void {
    $transportSecret = 'https://download.test/private?license_key=fake-geoip-secret';
    $updater = Mockery::mock(GeoipDatabaseUpdater::class);
    $updater->shouldReceive('isConfigured')->once()->andReturnTrue();
    $updater->shouldReceive('editions')->once()->andReturn([
        'GeoLite2-City' => '/tmp/city.mmdb',
        'GeoLite2-Country' => '/tmp/country.mmdb',
    ]);
    $updater->shouldReceive('update')
        ->once()
        ->with('GeoLite2-City', false)
        ->andThrow(new RuntimeException($transportSecret, 53));
    $updater->shouldReceive('update')
        ->once()
        ->with('GeoLite2-Country', false)
        ->andReturn([
            'status' => 'updated',
            'bytes' => 1048576,
            'build_epoch' => 1_782_864_000,
        ]);
    app()->instance(GeoipDatabaseUpdater::class, $updater);

    $exitCode = Artisan::call('geoip:update');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('GeoLite2-City: RuntimeException (code 53)')
        ->and($output)->toContain('GeoLite2-Country: updated')
        ->and($output)->not->toContain($transportSecret);
});

it('prints stable PDF generation failure metadata', function (): void {
    $failureSecret = 'Bearer fake-pdf-render-secret';
    Pdf::shouldReceive('loadView')->once()->andThrow(new RuntimeException($failureSecret, 54));
    [$command, $output] = externalApiTestMailCommand();

    $method = new ReflectionMethod(SendTestEmailsCommand::class, 'sendReceipt');
    $method->invoke($command, 'private@example.test', 'Private Person', 'uz');

    expect($output->fetch())->toContain('RuntimeException (code 54)')
        ->not->toContain($failureSecret)
        ->not->toContain('private@example.test');
});

it('prints stable SMTP failure metadata before the Brevo fallback', function (): void {
    $transportSecret = 'Bearer fake-test-smtp-secret';
    Mail::shouldReceive('send')->once()->andThrow(new RuntimeException($transportSecret, 55));
    [$command, $output] = externalApiTestMailCommand();

    $method = new ReflectionMethod(SendTestEmailsCommand::class, 'sendViaSmtp');
    $sent = $method->invoke(
        $command,
        'private@example.test',
        'Private Person',
        'Private subject',
        'unused.html',
        'unused.text',
        [],
        '/tmp/not-read.pdf',
        'receipt.pdf',
    );

    expect($sent)->toBeFalse()
        ->and($output->fetch())->toContain('RuntimeException (code 55)')
        ->not->toContain($transportSecret)
        ->not->toContain('private@example.test')
        ->not->toContain('Private subject');
});

it('prints stable Brevo transport failure metadata', function (): void {
    $transportSecret = 'https://brevo.test/private?token=fake-test-brevo-secret';
    config([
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
    Http::fake(fn (): never => throw new ConnectionException($transportSecret, 56));
    [$command, $output] = externalApiTestMailCommand();

    $method = new ReflectionMethod(SendTestEmailsCommand::class, 'sendViaBrevoWithAttachment');
    $sent = $method->invoke(
        $command,
        'private@example.test',
        'Private Person',
        'Private subject',
        'unused.html',
        'unused.text',
        [],
        'fake pdf',
        'receipt.pdf',
    );

    expect($sent)->toBeFalse()
        ->and($output->fetch())->toContain('ConnectionException (code 56)')
        ->not->toContain($transportSecret)
        ->not->toContain('private@example.test')
        ->not->toContain('Private subject');
});

it('prints only the HTTP status when Brevo rejects the test mail', function (): void {
    $providerSecret = 'Bearer fake-test-brevo-response-secret';
    config([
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
        'https://api.brevo.test/*' => Http::response($providerSecret, 422),
    ]);
    [$command, $output] = externalApiTestMailCommand();

    $method = new ReflectionMethod(SendTestEmailsCommand::class, 'sendViaBrevoWithAttachment');
    $sent = $method->invoke(
        $command,
        'private@example.test',
        'Private Person',
        'Private subject',
        'unused.html',
        'unused.text',
        [],
        'fake pdf',
        'receipt.pdf',
    );

    expect($sent)->toBeFalse()
        ->and($output->fetch())->toContain('HTTP 422')
        ->not->toContain($providerSecret)
        ->not->toContain('private@example.test')
        ->not->toContain('Private subject');
});
