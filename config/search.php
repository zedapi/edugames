<?php

return [
    'blob_reads_enabled' => (bool) env('SEARCH_BLOB_READS_ENABLED', false),
    'blob_only' => (bool) env('SEARCH_BLOB_ONLY', false),
    'scheduled_rebuild_enabled' => (bool) env('SEARCH_SCHEDULED_REBUILD_ENABLED', false),
    'rebuild_alert_email' => env('SEARCH_REBUILD_ALERT_EMAIL'),
];
