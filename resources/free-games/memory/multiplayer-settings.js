import { clampPlayers, fitsPlayers } from './core.js';

export const MP_STORAGE_KEY = 'edugames:free-games:memory:multiplayer';
export const MP_COUNTS = [1, 2, 3, 4];
export const MP_MINUTES = [1, 2, 3, 5];
export const MP_NAME_MAX = 20;
export const MP_SMALL_WIDTH = 640;
export const MP_SMALL_HEIGHT = 480;

export function isSmallScreen(width, height) {
    return width < MP_SMALL_WIDTH || height < MP_SMALL_HEIGHT;
}

export function normalizeSelection(raw) {
    const source = raw && typeof raw === 'object' ? raw : {};
    const count = MP_COUNTS.includes(Number(source.count)) ? Number(source.count) : 1;
    const minutes = MP_MINUTES.includes(Number(source.minutes)) ? Number(source.minutes) : 2;
    const names = Array.from({ length: MP_COUNTS.length }, (_, index) => (
        Array.isArray(source.names) && typeof source.names[index] === 'string'
            ? source.names[index].slice(0, MP_NAME_MAX)
            : ''
    ));

    return { count, minutes, names };
}

function readStored(storage) {
    try {
        return normalizeSelection(JSON.parse(storage.getItem(MP_STORAGE_KEY) || 'null'));
    } catch (error) {
        return normalizeSelection(null);
    }
}

export function initMultiplayerSettings({ root, storage = window.localStorage, onChange = () => {} }) {
    const countInputs = Array.from(root.querySelectorAll('input[name="mp-count"]'));
    const minutesInputs = Array.from(root.querySelectorAll('input[name="mp-minutes"]'));
    const nameInputs = Array.from(root.querySelectorAll('input[data-mp-name]'));
    const durationSection = root.querySelector('[data-mp-duration]');
    const namesSection = root.querySelector('[data-mp-names]');
    const hintNode = root.querySelector('[data-mp-hint]');
    const smallNode = root.querySelector('[data-mp-small]');
    const tooSmallNode = root.querySelector('[data-mp-too-small]');
    const saved = readStored(storage);
    let small = false;
    let viewport = { width: window.innerWidth, height: window.innerHeight };

    function checkedValue(inputs) {
        const input = inputs.find((item) => item.checked);
        return input ? Number(input.value) : 0;
    }

    function check(inputs, value) {
        inputs.forEach((input) => {
            input.checked = Number(input.value) === value;
        });
    }

    function read() {
        const selection = normalizeSelection({
            count: checkedValue(countInputs),
            minutes: checkedValue(minutesInputs),
            names: nameInputs.map((input) => input.value),
        });

        selection.count = clampPlayers(selection.count, viewport.width, viewport.height);
        if (small && selection.count > 2) selection.count = 2;

        return selection;
    }

    function persist() {
        const selection = normalizeSelection({
            count: checkedValue(countInputs),
            minutes: checkedValue(minutesInputs),
            names: nameInputs.map((input) => input.value),
        });

        try {
            storage.setItem(MP_STORAGE_KEY, JSON.stringify(selection));
        } catch (error) {
            return;
        }
    }

    function render() {
        const { count } = read();
        const multi = count >= 2;

        countInputs.forEach((input) => {
            const value = Number(input.value);
            input.disabled = (small && value > 2) || !fitsPlayers(value, viewport.width, viewport.height);
            input.closest('label')?.classList.toggle('is-disabled', input.disabled);
        });

        const chosen = checkedValue(countInputs);
        const limited = Math.min(chosen, small ? 2 : 4);
        const settled = clampPlayers(limited, viewport.width, viewport.height);
        if (settled !== chosen) check(countInputs, settled);

        if (durationSection) durationSection.hidden = !multi;
        if (namesSection) namesSection.hidden = !multi;
        if (hintNode) hintNode.hidden = !multi;
        const offersMulti = countInputs.some((input) => Number(input.value) > 1 && !input.disabled);
        const tooSmall = countInputs.length > 0 && !offersMulti;
        if (tooSmallNode) tooSmallNode.hidden = !tooSmall;
        if (smallNode) smallNode.hidden = tooSmall || !countInputs.some((input) => input.disabled);

        nameInputs.forEach((input, index) => {
            const row = input.closest('[data-mp-name-row]');
            if (row) row.hidden = index >= count;
        });
    }

    function evaluateScreen() {
        const next = { width: window.innerWidth, height: window.innerHeight };
        const nextSmall = isSmallScreen(next.width, next.height);
        if (nextSmall === small && next.width === viewport.width && next.height === viewport.height) return;
        small = nextSmall;
        viewport = next;
        render();
        onChange(read());
    }

    check(countInputs, saved.count);
    check(minutesInputs, saved.minutes);
    nameInputs.forEach((input, index) => {
        input.value = saved.names[index];
    });

    small = isSmallScreen(window.innerWidth, window.innerHeight);
    render();

    root.addEventListener('change', (event) => {
        if (!(event.target instanceof HTMLInputElement) || !event.target.name.startsWith('mp-')) return;
        render();
        persist();
        onChange(read());
    });
    root.addEventListener('input', (event) => {
        if (event.target instanceof HTMLInputElement && event.target.hasAttribute('data-mp-name')) persist();
    });
    window.addEventListener('resize', evaluateScreen);
    window.addEventListener('orientationchange', evaluateScreen);

    return { read };
}
