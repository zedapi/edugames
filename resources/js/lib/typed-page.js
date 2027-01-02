const PREFIX = 'edugames:typed:';
const TEMPORARY_MEDIA_MAX_AGE_MS = 1000 * 60 * 60 * 24;

const comparable = (value) => JSON.stringify(value, (_, entry) => (['string', 'number', 'boolean'].includes(typeof entry)
    ? String(entry).replace(/\p{Cf}/gu, '').replace(/['`´‘’ʻʼ]/gu, "'").replace(/\s+/gu, ' ').trim()
    : entry));

const sessionStorageOf = (win) => {
    try {
        return win.sessionStorage;
    } catch (_) {
        return null;
    }
};

const storedPage = (storage, key) => {
    try {
        const kept = JSON.parse(storage.getItem(key));

        return kept && typeof kept.revision === 'string' && kept.state ? kept : null;
    } catch (_) {
        return null;
    }
};

const storePage = (storage, key, page) => {
    try {
        storage.removeItem(key);
        storage.setItem(key, page);
    } catch (_) {
        try {
            Object.keys(storage).filter((name) => name.startsWith(PREFIX)).forEach((name) => storage.removeItem(name));
            storage.setItem(key, page);
        } catch (_) {
            return;
        }
    }
};

export const keepTypedPage = ({ root, read, write, essence, sending }, { win = globalThis.window } = {}) => {
    const field = root?.querySelector?.('[name="revision"]');
    const storage = sessionStorageOf(win);
    if (!field || !storage) {
        return;
    }

    const returned = field.dataset.returned;
    const rendered = JSON.stringify(read());
    const entry = win.history.state?.typedPage || win.crypto?.randomUUID?.() || `${Date.now()}-${Math.random()}`;
    const key = `${PREFIX}${entry}`;
    const kept = returned === undefined ? storedPage(storage, key) : null;

    win.history.replaceState({ ...win.history.state, typedPage: entry }, '');

    if (kept && (kept.revision === field.value || comparable(essence(kept.state)) !== comparable(essence(read())))) {
        write(kept.state, { spent: Date.now() - Number(kept.at) > TEMPORARY_MEDIA_MAX_AGE_MS });
        root.querySelectorAll('[name="revision"], [name="draft_revision"]').forEach((input) => {
            input.value = kept.revision;
        });
    }

    let sent = false;
    const keep = () => {
        const state = read();
        sent = sending();

        if (returned === undefined && JSON.stringify(state) === rendered) {
            storage.removeItem(key);

            return;
        }

        storePage(storage, key, JSON.stringify({ at: Date.now(), revision: returned ?? field.value, state }));
    };

    win.addEventListener('pagehide', keep);
    win.document.addEventListener('visibilitychange', () => {
        if (win.document.visibilityState === 'hidden') {
            keep();
        }
    });
    win.addEventListener('pageshow', (event) => {
        if (event.persisted && sent) {
            win.location.reload();
        }
    });
};
