import assert from 'node:assert/strict';
import { afterEach, describe, it } from 'node:test';

import { initBoardsSetup, normalizeSelection, settleCount } from '../../resources/free-games/shared/boards-setup.js';
import { CARD_FLOOR_PX, cardSide, measureRoom, offeredCounts, panelLayout, playersFit } from '../../resources/free-games/shared/panels.js';

const BAR_PX = 56;
const roomOf = (width, height) => ({
    width,
    height: height - BAR_PX,
    low: height <= 480 && width >= height * 1.5,
    small: width < 640 || height < 480,
});

describe('panels of a match', () => {
    it('offers what gives every card 40 pixels and never three on a phone', () => {
        const offers = {
            '320x568': [], '360x640': [2], '390x664': [2], '390x844': [2],
            '568x320': [2], '740x360': [2], '844x390': [2],
            '820x1180': [2, 3, 4], '1366x641': [2, 3, 4], '1504x725': [2, 3, 4], '1920x953': [2, 3, 4],
        };

        for (const [size, counts] of Object.entries(offers)) {
            const room = roomOf(...size.split('x').map(Number));

            assert.deepEqual(offeredCounts(room), counts, size);
            counts.forEach((count) => {
                assert.ok(cardSide(panelLayout({ count, ...room }).side) >= CARD_FLOOR_PX, `${count} at ${size}`);
            });
        }
    });

    it('refuses three and four under 640 wide or 480 high however large the stage is', () => {
        const room = { width: 1400, height: 900, low: false };

        assert.equal(playersFit(4, { ...room, small: false }), true);
        assert.equal(playersFit(3, { ...room, small: true }), false);
        assert.equal(playersFit(2, { ...room, small: true }), true);
    });

    it('stands by the shape of the stage', () => {
        const shape = (count, width, height) => {
            const { columns, rows } = panelLayout({ count, width, height });

            return [columns, rows];
        };

        assert.deepEqual(shape(2, 740, 304), [2, 1]);
        assert.deepEqual(shape(2, 390, 600), [1, 2]);
        assert.deepEqual(shape(3, 1024, 700), [3, 1]);
        assert.deepEqual(shape(4, 1024, 700), [4, 1]);
        assert.deepEqual(shape(4, 820, 1116), [2, 2]);
    });

    it('keeps the panels off home and gear', () => {
        assert.equal(panelLayout({ count: 2, width: 740, height: 304, low: true }).left, 72);
        assert.equal(panelLayout({ count: 2, width: 390, height: 788 }).bottom, 60);
    });
});

describe('the stored choice', () => {
    it('falls back to one player, 2 minutes and empty names for bad data', () => {
        assert.deepEqual(normalizeSelection({ count: 9, minutes: 4, names: [1, 'x'.repeat(30)] }), {
            count: 1,
            minutes: 2,
            names: ['', 'x'.repeat(20), '', ''],
        });
        assert.deepEqual(normalizeSelection({ count: '3', minutes: 5, names: ['A', 'B'] }), {
            count: 3,
            minutes: 5,
            names: ['A', 'B', '', ''],
        });
        assert.equal(normalizeSelection(null).count, 1);
    });

    it('settles on the next smaller count that is offered', () => {
        assert.equal(settleCount(4, [2, 3, 4]), 4);
        assert.equal(settleCount(4, [2]), 2);
        assert.equal(settleCount(2, []), 1);
        assert.equal(settleCount(1, [2, 3, 4]), 1);
    });
});

