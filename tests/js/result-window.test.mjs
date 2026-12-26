import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/lib/result-window.js', import.meta.url), 'utf8')
    .replace(/^import[\s\S]*?;\s*$/gm, '')
    .replace('export function ignoreEarlyPresses', 'function ignoreEarlyPresses')
    .replace('export function createResultWindow', 'globalThis.createResultWindow = createResultWindow; function createResultWindow');

function openStub({ beside, onClose, nodes: given = {} } = {}) {
    const nodes = { ...given };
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

    const node = (selector) => nodes[selector] ??= { textContent: '' };

    return { create: context.createResultWindow, result: context.createResultWindow(root, { beside, onClose }), root, node, body, clock, traps, press, text: (name) => nodes[`[data-result-${name}]`]?.textContent };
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

    it('writes a score and facts, and hides what is given as null until a value returns', () => {
        const { result, node, text } = openStub();
        const facts = node('[data-result-facts]');
        facts.children = [node('[data-result-fact-item="time"]'), node('[data-result-fact-item="moves"]')];

        result.open({ ...DATA, score: 0, facts: { time: '00:05', moves: 3 } });
        assert.equal(text('score'), '0');
        assert.deepEqual([node('[data-result-total]').hidden, node('[data-result-fact="time"]').textContent, node('[data-result-fact="moves"]').textContent], [false, '00:05', '3']);

        result.update({ score: null, facts: { time: null } });
        assert.deepEqual([node('[data-result-total]').hidden, node('[data-result-fact-item="time"]').hidden, facts.hidden], [true, true, false]);

        result.update({ facts: { moves: null } });
        assert.equal(facts.hidden, true);

        result.update({ score: '12', facts: { time: '00:07' } });
        assert.deepEqual([node('[data-result-total]').hidden, node('[data-result-fact-item="time"]').hidden, facts.hidden, text('score')], [false, false, false, '12']);
        assert.equal(node('[data-result-fact="time"]').textContent, '00:07');
    });

    it('shows a badge only while it has words', () => {
        const { result, node } = openStub();
        result.open({ ...DATA, badge: 'New record' });
        assert.deepEqual([node('[data-result-badge]').hidden, node('[data-result-badge-text]').textContent], [false, 'New record']);

        for (const empty of ['', null]) {
            result.update({ badge: 'New record' });
            result.update({ badge: empty });
            assert.equal(node('[data-result-badge]').hidden, true);
        }
    });

    it('closes by its button and by Escape, then tells the game', () => {
        let told = 0;
        const { result, root, traps, node } = openStub({ onClose: () => { told += 1; } });
        const button = node('[data-result-close]');
        let close;
        button.addEventListener = (type, listener) => { close = listener; };
        const again = openStub({ onClose: () => { told += 1; }, nodes: { '[data-result-close]': button } });

        again.result.open(DATA);
        close();
        assert.deepEqual([again.root.hidden, again.result.isOpen, told], [true, false, 1]);

        result.open(DATA);
        traps[0].options.onEscape({ repeat: true });
        assert.deepEqual([root.hidden, told], [false, 1]);
        traps[0].options.onEscape({ repeat: false });
        assert.deepEqual([root.hidden, told], [true, 2]);
    });

    it('rests for an Escape that something above it has answered', () => {
        const { result, traps } = openStub();
        result.open(DATA);
        const { paused } = traps[0].options;

        assert.equal(paused({ key: 'Escape', defaultPrevented: true }), true);
        assert.equal(paused({ key: 'Escape', defaultPrevented: false }), false);
        assert.equal(paused({ key: 'Tab', defaultPrevented: true }), false);
    });

    it('is nothing on a page without the window', () => {
        assert.equal(openStub().create(null), null);
    });
});
