<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $label
 * @property string $ingest_url
 * @property string|null $stream_key
 * @property string|null $watch_url
 * @property int|null $updated_by
 */
class LiveChannel extends Model
{
    protected $fillable = [
        'label',
        'ingest_url',
        'stream_key',
        'watch_url',
        'updated_by',
    ];

    protected $hidden = [
        'stream_key',
    ];

    protected function casts(): array
    {
        return [
            'stream_key' => 'encrypted',
            'updated_by' => 'integer',
        ];
    }

    public function readableStreamKey(): ?string
    {
        try {
            return filled($this->stream_key) ? $this->stream_key : null;
        } catch (DecryptException) {
            return null;
        }
    }

    public function hasStreamKey(): bool
    {
        return $this->readableStreamKey() !== null;
    }

    public function streamKeyEnding(): ?string
    {
        $key = $this->readableStreamKey();

        return $key === null ? null : substr($key, -4);
    }

    public function originalIsEquivalent($key): bool
    {
        if ($key !== 'stream_key') {
            return parent::originalIsEquivalent($key);
        }

        return array_key_exists($key, $this->original)
            && ($this->attributes[$key] ?? null) === $this->original[$key];
    }
}
