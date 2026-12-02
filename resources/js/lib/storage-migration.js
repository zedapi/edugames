/**
 * Browser storage keys were renamed to the `edugames:<area>:<name>` scheme.
 * Reading through this helper keeps a value saved under the previous key
 * reachable, and moves it across on first read so the fallback stops being
 * hit. Remove the legacy names once the rename has been live long enough that
 * no active browser can still hold them.
 */

const LEGACY_KEYS = {
    'edugames:theme': ['theme'],
    'edugames:cookie-consent': ['edugames.cookieConsent'],
    'edugames:builder:game-content:draft': ['edugames.games.contentBuilder.v1'],
};

function legacyNamesFor(key) {
    if (LEGACY_KEYS[key]) {
        return LEGACY_KEYS[key];
    }

    // Builder drafts are per game and per edited set, so their legacy names are
    // derived rather than listed: edugames:builder:<game>:draft[:edit:<uuid>]
    // came from edugames.games.contentBuilder.<game>.v1[.edit.<uuid>], with
    // jeopardy on its own prefix.
    const builder = /^edugames:builder:([a-z_]+):draft(?::edit:(.+))?$/.exec(key);

    if (!builder) {
        return [];
    }

    const [, game, uuid] = builder;
    const base =
        game === 'jeopardy'
            ? 'edugames.games.jeopardyBuilder.v1'
            : `edugames.games.contentBuilder.${game}.v1`;

    return [uuid ? `${base}.edit.${uuid}` : base];
}

/**
 * Reads `key`, falling back to any legacy name and migrating the value across.
 * Never throws: storage can be unavailable (private mode, blocked cookies).
 */
export function readMigrated(key, storage = window.localStorage) {
    if (!storage || !key) {
        return null;
    }

    try {
        const current = storage.getItem(key);

        if (current !== null) {
            return current;
        }

        for (const legacyKey of legacyNamesFor(key)) {
            const legacy = storage.getItem(legacyKey);

            if (legacy !== null) {
                storage.setItem(key, legacy);
                storage.removeItem(legacyKey);

                return legacy;
            }
        }
    } catch {
        return null;
    }

    return null;
}
