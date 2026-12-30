<?php

namespace App\Support;

use App\Models\ContentSet;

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

    /**
     * @return array<string, list<string>>
     */
    public static function groups(): array
    {
        $groups = [];

        foreach ((array) config('games.backgrounds.groups', []) as $group) {
            $groups[(string) $group] = array_map('strval', array_keys(array_filter(
                self::options(),
                static fn (array $option): bool => ($option['group'] ?? null) === $group,
            )));
        }

        return $groups;
    }

    /**
     * @return array<string, array{wide: string, tall: string}>
     */
    public static function scenes(): array
    {
        $scenes = [];

        foreach (self::options() as $id => $option) {
            if (($option['type'] ?? null) === 'scene') {
                $scenes[$id] = [
                    'wide' => MediaAsset::url($option['wide']),
                    'tall' => MediaAsset::url($option['tall']),
                ];
            }
        }

        return $scenes;
    }

    /**
     * @return array<string, mixed>
     */
    public static function words(string $locale): array
    {
        $say = static fn (string $key): string => (string) trans($key, [], $locale);
        $options = [];

        foreach (self::ids() as $id) {
            $options[$id] = $say('game_background.options.'.$id);
        }

        $options['mix'] = $say('game_background.mix');
        $groups = [];

        foreach (array_keys(self::groups()) as $group) {
            $groups[$group] = $say('game_background.groups.'.$group);
        }

        return [
            'title' => $say('game_background.title'),
            'back' => $say('game_background.back'),
            'close' => $say('game_shell.settings_close'),
            'options' => $options,
            'groups' => $groups,
            'motion' => $say('game_background.motion'),
            'motionSystem' => $say('game_background.motion_system'),
            'motionNone' => $say('game_background.motion_none'),
        ];
    }

    public static function known(mixed $id): ?string
    {
        $id = is_string($id) ? trim($id) : '';

        return $id !== '' && array_key_exists($id, self::options()) ? $id : null;
    }

    /**
     * @return array{id: string, ground: string}|null
     */
    public static function ofSet(ContentSet $set): ?array
    {
        $ground = self::known(data_get($set->config, 'ground'));

        return $ground === null ? null : ['id' => (string) $set->uuid, 'ground' => $ground];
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
