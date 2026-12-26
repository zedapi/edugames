import { PLAYER_COUNTS, measureRoom, offeredCounts } from './panels.js';

const MINUTES = [1, 2, 3, 5];
const DEFAULT_MINUTES = 2;
const NAMES = 4;
const NAME_MAX = 20;
const SOLO = 1;
const SETTLE_MS = 1000;

const isTyped = (node) => node?.matches?.('input[type="text"]') ?? false;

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
    const togetherLine = root.querySelector('[data-mp-together-line]');
    const wanted = readStored(storage, storageKey);
    let players = wanted.count === SOLO ? PLAYER_COUNTS[0] : wanted.count;
    let offered = [];
    let droppedFromMatch = false;
    let heldRoom = null;
    let settleTimer = 0;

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
        if (tooSmallNote) {
            tooSmallNote.hidden = offered.length > 0;
            togetherLine.hidden = ! tooSmallNote.hidden;
        }
        if (smallNote) smallNote.hidden = offered.length === 0 || offered.length === PLAYER_COUNTS.length;

        steps.setPath(together ? ['who', 'match'] : ['who']);
        const focus = root.contains(document.activeElement);
        if (! together && steps.current === 'match') {
            droppedFromMatch = wanted.count !== SOLO;
            steps.go('who', { focus });
        } else if (together && droppedFromMatch) {
            droppedFromMatch = false;
            steps.go('match', { focus });
        }
    }

    function refresh() {
        if (heldRoom !== null) return;
        const next = enabled ? offeredCounts(measureRoom(shell)) : [];
        if (next.join() === offered.join()) return;
        offered = next;
        render();
        onChange();
    }

    function refreshShown() {
        if (root.getClientRects().length > 0) refresh();
    }

    function release() {
        clearTimeout(settleTimer);
        heldRoom = null;
        refreshShown();
    }

    function hold({ target }) {
        if (! isTyped(target)) return;
        clearTimeout(settleTimer);
        heldRoom ??= { width: window.innerWidth, height: window.innerHeight };
    }

    function settleRoom() {
        if (heldRoom === null) {
            refreshShown();
            return;
        }
        clearTimeout(settleTimer);
        if (isTyped(document.activeElement)) return;
        if (window.innerWidth === heldRoom.width && window.innerHeight >= heldRoom.height) release();
        else settleTimer = setTimeout(release, SETTLE_MS);
    }

    names.forEach((input, index) => {
        input.value = wanted.names[index];
    });
    offered = enabled ? offeredCounts(measureRoom(shell)) : [];
    render();

    root.addEventListener('change', ({ target }) => {
        if (target.name === 'mp-mode') droppedFromMatch = false;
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
    document.addEventListener('focusin', hold);
    document.addEventListener('focusout', () => setTimeout(settleRoom, 0));
    window.addEventListener('resize', settleRoom);

    return {
        read,
        refresh,
        open() {
            steps.go(steps.last, { focus: false });
        },
        refuseNames({ count }, isBlocked, message) {
            const blocked = names.filter((input, index) => {
                const refused = index < count && input.value.trim() !== '' && isBlocked(input.value.trim());
                setError(input, refused ? message : '');

                return refused;
            });
            blocked[0]?.focus({ preventScroll: true });
            blocked[0]?.closest('[data-mp-name-row]').scrollIntoView({ block: 'nearest', behavior: 'instant' });

            return blocked.length > 0;
        },
        get placeholders() {
            return names.map((input) => input.placeholder);
        },
    };
}
