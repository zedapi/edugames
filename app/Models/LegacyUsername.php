<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $old_username
 * @property int $user_id
 * @property string $source
 * @property int $matched_slugs
 * @property \Illuminate\Support\Carbon|null $retired_at
 * @property-read User|null $user
 */
class LegacyUsername extends Model
{
    /**
     * First path segments no recovered alias may hold: the ones the legacy site
     * reserved, plus the ones the rewrite owns (`routes/web.php` excluded paths and
     * its single-segment allow-list). A redirect built over either shadows a real
     * prefix, and an excluded one is missed before the `web` group runs.
     */
    public const RESERVED = [
        'admin', 'api', 'game', 'games', 'quiz', 'wheel', 'login', 'logout', 'register',
        'dashboard', 'settings', 'subjects', 'support', 'purchase', 'notifications',
        'create', 'library', 'find-pair', 'true-false', 'grouping-tasks', 'forgot-password',
        'plans', 'haqida', 'aloqa', 'qanday-ishlaydi', 'maxfiylik-siyosati', 'foydalanish-shartlari',
        'storage', 'build', 'assets', 'images', 'css', 'js', 'fonts', 'bimi', 'internal',
        'blog', 'materials', 'lessons', 'search', 'pricing', 'about', 'contact', 'privacy',
        'terms', 'cookies', 'public-offer', 'sitemap', 'sitemap.xml', 'robots.txt',
    ];

    protected $fillable = [
        'old_username',
        'user_id',
        'source',
        'matched_slugs',
        'retired_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'matched_slugs' => 'integer',
            'retired_at' => 'datetime',
        ];
    }

    /**
     * The widest shape the legacy `users.username` column ever held, so a recovered
     * alias stays inside the column it is written to and never carries a path
     * separator or a reserved first segment into the map.
     */
    public static function isRecoverableName(?string $name): bool
    {
        $name = mb_strtolower(trim((string) $name));

        return preg_match('/^[a-z0-9][a-z0-9._-]{2,59}$/', $name) === 1
            && ! in_array($name, self::RESERVED, true);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
