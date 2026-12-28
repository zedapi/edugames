<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $live_channel_id
 * @property string $source
 * @property string $locale
 * @property string $desired
 * @property int $revision
 * @property int|null $confirmed_revision
 * @property int|null $game_revision
 * @property int $picture_revision
 * @property int $room_choice
 * @property string|null $room_mark
 * @property string|null $room_people
 * @property string|null $room_state
 * @property string|null $caption
 * @property bool $music_on
 * @property bool $effects_on
 * @property array{music: bool, effects: bool}|null $sound_on_air
 * @property array{seed: string, points: array<string, int>, cursor: array{easy: int, medium: int}}|null $show_setup
 * @property array<string, mixed>|null $show_plan
 * @property \Illuminate\Support\Carbon|null $show_counted_at
 * @property string $phase
 * @property string|null $reason
 * @property string|null $shown
 * @property int|null $active_slot
 * @property \Illuminate\Support\Carbon $starts_at
 * @property \Illuminate\Support\Carbon $ends_at
 * @property \Illuminate\Support\Carbon|null $first_frame_at
 * @property \Illuminate\Support\Carbon|null $ended_at
 * @property array<string, int|float|null>|null $encoder
 * @property int $restarts
 * @property \Illuminate\Support\Carbon|null $last_report_at
 * @property \Illuminate\Support\Carbon|null $silence_alerted_at
 * @property int|null $started_by
 * @property int|null $stopped_by
 */
class LiveSession extends Model
{
    public const ACTIVE_SLOT = 1;

    public const SOURCE_DEMO = 'demo';

    public const SOURCE_ROOM = 'room';

    public const SOURCE_SHOW = 'show';

    public const SOURCES = [self::SOURCE_ROOM, self::SOURCE_DEMO, self::SOURCE_SHOW];

    public const DESIRED_ON = 'on';

    public const DESIRED_OFF = 'off';

    public const PHASE_IDLE = 'idle';

    public const PHASE_STARTING = 'starting';

    public const PHASE_LIVE = 'live';

    public const PHASE_STOPPING = 'stopping';

    public const PHASE_ENDED = 'ended';

    public const PHASE_FAILED = 'failed';

    public const PHASES = [
        self::PHASE_IDLE,
        self::PHASE_STARTING,
        self::PHASE_LIVE,
        self::PHASE_STOPPING,
        self::PHASE_ENDED,
        self::PHASE_FAILED,
    ];

    public const SHOWN_GAME = 'game';

    public const SHOWN_CARD = 'card';

    public const SHOWN_WAITING = 'waiting';

    public const SHOWN = [self::SHOWN_GAME, self::SHOWN_CARD, self::SHOWN_WAITING];

    public const ROOM_STATES = [
        'empty', 'opening', 'on_air', 'finished', 'people_changed',
        'gone', 'too_long', 'page_lost', 'sound_lost', 'game_unreachable',
    ];

    public const SILENT_ROOM_STATES = ['opening', 'people_changed', 'too_long', 'page_lost', 'sound_lost', 'game_unreachable'];

    public const SOUND_PARTS = ['music', 'effects'];

    public const REASON_SUPERVISOR_LOST = 'supervisor_lost';

    public const REASON_PICTURE_LOST = 'picture_lost';

    public const REASON_SHOW_DONE = 'show_done';

    public const FRESH_REPORT_SECONDS = 10;

    public const SILENT_AFTER_SECONDS = 60;

    public const LOST_AFTER_MINUTES = 10;

    private ?int $commandedPicture = null;

    protected $fillable = [
        'live_channel_id',
        'source',
        'locale',
        'desired',
        'hidden',
        'revision',
        'confirmed_revision',
        'game_revision',
        'picture_revision',
        'room_choice',
        'room_mark',
        'room_people',
        'room_state',
        'caption',
        'music_on',
        'effects_on',
        'sound_on_air',
        'show_setup',
        'show_plan',
        'show_counted_at',
        'phase',
        'reason',
        'shown',
        'active_slot',
        'starts_at',
        'ends_at',
        'first_frame_at',
        'ended_at',
        'encoder',
        'restarts',
        'last_report_at',
        'silence_alerted_at',
        'started_by',
        'stopped_by',
    ];

