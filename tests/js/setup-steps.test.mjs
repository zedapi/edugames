import assert from 'node:assert/strict';
import { afterEach, beforeEach, describe, it } from 'node:test';

import { createSetupSteps } from '../../resources/js/lib/setup-steps.js';

let focused = null;

function node(attributes = {}, children = []) {
    const listeners = {};
    const element = {
        attributes: { ...attributes },
        children,
        dataset: {},
        hidden: 'hidden' in attributes,
        disabled: false,
        checked: false,
        textContent: '',
        scrollTop: 0,
        clientHeight: 100,
        scrollHeight: 100,
        getAttribute: (name) => element.attributes[name] ?? null,
        setAttribute: (name, value) => { element.attributes[name] = value; },
        removeAttribute: (name) => { delete element.attributes[name]; },
        toggleAttribute: (name, on) => { if (on) element.attributes[name] = ''; else delete element.attributes[name]; },
        getClientRects: () => (element.hidden ? [] : [{}]),
        getBoundingClientRect: () => ({ top: element.top ?? 0, bottom: element.edge ?? 0 }),
        closest: () => null,
        matches: () => 'input' in element.attributes,
        focus: () => { focused = element; },
        addEventListener: (type, handler) => { (listeners[type] ||= []).push(handler); },
        fire: (type, event = {}) => listeners[type]?.forEach((handler) => handler(event)),
        click: () => { if (! element.disabled) element.fire('click'); },
        all: () => children.flatMap((child) => [child, ...child.all()]),
        querySelectorAll: (selector) => {
            const data = /^\[(data-setup-\w+)\]$/.exec(selector)?.[1];
            const wanted = ({ attributes: own, disabled }) => {
                if (data) return data in own;

                return selector === 'button' ? 'button' in own : ('button' in own || 'input' in own) && ! disabled;
            };

            return element.all().filter(wanted);
        },
        querySelector: (selector) => element.querySelectorAll(selector)[0] ?? null,
    };

    return element;
}

function build(options = {}) {
    const alert = node();
    const step = (key, inputs = 2) => node({ 'data-setup-step': key, hidden: '' }, Array.from({ length: inputs }, () => node({ input: '' })));
    const item = (key) => node({ 'data-setup-item': key }, [node({ button: '' })]);
    const steps = { one: step('one'), two: step('two'), side: step('side'), three: step('three') };
    const items = Object.fromEntries(['one', 'two', 'side', 'three', 'away'].map((key) => [key, item(key)]));
    const start = node({ button: '' });
    const scroll = node({ 'data-setup-scroll': '' }, [...Object.values(items), ...Object.values(steps)]);
    const parts = {
        back: node({ 'data-setup-back': '', button: '' }),
        next: node({ 'data-setup-next': '', button: '' }),
        finish: node({ 'data-setup-finish': '' }, [start]),
        note: node({ 'data-setup-note': '' }),
    };
    const root = node({ 'data-setup-pending': '' }, [scroll, ...Object.values(parts)]);
    const seen = [];
    const setup = createSetupSteps(root, { path: ['one', 'two', 'three'], alert, onStep: (key) => seen.push(key), ...options });

    return { alert, items, root, scroll, seen, setup, start, steps, ...parts };
}

const states = ({ items }) => Object.fromEntries(Object.entries(items).filter(([, item]) => ! item.hidden).map(([key, item]) => [key, item.dataset.state]));
const pressable = ({ items }) => Object.entries(items).filter(([, item]) => ! item.hidden && ! item.children[0].disabled).map(([key]) => key);
const open = ({ steps }) => Object.keys(steps).filter((key) => ! steps[key].hidden);

