<?php

namespace App\Models;

use App\Support\Localization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

/**
 * @property string $legacy_path
 * @property string $target_path
 * @property int $status_code
 * @property string $source
 * @property \Illuminate\Support\Carbon|null $retired_at
 */
class LegacyRedirect extends Model
{
    /**
     * The only statuses the read site will emit. A row carrying anything else is
     * refused rather than handed to `redirect()->to()`, which throws for a
     * non-redirect code — inside the exception renderer that calls it.
     */
    public const ALLOWED_STATUS_CODES = [301, 302, 307, 308];

    /** Matches the `legacy_path` column width; the generator drops anything longer. */
    public const MAX_PATH_LENGTH = 191;

    /** Which map group produced a row. */
    public const SOURCES = ['static', 'game', 'game-demo', 'game-deferred', 'set', 'set-renamed'];

    /** Sources whose page exists in every site locale, unlike a content set. */
    public const LOCALE_NEUTRAL_SOURCES = ['static', 'game', 'game-demo', 'game-deferred'];

    protected $fillable = [
        'legacy_path',
        'target_path',
        'status_code',
        'source',
        'retired_at',
    ];

    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
            'retired_at' => 'datetime',
        ];
    }

    /**
     * Both the map generator and the request-time lookup key on this form, so a
     * trailing slash or the legacy sitemap's mixed-case usernames still match.
     */
    public static function normalizePath(?string $path): string
    {
        $trimmed = trim(mb_strtolower(trim((string) $path)), '/');

        return $trimmed === '' ? '' : '/'.$trimmed;
    }

    /**
     * A target is only ever served when it is a same-origin absolute path. A
     * protocol-relative or absolute URL reaches `Location` verbatim, so this
     * boundary refuses one regardless of which writer produced the row.
     */
    public static function isSafeTarget(?string $target): bool
    {
        $target = (string) $target;

        // A browser normalizes a backslash to a slash before resolving, so `/\host`
        // leaves this origin exactly as `//host` would.
        return str_starts_with($target, '/')
            && ! str_starts_with($target, '//')
            && ! str_starts_with($target, '/\\');
    }

    /**
     * The lookup runs only after the router matched nothing, so a database
     * failure must degrade to the 404 the request was already heading for.
     */
    public static function resolve(?string $path): ?self
    {
        $normalized = self::normalizePath($path);

        if ($normalized === '' || mb_strlen($normalized) > self::MAX_PATH_LENGTH) {
            return null;
        }

        try {
            $redirect = self::query()
                ->where('legacy_path', $normalized)
                ->whereNull('retired_at')
                ->first();
        } catch (QueryException $exception) {
            report($exception);

            return null;
        }

        if ($redirect === null) {
            return null;
        }

        if (! self::isSafeTarget($redirect->target_path)) {
            return null;
        }

        return in_array($redirect->status_code, self::ALLOWED_STATUS_CODES, true) ? $redirect : null;
    }

    public function isLocaleNeutral(): bool
    {
        return in_array($this->source, self::LOCALE_NEUTRAL_SOURCES, true);
    }

    public function targetFor(Request $request): string
    {
        $segments = explode('/', $this->target_path, 3);
        $stored = $segments[1] ?? '';

        if (! $this->isLocaleNeutral() || ! Localization::isEnabled($stored)) {
            return $this->target_path;
        }

        $locale = self::visitorLocale($request, Localization::siteDefaultLocale());

        return '/'.$locale.substr($this->target_path, strlen('/'.$stored));
    }

    /** A browser asking only for unsupported languages is abroad, so it gets English. */
    private static function visitorLocale(Request $request, string $default): string
    {
        $languages = $request->getLanguages();

        foreach ($languages as $language) {
            $locale = Localization::normalize($language);

            if (Localization::isEnabled($locale)) {
                return (string) $locale;
            }
        }

        return $languages !== [] && Localization::isEnabled('en') ? 'en' : $default;
    }
}
