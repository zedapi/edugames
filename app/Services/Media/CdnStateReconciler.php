<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use App\Support\CdnAssetMetadata;
use App\Support\MediaAssetUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * @phpstan-type ReconcileReport array{selected:int, updated:int, still_pending:int, skipped:int, missing:int, invalid:int, errors:int, stopped_reason:string|null, by_status:array<string, int>, ids:array<int, int>}
 */
class CdnStateReconciler
{
    public const CURSOR_KEY = 'media:reconcile-cdn-state:cursor';

    public const TERMINAL_STATUSES = ['ready', 'failed', 'quarantined'];

    public const SETTLE_SECONDS = 120;

    /**
     * How long a blocked row waits before it is re-read. The CDN sends no event when an operator
     * lifts a block, so without this the row the application keeps for exactly that case would
     * never come back.
     */
    public const BLOCKED_RECHECK_SECONDS = 3600;

    public const RUN_BUDGET_SECONDS = 60;

    public const MAX_CONSECUTIVE_FAILURES = 3;

    private int $consecutiveFailures = 0;

    public function __construct(
        private readonly CdnMediaClient $cdn,
    ) {}

    public static function cursorKey(): string
    {
        $connection = (string) config('database.default');

        return self::CURSOR_KEY.':'.$connection.':'.(string) config('database.connections.'.$connection.'.database');
    }

    public static function isBlocked(MediaAsset $asset): bool
    {
        $reason = data_get($asset->metadata, 'cdn.unavailable_reason');

        return is_scalar($reason) && strtolower(trim((string) $reason)) === 'blocked';
    }

    public static function isTerminal(mixed $status): bool
    {
        return is_scalar($status)
            && in_array(strtolower(trim((string) $status)), self::TERMINAL_STATUSES, true);
    }

    /**
     * @return ReconcileReport
     */
    public function run(int $limit, bool $apply): array
    {
        $report = [
            'selected' => 0,
            'updated' => 0,
            'still_pending' => 0,
            'skipped' => 0,
            'missing' => 0,
            'invalid' => 0,
            'errors' => 0,
            'stopped_reason' => null,
            'by_status' => [],
            'ids' => [],
        ];

        if (! $this->cdn->enabled()) {
            $report['stopped_reason'] = 'cdn_disabled';

            return $report;
        }

        $limit = max(1, $limit);
        $cursor = max(0, (int) Cache::get(self::cursorKey(), 0));
        $rows = $this->candidates($limit, $cursor);

        if ($rows->isEmpty() && $cursor > 0) {
            $cursor = 0;
            $rows = $this->candidates($limit, 0);
        }

        $report['selected'] = $rows->count();
        $report['ids'] = $rows->modelKeys();
        $report['by_status'] = $rows
            ->countBy(fn (MediaAsset $asset): string => self::storedStatus($asset) ?? 'null')
            ->all();

        if (! $apply) {
            return $report;
        }

        $deadline = now()->addSeconds(self::RUN_BUDGET_SECONDS);
        $this->consecutiveFailures = 0;
        $lastId = $cursor;

        foreach ($rows as $asset) {
            if (now()->greaterThan($deadline)) {
                $report['stopped_reason'] = 'budget';

                break;
            }

            $stop = $this->reconcile($asset, $report);
            $lastId = (int) $asset->getKey();

            if ($stop !== null) {
                $report['stopped_reason'] = $stop;

                break;
            }
        }

        $reachedEnd = $report['stopped_reason'] === null && $rows->count() < $limit;
        Cache::forever(self::cursorKey(), $reachedEnd ? 0 : $lastId);

        Log::info('cdn.media.reconcile', array_diff_key($report, ['ids' => true, 'by_status' => true]));

        return $report;
    }

