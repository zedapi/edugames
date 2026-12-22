<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property string $public_id
 * @property int $reading_passage_id
 * @property int $user_id
 * @property string|null $reader_name
 * @property int $words_read
 * @property int $errors_count
 * @property int $correct_count
 * @property int $elapsed_seconds
 * @property int $wcpm
 * @property int $accuracy
 * @property array<int, array<string, mixed>> $marks
 * @property string $marking_mode
 * @property string|null $speech_request_id
 * @property \Illuminate\Support\Carbon $started_at
 * @property \Illuminate\Support\Carbon $submitted_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read ReadingPassage|null $passage
 * @property-read ReadingProbeTranscript|null $transcript
 */
class ReadingProbe extends Model
{
    protected $fillable = [
        'public_id',
        'reading_passage_id',
        'user_id',
        'reader_name',
        'words_read',
        'errors_count',
        'correct_count',
        'elapsed_seconds',
        'wcpm',
        'accuracy',
        'marks',
        'marking_mode',
        'speech_request_id',
        'started_at',
        'submitted_at',
    ];

    protected function casts(): array
    {
        return [
            'words_read' => 'integer',
            'errors_count' => 'integer',
            'correct_count' => 'integer',
            'elapsed_seconds' => 'integer',
            'wcpm' => 'integer',
            'accuracy' => 'integer',
            'marks' => 'array',
            'started_at' => 'datetime',
            'submitted_at' => 'datetime',
        ];
    }

    /**
     * @return HasOne<ReadingProbeTranscript, $this>
     */
    public function transcript(): HasOne
    {
        return $this->hasOne(ReadingProbeTranscript::class, 'reading_probe_id');
    }

    /**
     * @return BelongsTo<ReadingPassage, $this>
     */
    public function passage(): BelongsTo
    {
        return $this->belongsTo(ReadingPassage::class, 'reading_passage_id');
    }
}
