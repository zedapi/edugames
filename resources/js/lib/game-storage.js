/**
 * Per-set play state (jeopardy scores, opened tickets) is keyed by set, so a
 * teacher who opens many sets slowly fills localStorage with entries they will
 * never look at again. Each writer stamps its payload and asks for a prune, so
 * only the most recently used sets survive.
 */

const DEFAULT_KEEP = 5;

export const stampedPayload = (payload) => ({
    ...payload,
    savedAt: Date.now(),
});

export const pruneNamespacedKeys = (prefix, keep = DEFAULT_KEEP, currentKey = '') => {
    try {
        const entries = [];

        for (let index = 0; index < window.localStorage.length; index += 1) {
            const key = window.localStorage.key(index);

            if (typeof key !== 'string' || !key.startsWith(prefix)) {
                continue;
            }

            let savedAt = 0;

            try {
                savedAt = Number(JSON.parse(window.localStorage.getItem(key))?.savedAt) || 0;
            } catch (error) {
                savedAt = 0;
            }

            entries.push({ key, savedAt });
        }

        if (entries.length <= keep) {
            return;
        }

        entries
            .sort((a, b) => b.savedAt - a.savedAt)
            .slice(keep)
            .filter((entry) => entry.key !== currentKey)
            .forEach((entry) => window.localStorage.removeItem(entry.key));
    } catch (error) {
        // A quota or privacy-mode error must never break the game loop.
    }
};
