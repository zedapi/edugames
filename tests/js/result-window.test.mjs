import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/lib/result-window.js', import.meta.url), 'utf8')
    .replace(/^import[\s\S]*?;\s*$/gm, '')
    .replace('export function ignoreEarlyPresses', 'function ignoreEarlyPresses')
    .replace('export function createResultWindow', 'globalThis.createResultWindow = createResultWindow; function createResultWindow');

function openStub({ beside } = {}) {
    const nodes = {};
    const listeners = {};
    const traps = [];
    const clock = { now: 1_000 };
    const root = {
        hidden: true,
        dataset: { tone: 'finished' },
        querySelector(selector) {
            if (selector === '[data-result-offer]' || selector === '.game-result__notice') {
                return null;
            }

            return nodes[selector] ??= { textContent: '' };
        },
        addEventListener(type, listener, capture) {
            assert.equal(capture, true);
            listeners[type] = listener;
        },
    };
    const body = new Set();
    const context = {
        performance: { now: () => clock.now },
        document: { body: { classList: { contains: (name) => body.has(name) } } },
        trapDialogFocus(target, options) {
            const trap = { target, options, released: null };
            traps.push(trap);

            return (restore) => { trap.released = restore; };
        },
    };
    vm.runInNewContext(source, context);
    const press = (type, init = {}) => {
        const event = { stopped: false, prevented: false, preventDefault() { this.prevented = true; }, stopImmediatePropagation() { this.stopped = true; }, ...init };
        listeners[type](event);

        return event.stopped && event.prevented;
    };

    return { create: context.createResultWindow, result: context.createResultWindow(root, { beside }), root, body, clock, traps, press, text: (name) => nodes[`[data-result-${name}]`]?.textContent };
}

const DATA = {
    tone: 'won', eyebrow: 'Over', title: 'Blue', message: 'Won!',
    teams: [{ name: 'Blue', score: 6 }, { name: 'Red', score: 0 }],
};

describe('the shared result window', () => {
    it('writes what the game gives it, zero included, and takes the focus once', () => {
        const beside = () => [];
        const { result, root, traps, text } = openStub({ beside });
        result.open(DATA);

        assert.equal(root.hidden, false);
        assert.equal(result.isOpen, true);
        assert.equal(root.dataset.tone, 'won');
        assert.deepEqual(['eyebrow', 'title', 'message', 'team-1-name', 'team-1-score', 'team-2-name', 'team-2-score'].map(text), ['Over', 'Blue', 'Won!', 'Blue', '6', 'Red', '0']);
        assert.equal(traps.length, 1);
        assert.equal(traps[0].target, root);
        assert.equal(traps[0].options.beside, beside);
        assert.equal(traps[0].options.initialFocus, '[data-result-main]:not([disabled])');

        result.open({ title: 'Again' });
        assert.equal(traps.length, 1);
        assert.equal(text('title'), 'Again');
    });

    it('changes an open window without touching the focus or what was not given', () => {
        const { result, root, traps, text } = openStub();
        result.open(DATA);
        result.update({ title: 'Синие', message: '' });

        assert.equal(traps.length, 1);
        assert.deepEqual([text('title'), text('message'), text('eyebrow'), root.dataset.tone], ['Синие', '', 'Over', 'won']);
    });

    it('ignores a press that was under way as it opened, and a key that is held', () => {
        const { result, clock, press } = openStub();
        result.open(DATA);

        clock.now += 249;
        assert.equal(press('click'), true);
        clock.now += 1;
        assert.equal(press('click'), false);
        assert.equal(press('keydown', { key: ' ', repeat: true }), true);
        assert.equal(press('keydown', { key: 'Enter', repeat: true }), true);
        assert.equal(press('keydown', { key: 'Enter', repeat: false }), false);
        assert.equal(press('keydown', { key: 'Tab', repeat: true }), false);
    });

    it('leaves a held key alone while the window is closed', () => {
        const { press } = openStub();

        assert.equal(press('click'), false);
        assert.equal(press('keydown', { key: 'Enter', repeat: true }), false);
    });

    it('answers Escape with nothing and rests while the sign-up gate is open', () => {
        const { result, root, body, traps } = openStub();
        result.open(DATA);
        const { onEscape, paused } = traps[0].options;

        onEscape();
        assert.equal(root.hidden, false);
        assert.equal(paused(), false);
        body.add('guest-gate-open');
        assert.equal(paused(), true);
    });

    it('closes once, leaves the focus to the game unless asked, and opens anew', () => {
        const { result, root, traps } = openStub();
        result.close();
        result.open(DATA);
        result.close();
        assert.equal(root.hidden, true);
        assert.equal(result.isOpen, false);
        assert.equal(traps[0].released, false);

        result.open(DATA);
        assert.equal(traps.length, 2);
        result.close({ restoreFocus: true });
        assert.equal(traps[1].released, true);
    });

    it('is nothing on a page without the window', () => {
        assert.equal(openStub().create(null), null);
    });
});
