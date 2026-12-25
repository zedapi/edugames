<?php

use App\Support\UploadPolicy;

$allowZip = false;
$isProduction = env('APP_ENV', 'production') === 'production';
$scanEnabled = $isProduction || (bool) env('SUPPORT_ATTACHMENT_SCAN_ENABLED', false);
$requireCleanScan = $isProduction || (bool) env('SUPPORT_ATTACHMENT_SCAN_REQUIRE_CLEAN', false);

return [
    'attachments' => [
        // Admin-managed (Settings → Limits).
        'max_files' => 5,
        'max_size_kb' => UploadPolicy::configuredImageMaxKb(),
        'temporary_url_minutes' => 30,
        'extensions' => UploadPolicy::attachmentExtensions($allowZip),
        'mimetypes' => UploadPolicy::attachmentMimetypes($allowZip),
        'accept' => UploadPolicy::attachmentAccept($allowZip),
        'scan' => [
            // Production scanning is fail-closed and cannot be disabled by environment overrides.
            'enabled' => $scanEnabled,
            'require_clean_result' => $requireCleanScan,
            'binary' => env('SUPPORT_ATTACHMENT_SCAN_BINARY', 'clamscan'),
            'database' => env('SUPPORT_ATTACHMENT_SCAN_DATABASE'),
            'config_file' => env('SUPPORT_ATTACHMENT_SCAN_CONFIG'),
            'arguments' => ['--no-summary', '--infected', '--stdout'],
            'timeout' => 30,
        ],
    ],
    'messages' => [
        // Long threads render only the newest page; older pages are fetched on
        // demand through the cursor endpoint.
        'page_size' => 50,

        // `support_messages.message` is TEXT (65 535 bytes) and is stored encrypted,
        // which costs ~1.8x. At four bytes per character — an all-emoji worst case —
        // 8 000 characters land near 57 600 stored bytes, inside the column.
        'max_length' => 8000,
    ],
    'presence' => [
        'ttl_seconds' => 15,
        'typing_ttl_seconds' => 6,
    ],
];