    protected function casts(): array
    {
        return [
            'live_channel_id' => 'integer',
            'hidden' => 'boolean',
            'revision' => 'integer',
            'confirmed_revision' => 'integer',
            'game_revision' => 'integer',
            'picture_revision' => 'integer',
            'room_choice' => 'integer',
            'music_on' => 'boolean',
            'effects_on' => 'boolean',
            'sound_on_air' => 'array',
            'show_setup' => 'array',
            'show_plan' => 'array',
            'show_counted_at' => 'datetime',
            'active_slot' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'first_frame_at' => 'datetime',
            'ended_at' => 'datetime',
            'encoder' => 'array',
            'restarts' => 'integer',
            'last_report_at' => 'datetime',
            'silence_alerted_at' => 'datetime',
            'started_by' => 'integer',
            'stopped_by' => 'integer',
        ];
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(LiveChannel::class, 'live_channel_id');
    }

    /**
     * @param  Builder<LiveSession>  $query
     * @return Builder<LiveSession>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active_slot', self::ACTIVE_SLOT);
    }

    public function isActive(): bool
    {
        return $this->active_slot !== null;
    }

    public function isOn(): bool
    {
        return $this->desired === self::DESIRED_ON;
    }

    public function isHidden(): bool
    {
        return $this->getAttribute('hidden') === true;
    }

    public function isRoom(): bool
    {
        return $this->source === self::SOURCE_ROOM;
    }

    public function isShow(): bool
    {
        return $this->source === self::SOURCE_SHOW;
    }

    public function hasSoundSwitches(): bool
    {
        return $this->isRoom() || $this->isShow();
    }

    public function hasMatch(): bool
    {
        return $this->room_mark !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function order(): array
    {
        return [
            'id' => $this->id,
            'revision' => $this->revision,
            'desired' => $this->desired,
            'hidden' => $this->isHidden(),
            'source' => $this->source,
            'locale' => $this->locale,
            'ends_at' => (int) $this->ends_at->getTimestampMs(),
            'room' => $this->isRoom() ? [
                'choice' => $this->room_choice,
                'mark' => $this->room_mark,
                'people' => $this->room_people,
                'caption' => $this->caption,
            ] : null,
            ...($this->hasSoundSwitches() ? ['sound' => $this->wantedSound()] : []),
            ...($this->isShow() ? ['picture_revision' => $this->picture_revision, 'show' => $this->showOrder()] : []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function showOrder(): array
    {
        return [
            'seed' => $this->show_setup['seed'] ?? null,
            'points' => $this->show_setup['points'] ?? null,
            'cursor' => $this->show_setup['cursor'] ?? null,
            'first_frame_at' => $this->first_frame_at === null ? null : $this->first_frame_at->getTimestamp() * 1000,
            'plan' => $this->show_plan['version'] ?? null,
        ];
    }

    /**
     * @return array{music: bool, effects: bool}
     */
    private function wantedSound(): array
    {
        return ['music' => $this->music_on, 'effects' => $this->effects_on];
    }

    public function noteSound(int $revision, mixed $sound): void
    {
        if ($revision !== $this->revision) {
            return;
        }

        $this->sound_on_air = $this->hasSoundSwitches() && is_array($sound) && isset($sound['music'], $sound['effects'])
            ? ['music' => (bool) $sound['music'], 'effects' => (bool) $sound['effects']]
            : null;
    }

    public function isSoundOnAir(): bool
    {
        return $this->last_report_at !== null && ! $this->hasStaleReport() && $this->sound_on_air == $this->wantedSound();
    }

    public function isSilent(): bool
    {
        return match ($this->state()) {
            'starting' => true,
            'hidden' => $this->isConfirmed(),
            'on_air' => $this->isShow()
                ? $this->shown === self::SHOWN_CARD
                : $this->hasMatch() && in_array($this->room_state, self::SILENT_ROOM_STATES, true),
            default => false,
        };
    }

    public function isAcknowledged(): bool
    {
        return $this->confirmed_revision !== null
            && $this->confirmed_revision >= $this->pictureToConfirm();
    }

    private function pictureToConfirm(): int
    {
        return $this->source === self::SOURCE_DEMO ? $this->revision : $this->picture_revision;
    }

    public function isConfirmed(): bool
    {
        return $this->isRoom() ? $this->isRoomConfirmed() : $this->isStageConfirmed();
    }

    public function answersCommand(int $pictureRevision): static
    {
        $this->commandedPicture = $pictureRevision;

        return $this;
    }

    public function isOvertaken(): bool
    {
        return $this->commandedPicture !== null && $this->commandedPicture !== $this->picture_revision;
    }

