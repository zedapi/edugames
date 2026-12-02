<?php

namespace App\Support;

/**
 * Allowlist gate for the curated game backgrounds defined in
 * `config('games.backgrounds')`.
 *
 * A background is always referenced by key. Any identifier that arrives from
 * client storage or a query string is untrusted and must pass through
 * {@see self::resolve()} before it is used, so an unknown or attacker-supplied
 * value degrades to the safe default instead of reaching the page. The keys are
 * the single source of truth shared by the boot script, the picker and the CSS.
 */
class GameBackground
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function options(): array
    {
        return (array) config('games.backgrounds.options', []);
    }

    /**
     * The valid identifiers, i.e. the allowlist.
     *
     * @return list<string>
     */
    public static function ids(): array
    {
        return array_map('strval', array_keys(self::options()));
    }

    public static function default(): string
    {
        $default = (string) config('games.backgrounds.default', 'plain');

        return array_key_exists($default, self::options()) ? $default : 'plain';
    }

    /**
     * Validate an untrusted identifier against the allowlist, returning it only
     * when it is a known background and falling back to the default otherwise.
     */
    public static function resolve(?string $id): string
    {
        $id = is_string($id) ? trim($id) : '';

        return array_key_exists($id, self::options()) ? $id : self::default();
    }
}
