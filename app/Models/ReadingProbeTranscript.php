<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReadingProbeTranscript extends Model
{
    protected $fillable = [
        'reading_probe_id',
        'text',
    ];

    public function probe(): BelongsTo
    {
        return $this->belongsTo(ReadingProbe::class, 'reading_probe_id');
    }
}
