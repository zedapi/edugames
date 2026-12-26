import { MAX_RODS, createInteractiveAbacus, groupDigits, mostRods } from './abacus.js';

const ABACUS_RODS_KEY = 'edugames:free-games:mental-arithmetic:abacus-rods';
const ABACUS_WIDE_QUERY = '(min-width: 768px)';
const LEAST_BOARD_PX = 196;
const LEAST_BOARD_WITH_DIGITS_PX = 220;
const FIRST_RODS = Object.freeze({ narrow: 5, wide: 9 });

function readStoredRods() {
    try {
        const rods = Number(localStorage.getItem(ABACUS_RODS_KEY));

        return Number.isInteger(rods) && rods >= 1 && rods <= MAX_RODS ? rods : null;
    } catch (e) {
        return null;
    }
}

function storeRods(rods) {
    try {
        localStorage.setItem(ABACUS_RODS_KEY, String(rods));
    } catch (e) { /* ignore */ }
}

function firstRods() {
    return window.matchMedia?.(ABACUS_WIDE_QUERY).matches ? FIRST_RODS.wide : FIRST_RODS.narrow;
}

export function rodsToShow({ wanted, most, value }) {
    return Math.max(Math.min(wanted, most), value > 0 ? String(value).length : 1);
}

export function createAbacusScreen(names) {
    const part = (id) => document.getElementById(`ma-abacus-${id}`);
    const panel = part('panel');
    const board = part('board');
    const total = part('total');
    const spoken = part('spoken');
    const clearButton = part('clear');
    const removeButton = part('rod-remove');
    const addButton = part('rod-add');
    const count = part('rod-count');
    let abacus = null;
    let wanted = 0;
    let most = MAX_RODS;
    let announced = 0;

    const setOff = (button, off) => button?.setAttribute('aria-disabled', off ? 'true' : 'false');
    const isOff = (button) => button.getAttribute('aria-disabled') === 'true';

    function render() {
        const value = abacus.getValue();
        const rods = abacus.rods;
        const digits = groupDigits(value);
        if (total) total.textContent = digits;
        panel.style.setProperty('--ma-total-chars', String(digits.length));
        if (count) count.textContent = String(rods);
        setOff(clearButton, value === 0);
        setOff(removeButton, rods <= 1);
        setOff(addButton, rods >= most);
    }

    function announce(value) {
        if (!spoken || value === announced) return;
        announced = value;
        spoken.textContent = names.total(value);
    }

    function room() {
        const style = window.getComputedStyle(panel);
        const beside = style.getPropertyValue('--ma-abacus-beside').trim() === '1';
        const inner = panel.clientHeight - (parseFloat(style.paddingTop) || 0) - (parseFloat(style.paddingBottom) || 0);
        const others = [...panel.children].filter((child) => child !== board && child !== spoken);
        const taken = beside ? 0 : others.reduce((sum, child) => sum + child.offsetHeight, 0);

        const free = inner - taken;
        const height = Math.max(free, LEAST_BOARD_PX);
        panel.dataset.cramped = String(height > free);

        return { width: board.clientWidth, height, digits: !beside && free >= LEAST_BOARD_WITH_DIGITS_PX };
    }

    function refit() {
        if (!abacus || panel.hidden) return;
        const space = room();
        most = mostRods(space.width);
        abacus.fit(space);
        abacus.setRods(rodsToShow({ wanted, most, value: abacus.getValue() }), { animate: false });
        render();
    }

    function changeRods(step) {
        wanted = abacus.rods + step;
        storeRods(wanted);
        abacus.setRods(wanted);
        render();
        announced = null;
        if (spoken) spoken.textContent = String(panel.dataset.rodsCount || ':n').replace(':n', String(wanted));
    }

    function mount() {
        wanted = readStoredRods() ?? firstRods();
        abacus = createInteractiveAbacus({
            rods: wanted,
            onChange: render,
            onRest: announce,
            labels: { group: names.group, rod: names.rod },
        });
        board.replaceChildren(abacus.element);
        [[removeButton, () => changeRods(-1)], [addButton, () => changeRods(1)], [clearButton, () => abacus.clear()]].forEach(([button, act]) => {
            button?.addEventListener('click', () => {
                if (!isOff(button)) act();
            });
        });
        new ResizeObserver(refit).observe(panel);
    }

    return {
        open() {
            if (!panel || !board) return;
            panel.hidden = false;
            if (!abacus) mount();
            refit();
        },
        close() {
            if (panel) panel.hidden = true;
        },
    };
}
