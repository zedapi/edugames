<?php

namespace App\Console\Commands;

use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\CdnMediaClient;
use App\Services\Media\MediaUploadService;
use App\Support\CdnUploadPacer;
use App\Support\SafeExternalFailure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Backfills disk-backed media onto the CDN.
 *
 * Everything uploaded before CDN_MEDIA_ENABLED was turned on, plus anything written
 * while the CDN was unreachable, still lives on the local disk and is served from the
 * application origin. This walks those rows and moves them, rewriting each row in place
 * so no foreign key and no already-issued image URL changes.
 */
class PushMediaToCdnCommand extends Command
{
    protected $signature = 'media:push-to-cdn
        {--disk=local : Source disk to read from}
        {--kind=* : Restrict the run to these media kinds}
        {--limit=0 : Stop after this many assets; 0 means all of them}
        {--per-user-per-minute= : Override the client-side upload pace; 0 disables pacing}
        {--apply : Perform the uploads and rewrite the rows}';

    protected $description = 'Report (or migrate with --apply) disk-backed media assets onto the CDN.';

    /**
     * Visibility is a property of what the asset is, not of how it was stored, so it is
     * declared here rather than guessed. A kind absent from this map is never uploaded:
     * defaulting it either way would either leak a private document or break a public
     * image, and skipping is the only safe reading of "unknown".
     */
    private const VISIBILITY_BY_KIND = [
        'avatar' => 'public',
        'blog-category' => 'public',
        'blog-cover' => 'public',
        'content-question-image' => 'public',
        'content-question-image-temp' => 'public',
        'content-set-cover' => 'public',
        'content-set-cover-temp' => 'public',
        'online-quiz-question-image' => 'public',
        'reading-passage-cover' => 'public',
        'library-cover' => 'private',
        'library-pdf' => 'private',
        'support-attachment' => 'private',
    ];

    public function handle(CdnMediaClient $cdn, MediaUploadService $mediaUploads): int
    {
        if (! $cdn->enabled()) {
            $this->components->error('CDN media is not enabled or not configured; nothing to do.');

            return self::FAILURE;
        }

        $disk = (string) $this->option('disk');
        $kinds = array_values(array_filter(array_map('strval', (array) $this->option('kind'))));
        $limit = max(0, (int) $this->option('limit'));
        $apply = (bool) $this->option('apply');

        $paceOption = $this->option('per-user-per-minute');
        $pacer = CdnUploadPacer::fromConfig($paceOption === null ? null : max(0, (int) $paceOption));

        $report = [
            'candidates' => 0,
            'migrated' => 0,
            'skipped_unknown_kind' => 0,
            'skipped_no_owner' => 0,
            'skipped_missing_file' => 0,
            'failed' => 0,
            'paused_seconds' => 0.0,
            'bytes' => 0,
        ];
        $unknownKinds = [];
        $failures = [];

        $query = MediaAsset::query()
            ->where('disk', $disk)
            ->when($kinds !== [], fn ($q) => $q->whereIn('kind', $kinds))
            ->orderBy('id');

        $query->chunkById(200, function ($assets) use (
            $apply, $mediaUploads, $pacer, $limit, &$report, &$unknownKinds, &$failures
        ) {
            foreach ($assets as $asset) {
                if ($limit > 0 && $report['candidates'] >= $limit) {
                    return false;
                }

                $report['candidates']++;

                $kind = (string) $asset->kind;
                $visibility = self::VISIBILITY_BY_KIND[$kind] ?? null;

                if ($visibility === null) {
                    $report['skipped_unknown_kind']++;
                    $unknownKinds[$kind] = ($unknownKinds[$kind] ?? 0) + 1;

                    continue;
                }

                $owner = $asset->user_id === null
                    ? null
                    : User::query()->find($asset->user_id);

                if (! $owner instanceof User) {
                    $report['skipped_no_owner']++;

                    continue;
                }

                if ((string) $asset->path === '' || ! Storage::disk((string) $asset->disk)->exists((string) $asset->path)) {
                    $report['skipped_missing_file']++;

                    continue;
                }

                if (! $apply) {
                    $report['migrated']++;
                    $report['bytes'] += (int) $asset->size_bytes;

                    continue;
                }

                $report['paused_seconds'] += $pacer->await((int) $owner->getKey());

                try {
                    $mediaUploads->migrateAssetToCdn($asset, $owner, $visibility);
                    $report['migrated']++;
                    $report['bytes'] += (int) $asset->size_bytes;
                } catch (Throwable $exception) {
                    $report['failed']++;
                    $failures[] = $asset->getKey().': '.SafeExternalFailure::label($exception);
                    Log::warning('media.push-to-cdn failed', [
                        'media_id' => $asset->getKey(),
                        'kind' => $kind,
                        ...SafeExternalFailure::context($exception),
                    ]);
                }
            }

            return true;
        });

        $this->render($report, $unknownKinds, $failures, $apply);

        return $report['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, int|float>  $report
     * @param  array<string, int>  $unknownKinds
     * @param  list<string>  $failures
     */
    private function render(array $report, array $unknownKinds, array $failures, bool $apply): void
    {
        $this->components->info($apply ? 'APPLIED' : 'PREVIEW');

        $this->table(['Metric', 'Count'], [
            ['Candidates scanned', $report['candidates']],
            [$apply ? 'Migrated' : 'Migratable', $report['migrated']],
            ['Bytes', number_format((float) $report['bytes'])],
            ['Skipped: unknown kind', $report['skipped_unknown_kind']],
            ['Skipped: no owner', $report['skipped_no_owner']],
            ['Skipped: file missing', $report['skipped_missing_file']],
            ['Failed', $report['failed']],
            ['Paced pause (s)', number_format((float) $report['paused_seconds'], 1)],
        ]);

        foreach ($unknownKinds as $kind => $count) {
            $this->components->warn("Unmapped kind '{$kind}' left on disk ({$count}).");
        }

        foreach (array_slice($failures, 0, 10) as $failure) {
            $this->components->error($failure);
        }

        if (! $apply && $report['migrated'] > 0) {
            $this->components->info('Re-run with --apply to perform the migration.');
        }
    }
}
