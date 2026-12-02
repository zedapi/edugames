<?php

namespace App\Models;

use App\Support\LegalDocuments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * @property int $id
 * @property string $document
 * @property string $version
 * @property \Illuminate\Support\Carbon $effective_at
 * @property \Illuminate\Support\Carbon $published_at
 * @property bool $material_change
 * @property bool $requires_reacceptance
 * @property array<string, string>|null $change_summary
 * @property array<string, mixed> $content
 * @property string $content_hash
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class LegalDocumentVersion extends Model
{
    protected $fillable = [
        'document',
        'version',
        'effective_at',
        'published_at',
        'material_change',
        'requires_reacceptance',
        'change_summary',
        'content',
        'content_hash',
    ];

    protected function casts(): array
    {
        return [
            'effective_at' => 'datetime',
            'published_at' => 'datetime',
            'material_change' => 'boolean',
            'requires_reacceptance' => 'boolean',
            'change_summary' => 'array',
            'content' => 'array',
        ];
    }

    public function scopeForDocument(Builder $query, string $document): Builder
    {
        return $query->where('document', $document);
    }

    /**
     * Newest first, with `id` closing the order so two versions that share an effective
     * date can never swap places between two reads of the same list.
     */
    public function scopeArchiveOrder(Builder $query): Builder
    {
        return $query
            ->orderByDesc('effective_at')
            ->orderByDesc('published_at')
            ->orderByDesc('id');
    }

    /**
     * The archive index and the change list need every column except the snapshot, which
     * is the only large one; selecting it for a list reads the whole published text per row.
     */
    public function scopeWithoutSnapshot(Builder $query): Builder
    {
        return $query->select([
            'id',
            'document',
            'version',
            'effective_at',
            'published_at',
            'material_change',
            'requires_reacceptance',
            'change_summary',
            'content_hash',
            'created_at',
            'updated_at',
        ]);
    }

    /**
     * A row without a publication date is not something a reader may be shown as published,
     * whoever wrote it; the method is named for what it returns and tests for it. `$withSnapshot`
     * is false for a caller that only compares the digest: the snapshot is the one large column,
     * and every acceptance reads one row per consent document inside the account's transaction.
     */
    public static function publishedVersion(string $document, string $version, bool $withSnapshot = true): ?self
    {
        if ($document === '' || $version === '') {
            return null;
        }

        $query = self::query()
            ->forDocument($document)
            ->where('version', $version)
            ->whereNotNull('published_at');

        return ($withSnapshot ? $query : $query->withoutSnapshot())->first();
    }

    /**
     * `config/legal.php` names the current version; the table records what was published.
     * The row is resolved by that version string and never by "the newest row", so an
     * archive that is behind the config reads as missing instead of as current.
     */
    public static function current(string $document): ?self
    {
        return self::publishedVersion($document, LegalDocuments::version($document));
    }

    public function hasSnapshot(): bool
    {
        return array_key_exists('content', $this->attributes);
    }

    /**
     * A column `scopeWithoutSnapshot()` never selected reads back as `null`, which is the
     * same answer as a locale the snapshot does not hold; an unloaded row is refused instead,
     * so a list read can never be rendered as "this version has no text in your language".
     *
     * @return array<string, mixed>|null
     */
    public function contentFor(string $locale): ?array
    {
        if (! $this->hasSnapshot()) {
            throw new RuntimeException('The snapshot column was not selected on this row; read it without scopeWithoutSnapshot().');
        }

        $content = $this->content[$locale] ?? null;

        return is_array($content) ? $content : null;
    }

    public function summaryFor(string $locale): ?string
    {
        $summary = $this->change_summary[$locale] ?? null;

        return is_string($summary) && $summary !== '' ? $summary : null;
    }

    public function matchesHash(string $contentHash): bool
    {
        return $contentHash !== '' && hash_equals($this->content_hash, $contentHash);
    }
}
