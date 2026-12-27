<?php

namespace App\Services\Live;

use App\Exceptions\LiveBroadcastRefused;
use App\Jobs\SendLiveBroadcastAlertJob;
use App\Models\LiveChannel;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Throwable;

class LiveBroadcastService
{
    private const CHANNEL_FIELDS = ['label', 'ingest_url', 'watch_url', 'stream_key'];

    public function __construct(
        private readonly LiveSupervisorClient $supervisor,
        private readonly AdminAuditLogService $audit,
    ) {}

    public static function enabled(): bool
    {
        return config('live.enabled') === true;
    }

    public function channel(): ?LiveChannel
    {
        return LiveChannel::query()->orderBy('id')->first();
    }

    public function current(): ?LiveSession
    {
        return $this->active() ?? LiveSession::query()->latest('id')->first();
    }

    public function active(): ?LiveSession
    {
        return LiveSession::query()->active()->first();
    }

    /**
     * @param  array{label: string, ingest_url: string, watch_url: string|null}  $attributes
     */
    public function saveChannel(User $actor, array $attributes, #[SensitiveParameter] ?string $streamKey): LiveChannel
    {
        $changed = [];

        return $this->audited($actor, 'channel_saved', function () use ($actor, $attributes, $streamKey, &$changed): LiveChannel {
            return DB::transaction(function () use ($actor, $attributes, $streamKey, &$changed): LiveChannel {
                $channel = LiveChannel::query()->orderBy('id')->lockForUpdate()->first() ?? new LiveChannel;

                $this->refuseIf(LiveSession::query()->active()->exists(), 'channel_in_use');
                $this->refuseIf(! in_array($attributes['ingest_url'], (array) config('live.ingest_urls'), true), 'invalid_ingest');

                $channel->fill([
                    'label' => $attributes['label'],
                    'ingest_url' => $attributes['ingest_url'],
                    'watch_url' => $attributes['watch_url'],
                    'updated_by' => $actor->getKey(),
                ]);

                if (filled($streamKey)) {
                    $channel->stream_key = $streamKey;
                }

                $changed = array_values(array_filter(
                    self::CHANNEL_FIELDS,
                    fn (string $field): bool => ($channel->getAttributes()[$field] ?? null) !== $channel->getRawOriginal($field),
                ));

                $channel->save();

                return $channel;
            }, 3);
        }, function (?LiveChannel $saved) use ($streamKey, &$changed): array {
            return [
                'key_changed' => filled($streamKey),
                'changed' => $saved === null ? null : $changed,
                'key_ending' => $saved !== null && filled($streamKey) ? $saved->streamKeyEnding() : null,
            ];
        });
    }

    public function start(User $actor, string $locale, int $minutes): LiveSession
    {
        return $this->audited($actor, 'started', function () use ($actor, $locale, $minutes): LiveSession {
            try {
                return DB::transaction(function () use ($actor, $locale, $minutes): LiveSession {
                    $this->refuseIf(! self::enabled(), 'disabled');
                    $this->refuseIf(! $this->supervisor->hasUsableSecret(), 'weak_secret');
                    $this->refuseIf(! array_key_exists($locale, (array) config('localization.enabled')), 'invalid_locale');
                    $this->refuseIf(! in_array($minutes, (array) config('live.durations'), true), 'invalid_duration');

                    $channel = LiveChannel::query()->orderBy('id')->lockForUpdate()->first();

                    if ($channel === null || ! $channel->hasStreamKey()) {
                        throw new LiveBroadcastRefused('no_key');
                    }

                    $this->refuseIf(LiveSession::query()->active()->exists(), 'already_active');

                    $now = now();

                    return LiveSession::query()->create([
                        'live_channel_id' => $channel->id,
                        'source' => LiveSession::SOURCE_DEMO,
                        'locale' => $locale,
                        'desired' => LiveSession::DESIRED_ON,
                        'hidden' => false,
                        'revision' => 1,
                        'phase' => LiveSession::PHASE_STARTING,
                        'active_slot' => LiveSession::ACTIVE_SLOT,
                        'starts_at' => $now,
                        'ends_at' => $now->copy()->addMinutes($minutes),
                        'restarts' => 0,
                        'started_by' => $actor->getKey(),
                    ]);
                }, 3);
            } catch (UniqueConstraintViolationException) {
                throw new LiveBroadcastRefused('already_active');
            }
        }, fn (): array => ['locale' => $locale, 'minutes' => $minutes]);
    }

    public function hide(User $actor): LiveSession
    {
        return $this->command($actor, 'hidden', function (LiveSession $session): void {
            $this->refuseIf(! $session->isOn(), 'stopping');
            $session->setAttribute('hidden', true);
        });
    }

    public function resume(User $actor): LiveSession
    {
        return $this->command($actor, 'resumed', function (LiveSession $session): void {
            $this->refuseIf(! self::enabled(), 'disabled');
            $this->refuseIf(! $session->isOn() || $session->ends_at->isPast(), 'stopping');
            $session->setAttribute('hidden', false);
        });
    }

    public function stop(User $actor): LiveSession
    {
        return $this->command($actor, 'stopped', function (LiveSession $session) use ($actor): void {
            if ($session->isOn()) {
                $session->desired = LiveSession::DESIRED_OFF;
                $session->stopped_by = $actor->getKey();
            }
        });
    }

    /**
     * @return array{enabled: bool, now: int, session: array<string, mixed>|null}
     */
    public function desired(): array
    {
        $session = $this->active();

        return [
            'enabled' => self::enabled(),
            'now' => (int) now()->getTimestampMs(),
            'session' => $session === null ? null : [
                'id' => $session->id,
                'revision' => $session->revision,
                'desired' => $session->desired,
                'hidden' => $session->isHidden(),
                'source' => $session->source,
                'locale' => $session->locale,
                'ends_at' => (int) $session->ends_at->getTimestampMs(),
            ],
        ];
    }

    /**
     * @return array{url: string, key: string}|null
     */
    public function output(int $sessionId): ?array
    {
        $session = LiveSession::query()->active()->whereKey($sessionId)->with('channel')->first();

        if (! self::enabled() || $session === null || ! $session->isOn() || ! $session->ends_at->isFuture()) {
            return null;
        }

        $channel = $session->channel;

        if (! $channel instanceof LiveChannel) {
            return null;
        }

        $key = $channel->readableStreamKey();

        return $key === null ? null : ['url' => $channel->ingest_url, 'key' => $key];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function report(array $data): bool
    {
        if ($data['session_id'] === null) {
            return true;
        }

        return DB::transaction(function () use ($data): bool {
            $session = $this->lockActive();
            $revision = (int) $data['revision'];

            if ($session === null || $session->id !== (int) $data['session_id'] || $revision > $session->revision) {
                return false;
            }

            if ($revision >= (int) $session->confirmed_revision) {
                $session->confirmed_revision = $revision;
                $session->shown = $data['shown'] ?? null;
            }

            $session->fill([
                'phase' => $data['phase'],
                'reason' => $data['reason'] ?? null,
                'encoder' => $data['encoder'] ?? null,
                'restarts' => max($session->restarts, (int) ($data['restarts'] ?? 0)),
                'last_report_at' => now(),
                'silence_alerted_at' => null,
            ]);

            if ($session->first_frame_at === null && isset($data['first_frame_at'])) {
                $session->first_frame_at = Carbon::createFromTimestampMs((int) $data['first_frame_at'], (string) config('app.timezone'));
            }

            if (in_array($data['phase'], [LiveSession::PHASE_ENDED, LiveSession::PHASE_FAILED], true)) {
                $session->active_slot = null;
                $session->ended_at = now();
            }

            return $session->save();
        }, 3);
    }

    /**
     * @return array{disabled: int, expired: int, alerted: int, lost: int}
     */
    public function reconcile(): array
    {
        $counts = [];
        $alert = null;

        DB::transaction(function () use (&$counts, &$alert): void {
            $counts = ['disabled' => 0, 'expired' => 0, 'alerted' => 0, 'lost' => 0];
            $alert = null;
            $session = $this->lockActive();

            if ($session === null) {
                return;
            }

            if ($session->isOn() && (! self::enabled() || $session->ends_at->isPast())) {
                $session->desired = LiveSession::DESIRED_OFF;
                $session->revision++;
                $counts[self::enabled() ? 'expired' : 'disabled']++;
            }

            $silent = $session->silentForSeconds();

            if ($silent >= LiveSession::SILENT_AFTER_SECONDS && $session->silence_alerted_at === null) {
                $session->silence_alerted_at = now();
                $alert = $session->id;
                $counts['alerted']++;
            }

            if (! $session->isOn() && $silent >= LiveSession::LOST_AFTER_MINUTES * 60) {
                $session->phase = LiveSession::PHASE_FAILED;
                $session->reason = LiveSession::REASON_SUPERVISOR_LOST;
                $session->active_slot = null;
                $session->ended_at = now();
                $counts['lost']++;
            }

            $session->save();
        }, 3);

        if ($alert !== null) {
            Log::error('live.supervisor_silent', ['session_id' => $alert]);
            $this->dispatchAlert($alert);
        }

        return $counts;
    }

    private function dispatchAlert(int $sessionId): void
    {
        try {
            SendLiveBroadcastAlertJob::dispatch($sessionId);
        } catch (Throwable $exception) {
            LiveSession::query()->whereKey($sessionId)->update(['silence_alerted_at' => null]);

            throw $exception;
        }
    }

    private function lockActive(): ?LiveSession
    {
        return LiveSession::query()->active()->lockForUpdate()->first();
    }

    /**
     * @param  Closure(LiveSession): void  $change
     */
    private function command(User $actor, string $action, Closure $change): LiveSession
    {
        return $this->audited($actor, $action, function () use ($actor, $action, $change): LiveSession {
            $session = $this->transition($change);

            try {
                return $this->push($session);
            } catch (Throwable $exception) {
                $this->record($actor, $action, $session->id, 'not_confirmed', []);

                throw $exception;
            }
        });
    }

    /**
     * @param  Closure(LiveSession): void  $change
     */
    private function transition(Closure $change): LiveSession
    {
        return DB::transaction(function () use ($change): LiveSession {
            $session = $this->lockActive();

            if ($session === null) {
                throw new LiveBroadcastRefused('not_active');
            }

            $change($session);

            if ($session->isDirty()) {
                $session->revision++;
                $session->save();
            }

            return $session;
        }, 3);
    }

    private function push(LiveSession $session): LiveSession
    {
        $applied = $this->supervisor->control($session);

        if ($applied === null) {
            return $session->refresh();
        }

        return DB::transaction(function () use ($session, $applied): LiveSession {
            $fresh = $this->lockActive();

            if ($fresh === null || $fresh->id !== $session->id) {
                return $session->refresh();
            }

            if ($session->revision >= (int) $fresh->confirmed_revision) {
                $fresh->confirmed_revision = $session->revision;
                $fresh->shown = $applied['shown'];
                $fresh->save();
            }

            return $fresh;
        }, 3);
    }

    /**
     * @template TResult of LiveChannel|LiveSession
     *
     * @param  Closure(): TResult  $change
     * @param  (Closure(TResult|null): array<string, mixed>)|null  $context
     * @return TResult
     */
    private function audited(User $actor, string $action, Closure $change, ?Closure $context = null): LiveChannel|LiveSession
    {
        try {
            $result = $change();
        } catch (LiveBroadcastRefused $refusal) {
            $this->record($actor, $action, $this->active()?->id, 'refused', [
                ...($context === null ? [] : $context(null)),
                'reason' => $refusal->reason,
            ]);

            throw $refusal;
        }

        $this->record(
            $actor,
            $action,
            $result instanceof LiveSession ? $result->id : null,
            match (true) {
                $result instanceof LiveChannel => 'saved',
                $action === 'started' => 'started',
                $result->isConfirmed() => 'confirmed',
                default => 'not_confirmed',
            },
            $context === null ? [] : $context($result),
        );

        return $result;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function record(User $actor, string $action, ?int $sessionId, string $result, array $context): void
    {
        $outcome = in_array($result, ['refused', 'not_confirmed'], true) ? '_'.$result : '';

        $this->audit->record(
            $actor,
            null,
            'live.'.$action,
            __('admin.audit.summaries.live_'.$action.$outcome),
            context: [...$context, 'session_id' => $sessionId, 'result' => $result],
        );
    }

    private function refuseIf(bool $condition, string $reason): void
    {
        if ($condition) {
            throw new LiveBroadcastRefused($reason);
        }
    }
}
