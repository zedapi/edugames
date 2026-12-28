<?php

use Illuminate\Support\Facades\File;

function externalApiPhpSource(string $relativePath): string
{
    return (string) file_get_contents(base_path($relativePath));
}

function externalApiHttpFiles(): array
{
    $files = [];

    foreach (File::allFiles(app_path()) as $file) {
        $contents = (string) file_get_contents($file->getPathname());

        if (preg_match('/\bHttp::|\bPendingRequest\b|\bGuzzleHttp\\\\/', $contents) !== 1) {
            continue;
        }

        $files[] = str_replace('\\', '/', $file->getRelativePathname());
    }

    sort($files);

    return array_map(fn (string $path): string => 'app/'.$path, $files);
}

it('keeps an explicit inventory of application HTTP clients', function (): void {
    expect(externalApiHttpFiles())->toBe([
        'app/Console/Commands/AppStartCommand.php',
        'app/Console/Commands/SeedPlatformBlogPosts.php',
        'app/Console/Commands/SendTestEmailsCommand.php',
        'app/Http/Controllers/Auth/GoogleAuthController.php',
        'app/Jobs/DeleteSpeechRecording.php',
        'app/Services/Admin/AdminTranslationAutofillService.php',
        'app/Services/Auth/GoogleProfileAvatarService.php',
        'app/Services/Billing/PaymentReceiptMailService.php',
        'app/Services/Billing/Providers/ClickCardTokenGateway.php',
        'app/Services/Billing/Providers/LemonSqueezyClient.php',
        'app/Services/Billing/Refunds/ClickRefundGateway.php',
        'app/Services/Billing/Refunds/PaynetRefundGateway.php',
        'app/Services/Geoip/GeoipDatabaseUpdater.php',
        'app/Services/Library/LibraryBookImporter.php',
        'app/Services/Library/LibraryCoverThumbnailService.php',
        'app/Services/Live/LiveGameClient.php',
        'app/Services/Live/LiveSignedCall.php',
        'app/Services/Live/LiveSupervisorClient.php',
        'app/Services/Mail/BrevoTransactionalMailService.php',
        'app/Services/Materials/OpenAiResponseService.php',
        'app/Services/Media/CdnMediaClient.php',
        'app/Services/Notifications/BrowserWebPush.php',
        'app/Services/Notifications/TelegramBotApiClient.php',
        'app/Services/Presentation/DeckProviderClient.php',
        'app/Services/Security/RecaptchaVerifier.php',
        'app/Services/Speech/SpeechTokenService.php',
        'app/Services/Support/Ai/AiSupportProviderClient.php',
        'app/Services/VideoLesson/YouTubeOEmbedService.php',
    ]);
});

it('rejects raw external failure text outside narrow business-data reads', function (): void {
    $httpFiles = externalApiHttpFiles();
    $adjacentFailureFiles = [
        'app/Console/Commands/PushMediaToCdnCommand.php',
        'app/Console/Commands/UpdateGeoipDatabasesCommand.php',
        'app/Http/Controllers/CdnMediaWebhookController.php',
        'app/Http/Controllers/ContactController.php',
        'app/Http/Controllers/EmailEventWebhookController.php',
        'app/Http/Controllers/GameMediaController.php',
        'app/Http/Controllers/TelegramWebhookController.php',
        'app/Jobs/ImportGoogleProfileAvatar.php',
        'app/Jobs/SendContactMessageAlertJob.php',
        'app/Jobs/SendLiveBroadcastAlertJob.php',
        'app/Services/Library/LibraryBookDirectoryImporter.php',
        'app/Services/Library/LibraryCoverAttacher.php',
        'app/Services/Media/MediaUploadService.php',
    ];
    $scopedFiles = array_values(array_unique([...$httpFiles, ...$adjacentFailureFiles]));

    $rawExceptionOutputAllowlist = [
        'app/Console/Commands/AppStartCommand.php' => 'local start-up preflight diagnostics',
    ];

    $bodyReadAllowlist = [
        'app/Services/Auth/GoogleProfileAvatarService.php' => ['$binary = $response->body();'],
        'app/Services/Geoip/GeoipDatabaseUpdater.php' => ['$expected = strtolower((string) strtok(trim($response->body()'],
        'app/Services/Library/LibraryBookImporter.php' => ['$binary = $response->body();'],
        'app/Services/Live/LiveSignedCall.php' => ['hash(\'sha256\', $reply->body())'],
        'app/Services/Live/LiveSupervisorClient.php' => ['$binary = $reply->body();'],
        'app/Console/Commands/SeedPlatformBlogPosts.php' => ['$binary = $response->body();'],
    ];

    foreach ($scopedFiles as $relativePath) {
        $contents = externalApiPhpSource($relativePath);

        if (! array_key_exists($relativePath, $rawExceptionOutputAllowlist)) {
            expect($contents, $relativePath.' must not retain raw exception text')
                ->not->toContain('->getMessage()');
        }

        expect($contents, $relativePath.' must not report external exceptions verbatim')
            ->not->toMatch('/\breport\(\s*\$[A-Za-z_][A-Za-z0-9_]*\s*\)/');
        expect($contents, $relativePath.' must not consume provider message/detail as failure text')
            ->not->toMatch('/->json\(\s*[\'\"](?:message|detail)[\'\"]\s*\)|errors\.0\.detail/');

        preg_match_all('/^.*->body\(\).*$/m', $contents, $bodyLines);
        foreach ($bodyLines[0] as $bodyLine) {
            $allowedFragments = $bodyReadAllowlist[$relativePath] ?? [];
            $allowed = collect($allowedFragments)
                ->contains(fn (string $fragment): bool => str_contains($bodyLine, $fragment));

            expect($allowed, $relativePath.' has an unapproved provider-body read: '.trim($bodyLine))->toBeTrue();
        }
    }

    foreach ($bodyReadAllowlist as $relativePath => $fragments) {
        $contents = externalApiPhpSource($relativePath);
        foreach ($fragments as $fragment) {
            expect(substr_count($contents, $fragment), $relativePath.' business-data exception drifted')->toBe(1);
        }
    }
});
