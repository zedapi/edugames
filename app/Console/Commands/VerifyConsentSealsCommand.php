<?php

namespace App\Console\Commands;

use App\Models\LegalDocumentVersion;
use App\Models\UserConsent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class VerifyConsentSealsCommand extends Command
{
    protected $signature = 'legal:verify-consents
        {--strict : Treat an unsealed row, or one naming an unpublished version, as a failure too}
        {--chunk=1000 : Consent rows read per pass}';

    protected $description = 'Read-only: report consent rows whose seal disagrees with the published archive, or that carry none.';

    public function handle(): int
    {
        $published = $this->publishedHashes();

        if ($published === []) {
            $this->error('The archive has published nothing, so no consent row can be verified; run legal:publish-version --apply.');

            return self::FAILURE;
        }

        $checked = 0;
        $sealed = 0;
        $unsealed = 0;
        $unpublished = 0;
        $mismatched = [];

        UserConsent::query()
            ->select(['id', 'document', 'version', 'content_hash'])
            ->orderBy('id')
            ->chunkById((int) $this->option('chunk'), function ($rows) use ($published, &$checked, &$sealed, &$unsealed, &$unpublished, &$mismatched): void {
                foreach ($rows as $row) {
                    $checked++;
                    $expected = $published[$row->document.'|'.$row->version] ?? null;
                    $actual = (string) ($row->content_hash ?? '');

                    if ($expected === null) {
                        $unpublished++;

                        continue;
                    }

                    if ($actual === '') {
                        $unsealed++;

                        continue;
                    }

                    if (! hash_equals($expected, $actual)) {
                        // Row ids only: the point is which evidence to re-examine, not who gave it.
                        $mismatched[] = (int) $row->id;

                        continue;
                    }

                    $sealed++;
                }
            });

        $this->line(sprintf(
            '%d row(s) checked: %d verify against the archive, %d carry no seal, %d name a version the archive has not published, %d disagree.',
            $checked,
            $sealed,
            $unsealed,
            $unpublished,
            count($mismatched),
        ));

        if ($mismatched !== []) {
            $this->error('Disagreeing consent row ids: '.implode(', ', array_slice($mismatched, 0, 50)).(count($mismatched) > 50 ? ' …' : ''));

            Log::error('legal.consent.seal_mismatch', [
                'rows' => count($mismatched),
                'first_ids' => array_slice($mismatched, 0, 20),
            ]);
        }

        // A disagreeing seal means the archive and the evidence cannot both be right, which is
        // the state this command exists to find. A row written before the seal existed, or one
        // naming a version the archive never published — the failure `seals()` exists to prevent,
        // and the only reader able to see it afterwards — is a known gap rather than a
        // contradiction, so each fails the run only when asked.
        if ($mismatched !== [] || ($this->option('strict') && ($unsealed > 0 || $unpublished > 0))) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, string>
     */
    private function publishedHashes(): array
    {
        return LegalDocumentVersion::query()
            ->withoutSnapshot()
            ->whereNotNull('published_at')
            ->get()
            ->mapWithKeys(fn (LegalDocumentVersion $version): array => [
                $version->document.'|'.$version->version => (string) $version->content_hash,
            ])
            ->all();
    }
}
