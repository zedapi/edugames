const DEADLINE_MS = 8000;
const badWordRequests = new Map();

const INVISIBLE = /[\p{C}\u2800\u3164\uFFA0\u115F\u1160\u034F\u17B4\u17B5\uFE00-\uFE0F\u180B-\u180F\u{E0100}-\u{E01EF}]+/gu;

function normalizeForFilter(value) {
    const spaced = String(value ?? '')
        .replace(/[\t\n\v\f\r]+/g, ' ')
        .normalize('NFKC')
        .replace(INVISIBLE, '')
        .toLowerCase()
        .replace(/[^\p{L}\p{N}]+/gu, ' ')
        .replace(/\s+/g, ' ')
        .trim();

    return { spaced, compact: spaced.replace(/ /g, '') };
}

function badWordEntries(payload) {
    if (!Array.isArray(payload)) {
        return [];
    }

    return payload
        .map((item) => {
            const entry = item && typeof item === 'object' ? item : { word: item };

            return { word: String(entry.word || '').trim(), inside: entry.inside === true };
        })
        .filter((entry) => entry.word !== '');
}

export function containsBadWord(name, entries) {
    if (!Array.isArray(entries) || entries.length === 0) {
        return false;
    }

    const normalized = normalizeForFilter(name);

    if (!normalized.compact) {
        return false;
    }

    return entries.some((entry) => {
        const listed = entry && typeof entry === 'object' ? entry : { word: entry };
        const bad = normalizeForFilter(listed.word);

        if (!bad.compact) {
            return false;
        }

        if (listed.inside === true) {
            return normalized.compact.includes(bad.compact);
        }

        return ` ${normalized.spaced} `.includes(` ${bad.spaced} `);
    });
}

async function fetchBadWords(url) {
    const controller = typeof AbortController === 'function' ? new AbortController() : null;
    const timer = controller ? setTimeout(() => controller.abort(), DEADLINE_MS) : null;

    try {
        const response = await fetch(url, {
            cache: 'no-store',
            credentials: 'same-origin',
            signal: controller?.signal,
        });

        return badWordEntries(response.ok ? await response.json() : null);
    } catch {
        return [];
    } finally {
        if (timer !== null) {
            clearTimeout(timer);
        }
    }
}

export function loadBadWords(url) {
    if (!badWordRequests.has(url)) {
        badWordRequests.set(url, fetchBadWords(url));
    }

    return badWordRequests.get(url);
}
