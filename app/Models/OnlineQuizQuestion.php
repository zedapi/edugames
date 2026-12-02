<?php

namespace App\Models;

use App\Support\Localization;
use App\Support\MediaAssetUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class OnlineQuizQuestion extends Model
{
    protected $table = 'online_quiz_questions';

    public const BLANK_CHARACTERS = [
        "\u{0020}", "\u{0009}", "\u{000A}", "\u{000B}", "\u{000C}", "\u{000D}", "\u{00A0}", "\u{1680}",
        "\u{2000}", "\u{2001}", "\u{2002}", "\u{2003}", "\u{2004}", "\u{2005}", "\u{2006}",
        "\u{2007}", "\u{2008}", "\u{2009}", "\u{200A}", "\u{2028}", "\u{2029}", "\u{202F}",
        "\u{205F}", "\u{3000}", "\u{FEFF}",
    ];

    private const OPTION_FIELDS = ['option_a', 'option_b', 'option_c', 'option_d'];

    protected $fillable = [
        'subject_id',
        'image_media_id',
        'question_text',
        'option_a',
        'option_b',
        'option_c',
        'option_d',
        'correct_option',
        'time_limit_sec',
        'points',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'image_media_id' => 'integer',
            'correct_option' => 'integer',
            'time_limit_sec' => 'integer',
            'points' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        $forget = static fn (self $question) => MediaAsset::forgetQuestionImageReference(
            $question->getOriginal('image_media_id'),
            $question->image_media_id,
        );

        static::saved($forget);
        static::deleted($forget);
    }

    public function subject()
    {
        return $this->belongsTo(OnlineQuizSubject::class, 'subject_id');
    }

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function imageMedia(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'image_media_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePlayable(Builder $query): Builder
    {
        $grammar = $query->getQuery()->getGrammar();
        $filled = static function (string $column) use ($grammar, $query): string {
            $value = 'COALESCE('.$grammar->wrap($query->qualifyColumn($column)).", '')";
            $blankLength = implode(' + ', array_map(
                static fn (string $character): string => '(LENGTH('.$value.') - LENGTH(REPLACE('.$value.", '".$character."', '')))",
                self::BLANK_CHARACTERS,
            ));

            return 'CASE WHEN '.$blankLength.' < LENGTH('.$value.') THEN 1 ELSE 0 END';
        };
        $correct = $grammar->wrap($query->qualifyColumn('correct_option'));

        return $query
            ->whereRaw('(CASE '.$correct.' WHEN 0 THEN '.$filled('option_a').' WHEN 1 THEN '.$filled('option_b').' WHEN 2 THEN '.$filled('option_c').' ELSE '.$filled('option_d').' END) = 1')
            ->whereRaw('('.$filled('option_a').' + '.$filled('option_b').' + '.$filled('option_c').' + '.$filled('option_d').') >= 2');
    }

    /**
     * @param  array<string, mixed>  $question
     */
    public static function isPlayableRow(array $question): bool
    {
        $correct = $question['correct_option'] ?? null;

        if (! is_numeric($correct)) {
            return false;
        }

        $filled = array_map(
            static fn (string $field): bool => str_replace(self::BLANK_CHARACTERS, '', (string) ($question[$field] ?? '')) !== '',
            self::OPTION_FIELDS,
        );

        return count(array_filter($filled)) >= 2 && $filled[min(3, max(0, (int) $correct))];
    }

    public function getImageUrlAttribute(): ?string
    {
        if (! $this->image_media_id) {
            return null;
        }

        $media = $this->imageMedia;
        $path = trim((string) ($media?->path ?? ''));

        if (! $media || ! $media->exists || $path === '') {
            return null;
        }

        if (! MediaAssetUrl::isCdnBacked($media) && ! Storage::disk($media->disk ?: 'local')->exists($path)) {
            return null;
        }

        return MediaAssetUrl::image(
            $media,
            Localization::contentLocaleFor($this->subject?->language),
        );
    }
}