describe('the setup of the boards', () => {
    const realWindow = globalThis.window;
    const realDocument = globalThis.document;

    afterEach(() => {
        globalThis.window = realWindow;
        globalThis.document = realDocument;
    });

    function mount({ size = [1366, 641], stored = null, enabled = true } = {}) {
        const listeners = {};
        const rows = [];
        const input = (name, value) => ({ name, value: String(value), checked: false, disabled: false });
        const modes = [input('mp-mode', 'solo'), input('mp-mode', 'together')];
        const counts = [2, 3, 4].map((value) => input('mp-count', value));
        const minutes = [1, 2, 3, 5].map((value) => input('mp-minutes', value));
        const names = [1, 2, 3, 4].map((number) => {
            const error = { hidden: true, textContent: '' };
            const row = { hidden: false, querySelector: () => error };
            const field = {
                ...input('', ''), placeholder: `Player ${number}`, attributes: {}, error, focused: 0,
                closest: () => row,
                setAttribute(name, value) { this.attributes[name] = value; },
                removeAttribute(name) { delete this.attributes[name]; },
                focus() { this.focused += 1; },
            };
            rows.push(row);

            return field;
        });
        const notes = { '[data-mp-small]': { hidden: true }, '[data-mp-too-small]': { hidden: true } };
        const lists = { 'input[name="mp-mode"]': modes, 'input[name="mp-count"]': counts, 'input[name="mp-minutes"]': minutes, 'input[data-mp-name]': names };
        const root = {
            querySelectorAll: (selector) => lists[selector],
            querySelector: (selector) => notes[selector],
            addEventListener: (type, handler) => { listeners[type] = handler; },
            getClientRects: () => [{}],
            contains: () => false,
        };
        const steps = { path: [], current: null, setPath(path) { this.path = path; }, go(key) { this.current = key; }, get last() { return this.path.at(-1); } };
        const saved = { value: stored && JSON.stringify(stored) };
        const shell = {};
        const events = {};
        const resize = ([width, height]) => {
            Object.assign(globalThis.window, { innerWidth: width, innerHeight: height });
            Object.assign(shell, { clientWidth: width, clientHeight: height - BAR_PX });
            events.resize?.();
        };
        globalThis.document = { activeElement: null };
        globalThis.window = {
            addEventListener: (type, handler) => { events[type] = handler; },
            setTimeout: (handler) => handler(),
            getComputedStyle: () => ({ getPropertyValue: () => '' }),
            matchMedia: () => ({ matches: globalThis.window.innerHeight <= 480 && globalThis.window.innerWidth >= globalThis.window.innerHeight * 1.5 }),
        };
        resize(size);
        const setup = initBoardsSetup({
            root, shell, steps, storageKey: 'key', enabled,
            storage: { getItem: () => saved.value, setItem: (key, value) => { saved.value = value; } },
        });

        return {
            setup, steps, modes, counts, minutes, names, rows, notes, resize, saved, shell,
            small: notes['[data-mp-small]'],
            tooSmall: notes['[data-mp-too-small]'],
            choose(item) { listeners.change({ target: item }); },
            type(index, value) { names[index].value = value; listeners.input({ target: names[index] }); },
        };
    }

    it('opens a first visitor on the one step of one player', () => {
        const { setup, steps, modes } = mount();
        setup.open();

        assert.deepEqual(steps.path, ['who']);
        assert.equal(steps.current, 'who');
        assert.deepEqual(modes.map((mode) => mode.checked), [true, false]);
    });

    it('opens a returning match on its last step with everything chosen', () => {
        const { setup, steps, counts, minutes, names, rows } = mount({ stored: { count: 3, minutes: 5, names: ['Ada', 'Bek', 'Vali', ''] } });
        setup.open();

        assert.equal(steps.current, 'match');
        assert.deepEqual(counts.map((item) => item.checked), [false, true, false]);
        assert.deepEqual(minutes.map((item) => item.checked), [false, false, false, true]);
        assert.deepEqual(names.map((item) => item.value), ['Ada', 'Bek', 'Vali', '']);
        assert.deepEqual(rows.map((row) => row.hidden), [false, false, false, true]);
        assert.equal(setup.read().count, 3);
    });

    it('opens a closed match on the first step with one player and keeps what was stored', () => {
        for (const options of [{ enabled: false }, { size: [320, 568] }]) {
            const { setup, steps, modes, saved } = mount({ stored: { count: 2, minutes: 2, names: ['Ada', 'Bek', '', ''] }, ...options });
            setup.open();

            assert.equal(steps.current, 'who');
            assert.deepEqual(modes.map((mode) => [mode.checked, mode.disabled]), [[true, false], [false, true]]);
            assert.equal(setup.read().count, 1);
            assert.equal(JSON.parse(saved.value).count, 2);
        }
    });

    it('explains what the screen refuses and nothing else', () => {
        assert.deepEqual([mount({ size: [320, 568] })].map(({ small, tooSmall }) => [small.hidden, tooSmall.hidden]), [[true, false]]);
        assert.deepEqual([mount({ size: [390, 844] })].map(({ small, tooSmall }) => [small.hidden, tooSmall.hidden]), [[false, true]]);
        assert.deepEqual([mount()].map(({ small, tooSmall }) => [small.hidden, tooSmall.hidden]), [[true, true]]);
    });

    it('stores a choice in the shape it always had', () => {
        const { modes, counts, minutes, type, choose, saved } = mount();
        choose(modes[1]);
        assert.equal(JSON.parse(saved.value).count, 2);
        choose(counts[2]);
        choose(minutes[0]);
        type(3, 'Zarina');
        assert.deepEqual(JSON.parse(saved.value), { count: 4, minutes: 1, names: ['', '', '', 'Zarina'] });
        choose(modes[0]);
        assert.equal(JSON.parse(saved.value).count, 1);
    });

    it('offers less on a turned phone and gives four back afterwards', () => {
        const { setup, counts, resize } = mount({ stored: { count: 4, minutes: 2, names: [] } });

        resize([844, 390]);
        assert.equal(setup.read().count, 2);
        assert.deepEqual(counts.map((item) => item.disabled), [false, true, true]);
        resize([1366, 641]);
        assert.equal(setup.read().count, 4);
    });

    it('leaves the window alone while a name is typed and the keyboard takes the height', () => {
        const { setup, steps, names, resize } = mount({ size: [390, 844], stored: { count: 2, minutes: 2, names: [] } });
        setup.open();
        globalThis.document.activeElement = names[0];
        resize([390, 420]);

        assert.equal(steps.current, 'match');
        assert.equal(setup.read().count, 2);
    });

    it('marks every refused name that plays and goes to the first', () => {
        const { setup, names } = mount({ stored: { count: 2, minutes: 2, names: ['Ada', 'bad', 'bad', ''] } });

        assert.equal(setup.refuseNames((name) => name === 'bad', 'Not this'), true);
        assert.deepEqual(names.map((item) => item.error.textContent), ['', 'Not this', '', '']);
        assert.equal(names[1].attributes['aria-invalid'], 'true');
        assert.deepEqual(names.map((item) => item.focused), [0, 1, 0, 0]);
        assert.equal(setup.refuseNames(() => false, 'Not this'), false);
        assert.equal(names[1].attributes['aria-invalid'], undefined);
    });

    it('measures the stage without the notch and the home line', () => {
        const { shell } = mount({ size: [844, 390] });
        globalThis.window.getComputedStyle = () => ({ getPropertyValue: (name) => ({ '--room-left': '44px', '--room-right': '44px', '--room-bottom': '21px' })[name] });

        assert.deepEqual(measureRoom(shell), { width: 756, height: 325, low: true, small: true });
    });
});
