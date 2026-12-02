<?php

namespace App\Console\Commands;

use App\Services\Legal\ConsentService;
use App\Support\LegalDocuments;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ScrubConsentIdentifiersCommand extends Command
{
    protected $signature = 'legal:scrub-consent-identifiers';

    protected $description = 'Clear the IP and User-Agent recorded with legal consents past the published retention window; the acceptance record itself is kept.';

    public function handle(ConsentService $consents): int
    {
        $days = LegalDocuments::identifierRetentionDays();
        $scrubbed = $consents->scrubStaleIdentifiers();

        $this->info("legal.consent.identifiers_scrubbed retention_days={$days} rows={$scrubbed}");

        if ($scrubbed > 0) {
            Log::info('legal.consent.identifiers_scrubbed', [
                'retention_days' => $days,
                'rows' => $scrubbed,
            ]);
        }

        return self::SUCCESS;
    }
}