    public function isCarriedOut(): bool
    {
        return ! $this->isOvertaken() && $this->isConfirmed();
    }

    public function release(): void
    {
        $this->fill([
            'active_slot' => null,
            'room_mark' => null,
            'room_people' => null,
            'ended_at' => now(),
        ]);
    }

    private function isRoomConfirmed(): bool
    {
        return $this->isAcknowledged() && match (true) {
            $this->isHidden() => $this->shown === self::SHOWN_CARD,
            ! $this->isOn() => true,
            $this->hasMatch() => $this->shown === self::SHOWN_GAME && (int) $this->game_revision >= $this->picture_revision,
            default => $this->shown === self::SHOWN_WAITING,
        };
    }

    private function isStageConfirmed(): bool
    {
        return $this->isAcknowledged()
            && match (true) {
                $this->isHidden() => $this->shown === self::SHOWN_CARD,
                $this->isResumed() && $this->phase === self::PHASE_LIVE => (int) $this->game_revision >= $this->pictureToConfirm(),
                default => true,
            };
    }

    public function confirm(int $revision, ?string $shown): void
    {
        if ($revision < (int) $this->confirmed_revision) {
            return;
        }

        $this->confirmed_revision = $revision;
        $this->shown = $shown === self::SHOWN_WAITING && ! $this->isRoom() ? null : $shown;

        if ($shown === self::SHOWN_GAME) {
            $this->game_revision = $revision;
        }
    }

    public function noteRoomState(int $revision, mixed $room): void
    {
        if (! $this->isRoom() || $revision < (int) $this->confirmed_revision || ! is_array($room)) {
            return;
        }

        if (($room['choice'] ?? null) === $this->room_choice && is_string($room['state'] ?? null)) {
            $this->room_state = $room['state'];
        }
    }

    /**
     * @param  array<string, mixed>|null  $plan
     */
    public function noteShow(?array $plan): void
    {
        if (! $this->isShow()) {
            return;
        }

        $this->show_plan ??= $plan;
        $this->countShow();
    }

    public function countShow(): void
    {
        if ($this->isShow() && $this->show_counted_at === null && $this->isFinalOver()) {
            $this->show_counted_at = now();
        }
    }

    public function isCutShow(): bool
    {
        return $this->isShow()
            && ! $this->isActive()
            && $this->reason === self::REASON_SHOW_DONE
            && isset($this->show_plan['champion'])
            && $this->show_counted_at === null;
    }

    private function isFinalOver(): bool
    {
        if (! $this->isOn() || $this->phase !== self::PHASE_LIVE || $this->last_report_at === null || $this->hasStaleReport()) {
            return false;
        }

        if ($this->first_frame_at === null || ! isset($this->show_plan['champion'])) {
            return false;
        }

        return now()->getTimestamp() >= $this->first_frame_at->getTimestamp() + (int) $this->show_plan['final_second'];
    }

    private function isResumed(): bool
    {
        return $this->isOn() && ! $this->isHidden() && $this->pictureToConfirm() > 1;
    }

    public function silentForSeconds(): int
    {
        return max(0, (int) ($this->last_report_at ?? $this->starts_at)->diffInSeconds(now()));
    }

    private function hasStaleReport(): bool
    {
        return $this->last_report_at !== null && $this->silentForSeconds() > self::FRESH_REPORT_SECONDS;
    }

    public function state(): string
    {
        return match (true) {
            ! $this->isActive() => $this->phase === self::PHASE_FAILED ? 'failed' : 'ended',
            ! $this->isOn() => 'stopping',
            $this->hasStaleReport() => 'unknown',
            $this->phase === self::PHASE_STOPPING => 'stopping',
            $this->phase !== self::PHASE_LIVE => 'starting',
            $this->isHidden() => 'hidden',
            default => 'on_air',
        };
    }

    public function viewersSee(): string
    {
        if (! $this->isActive()) {
            return $this->reason === self::REASON_SUPERVISOR_LOST ? 'unknown' : 'nothing';
        }

        if ($this->last_report_at === null) {
            return 'nothing';
        }

        if ($this->hasStaleReport()) {
            return 'unknown';
        }

        if (! in_array($this->phase, [self::PHASE_LIVE, self::PHASE_STOPPING], true)) {
            return 'nothing';
        }

        return $this->shown ?? 'unknown';
    }
}
