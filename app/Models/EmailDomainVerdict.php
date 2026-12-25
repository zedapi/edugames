<?php

namespace App\Models;

use App\Enums\EmailDomainStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $domain
 * @property EmailDomainStatus $verdict
 * @property \Illuminate\Support\Carbon|null $checked_at
 * @property \Illuminate\Support\Carbon|null $last_definite_at
 */
class EmailDomainVerdict extends Model
{
    protected $fillable = [
        'domain',
        'verdict',
        'checked_at',
        'last_definite_at',
    ];

    protected function casts(): array
    {
        return [
            'verdict' => EmailDomainStatus::class,
            'checked_at' => 'datetime',
            'last_definite_at' => 'datetime',
        ];
    }

    public static function normalizeDomain(?string $domain): string
    {
        $domain = strtolower(trim((string) $domain, " \t\n\r\0\x0B."));

        if (Str::isAscii($domain)) {
            return $domain;
        }

        $ascii = idn_to_ascii(
            $domain,
            IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_NONTRANSITIONAL_TO_ASCII,
            INTL_IDNA_VARIANT_UTS46,
        );

        return is_string($ascii) ? trim($ascii, '.') : '';
    }

    public static function domainOf(?string $email): string
    {
        $email = strtolower(trim((string) $email));
        $at = strrpos($email, '@');

        return $at === false ? '' : self::normalizeDomain(substr($email, $at + 1));
    }

    /**
     * The last definite verdict holds: an `unknown` lookup never overwrites it.
     */
    public function recordLookup(EmailDomainStatus $status): void
    {
        $attributes = ['checked_at' => now()];

        if ($status->isDefinite()) {
            $attributes['verdict'] = $status;
            $attributes['last_definite_at'] = now();
        } elseif ($this->last_definite_at === null) {
            $attributes['verdict'] = EmailDomainStatus::Unknown;
        }

        $this->forceFill($attributes)->save();
    }
}