describe('setup steps', () => {
    const observer = globalThis.ResizeObserver;

    beforeEach(() => {
        focused = null;
        globalThis.ResizeObserver = class { observe() {} };
    });

    afterEach(() => {
        globalThis.ResizeObserver = observer;
    });

    it('waits unseen until a step is opened, and opens the first one without taking the focus', () => {
        const page = build();
        assert.equal(page.setup.current, null);
        assert.ok('data-setup-pending' in page.root.attributes);

        page.setup.go('one', { focus: false });
        assert.ok(! ('data-setup-pending' in page.root.attributes));
        assert.deepEqual(open(page), ['one']);
        assert.deepEqual([page.back.hidden, page.next.hidden, page.finish.hidden, page.note.hidden], [true, false, true, true]);
        assert.equal(focused, null);
        assert.equal(page.root.dataset.setupAt, 'first');
    });

    it('marks what is done, where we are and what is ahead, and lets only done steps be pressed', () => {
        const page = build();
        page.setup.go('two');

        assert.deepEqual(states(page), { one: 'done', two: 'current', three: 'ahead' });
        assert.deepEqual(pressable(page), ['one', 'two']);
        assert.deepEqual(['one', 'two', 'three'].map((key) => page.items[key].children[0].getAttribute('aria-current')), [null, 'step', null]);

        page.items.one.children[0].click();
        assert.equal(page.setup.current, 'one');
        assert.deepEqual(page.seen, ['two', 'one']);
    });

    it('goes on and back along its path and ends on the finish', () => {
        const page = build();
        page.setup.go('one');
        page.next.click();
        page.next.click();

        assert.equal(page.setup.current, 'three');
        assert.deepEqual([page.back.hidden, page.next.hidden, page.finish.hidden, page.note.hidden], [false, true, false, false]);
        page.back.click();
        assert.equal(page.setup.current, 'two');
    });

    it('takes another path without leaving the open step', () => {
        const page = build();
        page.setup.go('two');
        page.setup.setPath(['one', 'two', 'side']);

        assert.equal(page.setup.current, 'two');
        assert.deepEqual(states(page), { one: 'done', two: 'current', side: 'ahead' });
        assert.equal(page.setup.last, 'side');
        page.setup.go('three');
        assert.equal(page.setup.current, 'two', 'a step outside the path opened');
    });

    it('finishes before a destination that has no step of its own', () => {
        const page = build({ path: ['one', 'away'] });
        page.setup.go('one');

        assert.deepEqual(states(page), { one: 'current', away: 'ahead' });
        assert.deepEqual([page.next.hidden, page.finish.hidden], [true, false]);
        assert.equal(page.setup.last, 'one');
    });

    it('puts the focus on the chosen option, on the first one without a choice, and scrolls to it', () => {
        const page = build();
        const [first, second] = page.steps.two.children;
        page.setup.go('two');
        assert.equal(focused, first);

        second.checked = true;
        second.top = 240;
        second.edge = 300;
        page.scroll.edge = 200;
        page.scroll.scrollTop = 40;
        page.setup.go('two');
        assert.equal(focused, second);
        assert.equal(page.scroll.scrollTop, 112);
    });

    it('brings the chosen option back when a smaller room leaves none whole, and only then', () => {
        let resized = null;
        globalThis.ResizeObserver = class {
            constructor(callback) { resized = callback; }

            observe() {}
        };
        const page = build();
        page.setup.go('two');
        const [first, second] = page.steps.two.children;
        [first.top, first.edge, second.top, second.edge] = [20, 80, 100, 160];
        second.checked = true;
        page.scroll.edge = 90;
        resized();
        assert.equal(page.scroll.scrollTop, 0, 'moved although the first option is whole');

        page.scroll.edge = 70;
        resized();
        assert.equal(page.scroll.scrollTop, 100, 'the option of 60 px did not start at the edge of a room of 70');
    });

    it('says a refusal, holds the way on and lets it go with the next step', () => {
        const page = build();
        page.setup.go('two');
        page.setup.refuse('No');
        assert.deepEqual([page.alert.textContent, page.alert.hidden, page.next.disabled, page.start.disabled], ['No', false, true, true]);
        page.next.click();
        assert.equal(page.setup.current, 'two');

        page.back.click();
        assert.deepEqual([page.alert.textContent, page.alert.hidden, page.next.disabled], ['', true, false]);

        page.setup.say('Failed');
        assert.deepEqual([page.alert.hidden, page.next.disabled], [false, false]);
    });

    it('goes on with Enter on an option, not with a held key and not from a button', () => {
        const page = build();
        let started = 0;
        page.start.addEventListener('click', () => { started += 1; });
        const [input] = page.steps.one.children;
        const enter = (target, more = {}) => page.root.fire('keydown', { key: 'Enter', target, preventDefault: () => {}, ...more });

        page.setup.go('one');
        enter(input, { repeat: true });
        enter(input, { isComposing: true });
        enter(page.next);
        assert.equal(page.setup.current, 'one');
        enter(input);
        enter(input);
        assert.equal(page.setup.current, 'three');
        enter(input);
        assert.equal(started, 1);
    });

    it('tells when a step has more below', () => {
        const page = build();
        page.setup.go('one');
        page.scroll.scrollHeight = 180;
        page.scroll.fire('scroll');
        assert.ok('data-setup-more' in page.root.attributes);

        page.scroll.scrollTop = 80;
        page.scroll.fire('scroll');
        assert.ok(! ('data-setup-more' in page.root.attributes));
    });
});
