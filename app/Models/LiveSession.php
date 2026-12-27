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

    public const REASON_SUPERVISOR_LOST = 'supervisor_lost';

    public const REASON_PICTURE_LOST = 'picture_lost';

    public const FRESH_REPORT_SECONDS = 10;

    public const SILENT_AFTER_SECONDS = 60;

    public const LOST_AFTER_MINUTES = 10;

    protected $fillable = [
        'live_channel_id',
        'source',
        'locale',
        'desired',
        'hidden',
        'revision',
        'confirmed_revision',
        'game_revision',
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

    public function isConfirmed(): bool
    {
        return $this->confirmed_revision !== null
            && $this->confirmed_revision >= $this->revision
            && match (true) {
                $this->isHidden() => $this->shown === self::SHOWN_CARD,
                $this->isResumed() && $this->phase === self::PHASE_LIVE => $this->game_revision === $this->revision,
                default => true,
            };
    }

    public function confirm(int $revision, ?string $shown): void
    {
        if ($revision < (int) $this->confirmed_revision) {
            return;
        }

        $this->confirmed_revision = $revision;
        $this->shown = $shown;

        if ($shown === self::SHOWN_GAME) {
            $this->game_revision = $revision;
        }
    }

    private function isResumed(): bool
    {
        return $this->isOn() && ! $this->isHidden() && $this->revision > 1;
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
