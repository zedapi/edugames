<?php

namespace App\Services\Search;

use App\Mail\Search\SearchRebuildFailedMail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SearchRebuildFailureNotifier
{
    public function notify(): void
    {
        Log::error('search.rebuild_failed');
        $recipient = trim((string) config('search.rebuild_alert_email'));
        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            Log::error('search.rebuild_alert_unconfigured');

            return;
        }

        try {
            Mail::to($recipient)->send(new SearchRebuildFailedMail);
        } catch (Throwable $exception) {
            Log::error('search.rebuild_alert_failed', ['exception' => $exception::class]);
        }
    }
}
