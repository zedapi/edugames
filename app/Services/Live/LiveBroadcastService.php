<?php

namespace App\Services\Live;

use App\Exceptions\LiveBroadcastRefused;
use App\Jobs\SendLiveBroadcastAlertJob;
use App\Models\LiveChannel;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SensitiveParameter;
use Throwable;

class LiveBroadcastService
{
    private const CHANNEL_FIELDS = ['label', 'ingest_url', 'watch_url', 'stream_key'];

    public function __construct(
        private readonly LiveSupervisorClient $supervisor,
        private readonly AdminAuditLogService $audit,
        private readonly LiveGameClient $game,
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

    public function start(User $actor, string $locale, int $minutes, string $source = LiveSession::SOURCE_DEMO): LiveSession
    {
        return $this->audited($actor, 'started', function () use ($actor, $locale, $minutes, $source): LiveSession {
            $this->refuseIf(! in_array($source, LiveSession::SOURCES, true), 'invalid_source');

            if (self::enabled() && $this->supervisor->hasUsableSecret()) {
                $refusal = match ($source) {
                    LiveSession::SOURCE_ROOM => $this->supervisor->roomRefusal(),
                    LiveSession::SOURCE_SHOW => $this->showRefusal($locale),
                    default => null,
                };

                if ($refusal !== null) {
                    throw new LiveBroadcastRefused($refusal);
                }
            }

            try {
                return DB::transaction(function () use ($actor, $locale, $minutes, $source): LiveSession {
                    $this->refuseIf(! self::enabled(), 'disabled');
                    $this->refuseIf(! $this->supervisor->hasUsableSecret(), 'weak_secret');
                    $this->refuseIf(! array_key_exists($locale, (array) config('localization.enabled')), 'invalid_locale');
                    $this->refuseIf(! in_array($minutes, (array) config('live.durations.'.$source), true), 'invalid_duration');

                    $channel = LiveChannel::query()->orderBy('id')->lockForUpdate()->first();

                    if ($channel === null || ! $channel->hasStreamKey()) {
                        throw new LiveBroadcastRefused('no_key');
                    }

                    $this->refuseIf(LiveSession::query()->active()->exists(), 'already_active');

                    $now = now();

                    return LiveSession::query()->create([
                        'live_channel_id' => $channel->id,
                        'source' => $source,
                        'locale' => $locale,
                        'desired' => LiveSession::DESIRED_ON,
                        'hidden' => false,
                        'revision' => 1,
                        'picture_revision' => 1,
                        'room_choice' => 0,
                        'music_on' => true,
                        'effects_on' => true,
                        'show_setup' => $source === LiveSession::SOURCE_SHOW ? LiveShow::setup($locale, $now) : null,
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
        }, fn (): array => ['locale' => $locale, 'minutes' => $minutes, 'source' => $source]);
    }

    private function showRefusal(string $locale): ?string
    {
        $locales = LiveShow::locales();

        return match (true) {
            $locales === [] => 'show_locked',
            ! in_array($locale, $locales, true) => 'invalid_locale',
            default => $this->supervisor->showRefusal($locale),
        };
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
                $session->countShow();
                $session->desired = LiveSession::DESIRED_OFF;
                $session->stopped_by = $actor->getKey();
            }
        });
    }

    public function lookUp(User $actor, string $by, #[SensitiveParameter] string $value): LiveMatch|false|null
    {
        $match = $by === 'pin' ? $this->game->findByCode($value) : $this->game->findByMark($value);

        $this->record($actor, 'match_looked_up', $this->active()?->id, match ($match) {
            null => 'no_answer',
            false => 'not_found',
            default => 'found',
        }, [
            'by' => $by,
            'private' => $match instanceof LiveMatch ? $match->summary()['private'] : null,
        ]);

        return $match;
    }

    /**
     * @param  (Closure(LiveMatch|false|null): void)|null  $seen
     */
    public function putOnAir(
        User $actor,
        #[SensitiveParameter] string $room,
        #[SensitiveParameter] ?string $people,
        ?Closure $seen = null,
    ): LiveSession {
        return $this->command($actor, 'on_air', function (LiveSession $session) use ($room, $people): void {
            $this->guardRoom($session);
            $session->fill([
                'room_choice' => $session->room_choice + 1,
                'room_mark' => $room,
                'room_people' => $people,
                'room_state' => null,
            ]);
        }, before: function () use ($room, $people, $seen): ?int {
            $session = $this->active();
            $this->guardRoom($session);
            $this->refuseIf(! LiveMatch::isMark($room), 'room_gone');
            $match = $this->game->findByMark($room);

            if ($seen !== null) {
                $seen($match);
            }

            if (! $match instanceof LiveMatch) {
                throw new LiveBroadcastRefused($match === false ? 'room_gone' : 'game_unreachable');
            }

            $this->refuseIf($match->room() !== $room, 'room_gone');
            $this->refuseIf($match->people() !== $people && $people !== null, 'people_changed');
            $this->refuseIf($match->people() === null || $people === null, 'no_guest');
            $this->refuseIf($match->tooLong() !== [], 'too_long');

            return $session?->id;
        });
    }

    public function takeOffAir(User $actor): LiveSession
    {
        return $this->command($actor, 'off_air', function (LiveSession $session): void {
            $this->guardRoom($session);

            if ($session->hasMatch()) {
                $session->fill([
                    'room_choice' => $session->room_choice + 1,
                    'room_mark' => null,
                    'room_people' => null,
                    'room_state' => null,
                ]);
            }
        });
    }

    public function saveCaption(User $actor, ?string $caption): LiveSession
    {
        return $this->command($actor, 'caption_saved', function (LiveSession $session) use ($caption): void {
            $this->guardRoom($session);
            $session->caption = $caption;
        }, changesPicture: false);
    }

    public function setSound(User $actor, string $part, bool $isOn): LiveSession
    {
        return $this->command($actor, 'sound_saved', function (LiveSession $session) use ($part, $isOn): void {
            $this->guardSound($session);
            $session->setAttribute($part.'_on', $isOn);
        }, before: function () use ($part): ?int {
            $session = $this->active();
            $this->guardSound($session);
            $this->refuseIf(! in_array($part, LiveSession::SOUND_PARTS, true), 'invalid_sound');
            $refusal = $this->supervisor->soundRefusal();

            if ($refusal !== null) {
                throw new LiveBroadcastRefused($refusal);
            }

            return $session?->id;
        }, changesPicture: false);
    }

    private function guardRoom(?LiveSession $session): void
    {
        $this->guardKind($session, $session?->isRoom() === true);
    }

    private function guardSound(?LiveSession $session): void
    {
        $this->guardKind($session, $session?->hasSoundSwitches() === true);
    }

    private function guardKind(?LiveSession $session, bool $isRightKind): void
    {
        $this->refuseIf(! self::enabled(), 'disabled');
        $this->refuseIf($session === null, 'not_active');
        $this->refuseIf(! $isRightKind, 'not_room');
        $this->refuseIf($session?->isOn() !== true || $session->ends_at->isPast(), 'stopping');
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
            'session' => $session?->order(),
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

            $session->confirm($revision, $data['shown'] ?? null);
            $session->noteRoomState($revision, $data['room'] ?? null);
            $session->noteSound($revision, $data['sound'] ?? null);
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

            $session->noteShow($data['show']['plan'] ?? null);

            if (in_array($data['phase'], [LiveSession::PHASE_ENDED, LiveSession::PHASE_FAILED], true)) {
                $session->release();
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
                $session->sound_on_air = null;
                $session->picture_revision = $session->revision;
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
                $session->release();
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
     * @param  (Closure(): (int|null))|null  $before
     */
    private function command(User $actor, string $action, Closure $change, ?Closure $before = null, bool $changesPicture = true): LiveSession
    {
        $stored = [];

        return $this->audited($actor, $action, function () use ($actor, $action, $change, $before, $changesPicture, &$stored): LiveSession {
            $checkedId = $before === null ? null : $before();
            $session = $this->transition(function (LiveSession $session) use ($change, $checkedId): void {
                $this->refuseIf($checkedId !== null && $session->id !== $checkedId, 'stopping');
                $change($session);
            }, $changesPicture);
            $picture = $session->picture_revision;
            $stored = $session->isRoom() ? ['choice' => $session->room_choice] : [];

            if ($action === 'sound_saved') {
                $stored += ['music' => $session->music_on, 'effects' => $session->effects_on];
            }

            try {
                return $this->push($session)->answersCommand($picture);
            } catch (Throwable $exception) {
                $this->record($actor, $action, $session->id, 'not_confirmed', $stored);

                throw $exception;
            }
        }, function () use (&$stored): array {
            return $stored;
        });
    }

    /**
     * @param  Closure(LiveSession): void  $change
     */
    private function transition(Closure $change, bool $changesPicture): LiveSession
    {
        try {
            return $this->store($change, $changesPicture);
        } catch (QueryException $exception) {
            throw new RuntimeException('live_sessions was not saved, SQLSTATE '.$exception->getCode().', driver code '.(int) ($exception->errorInfo[1] ?? 0));
        }
    }

    /**
     * @param  Closure(LiveSession): void  $change
     */
    private function store(Closure $change, bool $changesPicture): LiveSession
    {
        return DB::transaction(function () use ($change, $changesPicture): LiveSession {
            $session = $this->lockActive();

            if ($session === null) {
                throw new LiveBroadcastRefused('not_active');
            }

            $change($session);

            if ($session->isDirty()) {
                $session->revision++;
                $session->sound_on_air = null;

                if ($changesPicture) {
                    $session->picture_revision = $session->revision;
                }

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

            $fresh->confirm($session->revision, $applied['shown']);
            $fresh->noteSound($session->revision, $applied['sound']);
            $fresh->save();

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
                $result instanceof LiveChannel, $action === 'sound_saved' => 'saved',
                $action === 'started' => 'started',
                $result->isCarriedOut() => 'confirmed',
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