    /**
     * @return Collection<int, MediaAsset>
     */
    public function candidates(int $limit, int $afterId): Collection
    {
        return MediaAsset::query()
            ->where('disk', 'cdn')
            ->whereNotNull('metadata->cdn->uuid')
            ->where(fn (Builder $query): Builder => $query
                ->where(fn (Builder $pending): Builder => $pending
                    ->where(fn (Builder $state): Builder => $state
                        ->whereNull('metadata->cdn->status')
                        ->orWhereNotIn('metadata->cdn->status', self::TERMINAL_STATUSES))
                    ->where('updated_at', '<', now()->subSeconds(self::SETTLE_SECONDS)))
                // A blocked row is terminal, but an operator may lift the block, and only this
                // read brings the upload back (SEC-06).
                ->orWhere(fn (Builder $blocked): Builder => $blocked
                    ->where('metadata->cdn->unavailable_reason', 'blocked')
                    ->where('updated_at', '<', now()->subSeconds(self::BLOCKED_RECHECK_SECONDS))))
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * @param  ReconcileReport  $report
     *
     * @param-out ReconcileReport  $report
     */
    private function reconcile(MediaAsset $asset, array &$report): ?string
    {
        $uuid = $this->cdn->cdnUuid($asset);

        if ($uuid === null) {
            $report['invalid']++;

            return null;
        }

        if (self::isTerminal(self::storedStatus($asset)) && ! self::isBlocked($asset)) {
            $report['skipped']++;

            return null;
        }

        try {
            $data = $this->cdn->fetchAsset($asset);
        } catch (ConnectionException) {
            $report['errors']++;

            return 'connection';
        } catch (CdnMediaException $e) {
            $status = $e->httpStatus();

            if ($status === null) {
                $report['errors']++;

                return 'connection';
            }

            if ($status === 404) {
                $report['missing']++;

                return null;
            }

            $report['errors']++;

            if ($status === 429 || $status >= 500) {
                return 'http_'.$status;
            }

            Log::warning('cdn.media.reconcile.refused', [
                'media_asset_id' => (int) $asset->getKey(),
                'status' => $status,
            ]);

            return null;
        } catch (Throwable $e) {
            return $this->failed($asset, $e, $report);
        }

        $returned = $data['uuid'] ?? null;

        if ($returned !== null && (! is_string($returned) || strtolower($returned) !== strtolower($uuid))) {
            $report['errors']++;
            Log::warning('cdn.media.reconcile.uuid_mismatch', ['media_asset_id' => (int) $asset->getKey()]);

            return null;
        }

        try {
            $report[$this->persist((int) $asset->getKey(), array_merge($data, ['uuid' => $uuid]))]++;
        } catch (Throwable $e) {
            return $this->failed($asset, $e, $report);
        }

        $this->consecutiveFailures = 0;

        return null;
    }

    /**
     * @param  ReconcileReport  $report
     *
     * @param-out ReconcileReport  $report
     */
    private function failed(MediaAsset $asset, Throwable $e, array &$report): ?string
    {
        $report['errors']++;
        Log::warning('cdn.media.reconcile.failed', [
            'media_asset_id' => (int) $asset->getKey(),
            'exception' => $e::class,
        ]);

        return ++$this->consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES ? 'repeated_failures' : null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return 'updated'|'still_pending'|'skipped'
     */
    private function persist(int $id, array $data): string
    {
        return DB::transaction(function () use ($id, $data): string {
            $asset = MediaAsset::query()->lockForUpdate()->find($id);

            if (! $asset instanceof MediaAsset
                || (string) $asset->disk !== 'cdn'
                || (self::isTerminal(self::storedStatus($asset)) && ! self::isBlocked($asset))) {
                return 'skipped';
            }

            $metadata = (array) ($asset->metadata ?? []);
            $existing = (array) ($metadata['cdn'] ?? []);
            $projected = array_merge($existing, CdnAssetMetadata::project($data, $existing));

            $servable = ($projected['status'] ?? null) === 'ready'
                && MediaAssetUrl::cdnTerminalUnusable($projected) === null;
            $changed = self::withoutNulls($projected) != self::withoutNulls($existing);

            if ($changed || $servable) {
                $metadata['cdn'] = $projected;

                // An operator lifted the block: the refusal the upload carries is cleared here,
                // or the kept row would still be refused by a state the CDN no longer reports
                if ($servable) {
                    unset($metadata['refused']);
                }

                $asset->forceFill(['metadata' => $metadata])->save();
            } elseif (self::isBlocked($asset)) {
                // Still blocked and unchanged: the row is stamped so the hourly window applies to
                // the next read instead of matching on every run (SEC-13).
                $asset->forceFill([])->touch();
            }

            return self::isTerminal($projected['status'] ?? null) ? 'updated' : 'still_pending';
        });
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function withoutNulls(array $values): array
    {
        return array_filter($values, fn (mixed $value): bool => $value !== null);
    }

    private static function storedStatus(MediaAsset $asset): ?string
    {
        $status = data_get($asset->metadata, 'cdn.status');

        return is_scalar($status) ? (string) $status : null;
    }
}
