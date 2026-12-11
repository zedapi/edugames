<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SearchDocument extends Model
{
    public const VISIBILITY_PUBLIC = 'public';

    public const VISIBILITY_OWNER = 'owner';

    protected $fillable = [
        'document_key',
        'searchable_type',
        'searchable_id',
        'owner_id',
        'locale',
        'category',
        'visibility',
        'status',
        'title',
        'description',
        'keywords',
        'search_blob',
        'search_title',
        'image_url',
        'url',
        'icon',
        'weight',
        'popularity',
        'published_at',
        'source_updated_at',
    ];

    protected function casts(): array
    {
        return [
            'searchable_id' => 'integer',
            'owner_id' => 'integer',
            'weight' => 'integer',
            'popularity' => 'integer',
            'published_at' => 'datetime',
            'source_updated_at' => 'datetime',
        ];
    }
}
