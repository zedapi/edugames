import { PLAYER_COUNTS, measureRoom, offeredCounts } from './panels.js';

const MINUTES = [1, 2, 3, 5];
const DEFAULT_MINUTES = 2;
const NAMES = 4;
const NAME_MAX = 20;
const SOLO = 1;

export function normalizeSelection(raw) {
    const source = raw && typeof raw === 'object' ? raw : {};
    const minutes = Number(source.minutes);

    return {
        count: PLAYER_COUNTS.includes(Number(source.count)) ? Number(source.count) : SOLO,
        minutes: MINUTES.includes(minutes) ? minutes : DEFAULT_MINUTES,
        names: Array.from({ length: NAMES }, (_, index) => (
            Array.isArray(source.names) && typeof source.names[index] === 'string' ? source.names[index].slice(0, NAME_MAX) : ''
        )),
    };
}

export function settleCount(count, offered) {
    if (count === SOLO || offered.length === 0) return SOLO;

    return offered.filter((option) => option <= count).at(-1) ?? offered[0];
}

function readStored(storage, key) {
    try {
        return normalizeSelection(JSON.parse(storage.getItem(key) || 'null'));
    } catch {
        return normalizeSelection(null);
    }
}

export function initBoardsSetup({ root, shell, steps, storageKey, enabled, storage = window.localStorage, onChange = () => {} }) {
    const inputs = (name) => Array.from(root.querySelectorAll(`input[name="${name}"]`));
    const modes = inputs('mp-mode');
    const counts = inputs('mp-count');
    const minutes = inputs('mp-minutes');
    const names = Array.from(root.querySelectorAll('input[data-mp-name]'));
    const smallNote = root.querySelector('[data-mp-small]');
    const tooSmallNote = root.querySelector('[data-mp-too-small]');
    const wanted = readStored(storage, storageKey);
    let players = wanted.count === SOLO ? PLAYER_COUNTS[0] : wanted.count;
    let offered = [];

    const read = () => ({ ...wanted, names: [...wanted.names], count: settleCount(wanted.count, offered) });

    function persist() {
        try {
            storage.setItem(storageKey, JSON.stringify(wanted));
        } catch {}
    }

    function setError(input, message = '') {
        const error = input.closest('[data-mp-name-row]')?.querySelector('[data-mp-name-error]');
        if (error) {
            error.textContent = message;
            error.hidden = message === '';
        }
        if (message === '') input.removeAttribute('aria-invalid');
        else input.setAttribute('aria-invalid', 'true');
    }

    function render() {
        const { count } = read();
        const together = count !== SOLO;
        const shown = settleCount(players, offered);

        modes.forEach((input) => {
            const solo = input.value === 'solo';
            input.checked = solo !== together;
            input.disabled = ! solo && offered.length === 0;
        });
        counts.forEach((input) => {
            input.checked = Number(input.value) === shown;
            input.disabled = ! offered.includes(Number(input.value));
        });
        minutes.forEach((input) => {
            input.checked = Number(input.value) === wanted.minutes;
        });
        names.forEach((input, index) => {
            const row = input.closest('[data-mp-name-row]');
            if (row) row.hidden = index >= shown;
        });
        if (tooSmallNote) tooSmallNote.hidden = offered.length > 0;
        if (smallNote) smallNote.hidden = offered.length === 0 || offered.length === PLAYER_COUNTS.length;

        steps.setPath(together ? ['who', 'match'] : ['who']);
        if (! together && steps.current === 'match') steps.go('who', { focus: root.contains(document.activeElement) });
    }

    function refresh() {
        const next = enabled ? offeredCounts(measureRoom(shell)) : [];
        if (next.join() === offered.join()) return;
        offered = next;
        render();
        onChange();
    }

    function refreshWhenFree() {
        if (root.getClientRects().length > 0 && ! names.includes(document.activeElement)) refresh();
    }

    names.forEach((input, index) => {
        input.value = wanted.names[index];
    });
    offered = enabled ? offeredCounts(measureRoom(shell)) : [];
    render();

    root.addEventListener('change', ({ target }) => {
        if (target.name === 'mp-mode') wanted.count = target.value === 'solo' ? SOLO : players;
        else if (target.name === 'mp-count') wanted.count = players = Number(target.value);
        else if (target.name === 'mp-minutes') wanted.minutes = Number(target.value);
        else return;
        persist();
        render();
        onChange();
    });
    root.addEventListener('input', ({ target }) => {
        const index = names.indexOf(target);
        if (index === -1) return;
        wanted.names[index] = target.value.slice(0, NAME_MAX);
        setError(target);
        persist();
    });
    root.addEventListener('focusout', () => window.setTimeout(refreshWhenFree, 0));
    window.addEventListener('resize', refreshWhenFree);

    return {
        read,
        refresh,
        open() {
            steps.go(steps.last, { focus: false });
        },
        refuseNames(isBlocked, message) {
            const { count } = read();
            const blocked = names.filter((input, index) => {
                const refused = index < count && input.value.trim() !== '' && isBlocked(input.value.trim());
                setError(input, refused ? message : '');

                return refused;
            });
            blocked[0]?.focus();

            return blocked.length > 0;
        },
        get placeholders() {
            return names.map((input) => input.placeholder);
        },
    };
}
