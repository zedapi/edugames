<?php

namespace App\Console\Commands;

use App\Models\LegalDocumentVersion;
use App\Services\Legal\LegalDocumentRenderer;
use App\Support\LegalDocuments;
use App\Support\Localization;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class PublishLegalDocumentVersionCommand extends Command
{
    protected $signature = 'legal:publish-version
        {document? : One key of config(\'legal.versions\'); omit to cover every configured document}
        {--apply : Persist the snapshot (without this flag the command only previews)}
        {--check : Exit non-zero when a configured version is unpublished or has drifted; writes nothing}
        {--effective-at= : Date the version takes effect, when it is not the version date itself}
        {--material-change : O-100 tier 2 or 3 - the change is more than cosmetic}
        {--requires-reacceptance : O-100 tier 3 - existing accounts must accept again}
        {--summary-key= : Translation key holding the per-locale "what changed" summary}';

    protected $description = 'Publish an immutable snapshot of a legal document at the version config/legal.php names for it. A published version is never rewritten.';

    public function handle(LegalDocumentRenderer $renderer): int
    {
        $versions = LegalDocuments::versions();

        if ($versions === []) {
            $this->error('config/legal.php names no document versions; nothing was published.');

            return self::FAILURE;
        }

        $document = trim((string) $this->argument('document'));
        $perDocumentOptions = ['effective-at', 'material-change', 'requires-reacceptance', 'summary-key'];

        if ($document !== '') {
            if (! array_key_exists($document, $versions)) {
                $this->error(sprintf('Unknown document "%s". Configured: %s.', $document, implode(', ', array_keys($versions))));

                return self::FAILURE;
            }

            $versions = [$document => $versions[$document]];
        } else {
            foreach ($perDocumentOptions as $option) {
                if ($this->option($option)) {
                    $this->error(sprintf('--%s describes one document; name the document it applies to.', $option));

                    return self::FAILURE;
                }
            }
        }

        $materialChange = (bool) $this->option('material-change');
        $requiresReacceptance = (bool) $this->option('requires-reacceptance');
        $summaryKey = trim((string) $this->option('summary-key'));

        // O-100's tiers: only a material change re-asks, and a material change publishes the
        // summary the re-consent screen shows. Neither is inferred from the other.
        if ($requiresReacceptance && ! $materialChange) {
            $this->error('--requires-reacceptance is the material-change tier; pass --material-change with it.');

            return self::FAILURE;
        }

        if ($materialChange && $summaryKey === '') {
            $this->error('A material change publishes a change summary; pass --summary-key.');

            return self::FAILURE;
        }

        try {
            $summary = $summaryKey === '' ? null : $this->resolveSummary($summaryKey);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $check = (bool) $this->option('check');

        if ($check && $this->option('apply')) {
            $this->error('--check verifies and writes nothing; drop --apply.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $publicationOptions = (bool) array_filter(
            $perDocumentOptions,
            fn (string $option): bool => (bool) $this->option($option),
        );
        $published = 0;
        $pending = 0;
        $unchanged = 0;
        $failed = false;

        foreach ($versions as $name => $version) {
            try {
                $content = $renderer->renderAllLocales($name);
            } catch (Throwable $exception) {
                $this->error(sprintf('%s %s: %s', $name, $version, $exception->getMessage()));
                $failed = true;

                continue;
            }

            $hash = $renderer->hash($content);
            $existing = LegalDocumentVersion::publishedVersion($name, $version);

            if ($existing !== null) {
                if (! $existing->matchesHash($hash)) {
                    $this->error(sprintf(
                        '%s %s is published and its text has since changed (snapshot %s, current %s). A published version is never rewritten: bump the version in config/legal.php.',
                        $name,
                        $version,
                        $existing->content_hash,
                        $hash,
                    ));
                    $failed = true;

                    continue;
                }

                // The text is the same, so nothing is rewritten and a re-run is a no-op. A run
                // carrying publication options is asking for something else: the tier, summary
                // or effective date of a published version, which is as immutable as its text.
                if ($publicationOptions) {
                    $this->error(sprintf('%s %s is already published and keeps the tier, summary and effective date it was published with.', $name, $version));
                    $failed = true;

                    continue;
                }

                $unchanged++;
                $this->line(sprintf('%s %s: already published, text unchanged.', $name, $version));

                continue;
            }

            // Resolved only for a row that does not exist yet. A published version carries its own
            // effective date, stored and immutable, and the label may legitimately name a later day
            // than the one it took effect on; recomputing it from the label would make `--check`
            // refuse a correctly published archive until that day arrived.
            try {
                $effectiveAt = $this->effectiveAt($version);
            } catch (Throwable $exception) {
                $this->error(sprintf('%s %s: %s', $name, $version, $exception->getMessage()));
                $failed = true;

                continue;
            }

            if (! $apply) {
                $pending++;
                $this->line(sprintf('%s %s: would publish %d locale(s), hash %s.', $name, $version, count($content), $hash));

                continue;
            }

            try {
                LegalDocumentVersion::query()->create([
                    'document' => $name,
                    'version' => $version,
                    'effective_at' => $effectiveAt,
                    'published_at' => Carbon::now(),
                    'material_change' => $materialChange,
                    'requires_reacceptance' => $requiresReacceptance,
                    'change_summary' => $summary,
                    'content' => $content,
                    'content_hash' => $hash,
                ]);
            } catch (UniqueConstraintViolationException) {
                $this->error(sprintf('%s %s was published by another run; a published version is never rewritten.', $name, $version));
                $failed = true;

                continue;
            }

            $published++;
            $this->line(sprintf('%s %s: published %d locale(s), hash %s.', $name, $version, count($content), $hash));

            Log::info('legal.document_version.published', [
                'document' => $name,
                'version' => $version,
                'content_hash' => $hash,
                'locales' => array_keys($content),
                'material_change' => $materialChange,
                'requires_reacceptance' => $requiresReacceptance,
            ]);
        }

        $this->line(sprintf(
            '%s: %d document(s) checked, %d %s, %d already published.',
            $apply ? 'Applied' : 'Preview',
            count($versions),
            $apply ? $published : $pending,
            $apply ? 'published' : 'would be published',
            $unchanged,
        ));

        // A drifted version already fails, but an unpublished one only "would publish", so without
        // this the command exits 0 on the state that refuses every acceptance (O-109). `--check`
        // is what a deploy step can gate on: it verifies and writes nothing.
        if ($check && $pending > 0) {
            $this->error(sprintf('%d document version(s) are not published; consent cannot be taken against them.', $pending));
            $failed = true;
        }

        if (! $apply && ! $check && $pending > 0) {
            $this->line('Re-run with --apply to persist.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * The summary is the text the re-consent screen shows, so it exists in every enabled
     * locale or it is not published at all; the fallback is disabled deliberately, because
     * an English summary served as the German one is not a translation.
     *
     * @return array<string, string>
     */
    private function resolveSummary(string $key): array
    {
        $summary = [];

        foreach (Localization::enabledLocales() as $locale) {
            $locale = (string) $locale;

            if (! Lang::has($key, $locale, false)) {
                throw new RuntimeException(sprintf('The summary key "%s" has no %s translation.', $key, $locale));
            }

            $text = Lang::get($key, [], $locale, false);

            if (! is_string($text) || trim($text) === '') {
                throw new RuntimeException(sprintf('The summary key "%s" has no %s translation.', $key, $locale));
            }

            $summary[$locale] = $text;
        }

        ksort($summary);

        return $summary;
    }

    private function effectiveAt(string $version): Carbon
    {
        $option = trim((string) $this->option('effective-at'));
        $value = $option !== '' ? $option : $version;

        try {
            $effectiveAt = Carbon::parse($value)->startOfDay();
        } catch (Throwable) {
            throw new RuntimeException(sprintf('"%s" is not a date; pass --effective-at.', $value));
        }

        // Every archive page says a version is either in force or superseded; a date still to come
        // is neither, and both sentences would be false. Publish it on the day it takes effect.
        if ($effectiveAt->isFuture()) {
            throw new RuntimeException(sprintf('%s is in the future; a version is published on the day it takes effect.', $effectiveAt->toDateString()));
        }

        return $effectiveAt;
    }
}
