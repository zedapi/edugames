import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/lib/settings-card.js', import.meta.url), 'utf8')
    .replace(/^export function /gm, 'function ')
    + '\nObject.assign(globalThis, { setSwitch, bindFullscreenSwitch, createSettingsCard });';

function node(extra = {}) {
    const listeners = {};
    const attributes = {};
    const classes = new Set(['is-collapsed']);

    return {
        listeners,
        attributes,
        classes,
        hidden: true,
        style: { removeProperty() {} },
        classList: { add: (name) => classes.add(name), remove: (name) => classes.delete(name) },
        setAttribute: (name, value) => { attributes[name] = value; },
        addEventListener(type, listener, capture) {
            (listeners[type] ??= []).push({ listener, capture: capture === true });
        },
        removeEventListener(type, listener) {
            listeners[type] = (listeners[type] ?? []).filter((entry) => entry.listener !== listener);
        },
        fire(type, event = {}) {
            const sent = { preventDefault() { this.defaultPrevented = true; }, stopPropagation() {}, ...event };
            (listeners[type] ?? []).slice().forEach(({ listener }) => listener(sent));

            return sent;
        },
        contains: () => false,
        querySelector: () => null,
        focus(options) {
            this.focused = true;
            this.focusOptions = options;
        },
        ...extra,
    };
}

function load() {
    const timers = [];
    const frames = [];
    const document = node({ activeElement: null, fullscreenElement: null, fullscreenEnabled: true });
    const window = {
        requestAnimationFrame: (run) => frames.push(run),
        setTimeout: (run, delay) => timers.push({ run, delay }),
        clearTimeout: (id) => { if (timers[id - 1]) timers[id - 1].run = () => {}; },
    };
    const context = { document, window };
    vm.runInNewContext(source, context);
    const paint = () => { while (frames.length) frames.shift()(); };
    const wait = () => timers.splice(0).forEach(({ run }) => run());

    return { ...context, timers, paint, wait };
}

function card(options = {}) {
    const page = load();
    const only = (name, extra = {}) => {
        const found = node({ ...extra, closest: (selector) => (selector === name ? found : null) });

        return found;
    };
    const close = only('[data-settings-close]');
    const pageClose = only('[data-settings-close]');
    const back = only('[data-settings-back]');
    const row = only('[data-settings-page]', { getAttribute: () => 'gameBgPage' });
    row.setAttribute('aria-expanded', 'false');
    const target = node({ querySelector: (selector) => (selector === '[data-settings-back]' ? back : null) });
    const inside = node();
    const cluster = node();
    const toggle = node();
    const panel = node({
        querySelector: (selector) => (selector === '#gameBgPage' ? target : null),
        contains: (element) => element === inside,
        removeAttribute(name) { delete this.attributes[name]; },
    });
    cluster.contains = (element) => [toggle, panel, inside, close, row, back, pageClose].includes(element);
    const press = (element) => panel.fire('click', { target: element });
    const changes = [];
    const settings = page.createSettingsCard({ cluster, toggle, panel, onOpenChange: (open) => changes.push(open), ...options });
    const outside = (matches = []) => ({ target: { closest: (selector) => (matches.includes(selector) ? {} : null) } });

    const view = () => [panel.attributes['data-settings-view'], target.hidden, row.attributes['aria-expanded']];
    const forget = () => [row, back, toggle].forEach((element) => { element.focused = false; });

    return { ...page, close, pageClose, back, row, target, press, view, forget, inside, cluster, toggle, panel, changes, settings, outside };
}

describe('the settings card', () => {
    it('opens from the gear after two frames and says so', () => {
        const { toggle, panel, cluster, settings, paint, changes } = card();
        toggle.fire('click');

        assert.equal(settings.isOpen, true);
        assert.deepEqual([panel.hidden, panel.attributes['aria-hidden'], toggle.attributes['aria-expanded']], [false, 'false', 'true']);
        assert.equal(cluster.classes.has('is-open'), false);
        paint();
        assert.deepEqual([cluster.classes.has('is-open'), cluster.classes.has('is-collapsed')], [true, false]);
        assert.deepEqual(changes, [true]);
    });

    it('is hidden after the transition, or after 400 ms without one', () => {
        const first = card();
        first.settings.setOpen(true);
        first.settings.setOpen(false);
        assert.equal(first.panel.hidden, false);
        first.panel.fire('transitionend', { target: first.panel, propertyName: 'opacity' });
        assert.equal(first.panel.hidden, true);

        const second = card();
        second.settings.setOpen(true);
        second.settings.setOpen(false);
        assert.deepEqual(second.timers.map(({ delay }) => delay), [400]);
        second.wait();
        assert.equal(second.panel.hidden, true);
    });

    it('takes its controls out of reach as it closes, and stays hidden when closed again', () => {
        const { settings, panel, timers, wait } = card();

        settings.setOpen(false);
        assert.deepEqual([panel.hidden, timers.length], [true, 0]);

        settings.setOpen(true);
        assert.equal(panel.inert, false);
        settings.setOpen(false);
        assert.deepEqual([panel.hidden, panel.inert], [false, true]);
        wait();
        settings.setOpen(false);
        assert.equal(panel.hidden, true);
    });

    it('closes by its button, a press outside and Escape in the capture phase', () => {
        const { close, press, settings, document, outside, inside } = card();

        settings.setOpen(true);
        press(close);
        assert.equal(settings.isOpen, false);

        settings.setOpen(true);
        document.fire('click', { target: inside });
        assert.equal(settings.isOpen, true);
        document.fire('click', outside());
        assert.equal(settings.isOpen, false);

        settings.setOpen(true);
        assert.equal(document.listeners.keydown[0].capture, true);
        const event = document.fire('keydown', { key: 'Escape' });
        assert.deepEqual([settings.isOpen, event.defaultPrevented], [false, true]);
        assert.equal(document.fire('keydown', { key: 'Escape' }).defaultPrevented, undefined);
    });

    it('stays open for what it keeps and while something holds it', () => {
        let held = true;
        const { settings, document, outside } = card({ keepsOpen: '.answer', holdsOpen: () => held });

        settings.setOpen(true);
        document.fire('click', outside());
        document.fire('keydown', { key: 'Escape' });
        assert.equal(settings.isOpen, true);

        held = false;
        document.fire('click', outside(['.answer']));
        assert.equal(settings.isOpen, true);
        document.fire('click', outside());
        assert.equal(settings.isOpen, false);
    });

    it('gives the focus back to the gear when it was inside', () => {
        const { settings, document, inside, toggle } = card();
        settings.setOpen(true);
        document.activeElement = inside;
        settings.setOpen(false);
        assert.equal(toggle.focused, true);
    });

    it('opens the page of a row, puts the focus on its back button and returns it to the row', () => {
        const { settings, press, row, back, view } = card();
        settings.setOpen(true);

        press(row);
        assert.deepEqual(view(), ['page', false, 'true']);
        assert.equal(back.focused, true);
        assert.equal(back.focusOptions.preventScroll, true);
        assert.notEqual(row.focused, true);

        press(back);
        assert.deepEqual(view(), [undefined, true, 'false']);
        assert.equal(row.focused, true);
        assert.equal(settings.isOpen, true);
    });

    it('goes back to the rows on the first Escape and closes on the second', () => {
        const { settings, press, row, view, document, inside, toggle } = card();
        settings.setOpen(true);
        press(row);
        document.activeElement = inside;

        const first = document.fire('keydown', { key: 'Escape' });
        assert.deepEqual([settings.isOpen, first.defaultPrevented, ...view()], [true, true, undefined, true, 'false']);
        assert.equal(row.focused, true);
        assert.notEqual(toggle.focused, true);

        const second = document.fire('keydown', { key: 'Escape' });
        assert.deepEqual([settings.isOpen, second.defaultPrevented], [false, true]);
        assert.equal(toggle.focused, true);
    });

    it('keeps the page while something holds Escape', () => {
        const { settings, press, row, view, document } = card({ holdsOpen: () => true });
        settings.setOpen(true);
        press(row);

        document.fire('keydown', { key: 'Escape' });
        assert.deepEqual(view(), ['page', false, 'true']);
    });

    it('closes from the close button of a page and starts at the rows again, moving no focus there', () => {
        const { settings, press, row, back, pageClose, view, forget, inside, document, toggle } = card();
        settings.setOpen(true);
        press(row);
        document.activeElement = inside;

        press(pageClose);
        assert.equal(settings.isOpen, false);
        assert.equal(toggle.focused, true);

        forget();
        settings.setOpen(true);
        assert.deepEqual(view(), [undefined, true, 'false']);
        assert.deepEqual([row.focused, back.focused], [false, false]);
    });

    it('puts a page away on request without moving the focus', () => {
        const { settings, press, row, view, forget, back } = card();
        settings.setOpen(true);
        press(row);
        forget();

        settings.closePage();
        assert.deepEqual(view(), [undefined, true, 'false']);
        assert.deepEqual([row.focused, back.focused, settings.isOpen], [false, false, true]);
    });

    it('does nothing on a page without one', () => {
        const settings = load().createSettingsCard({ cluster: null, toggle: null, panel: null });
        settings.toggle();
        assert.equal(settings.isOpen, false);
    });
});

describe('the full screen switch', () => {
    it('follows the page and is hidden where full screen is not offered', async () => {
        const { bindFullscreenSwitch, document } = load();
        const button = node();
        const seen = [];
        const target = { requestFullscreen: async () => { document.fullscreenElement = target; } };

        bindFullscreenSwitch(button, { target, onChange: (on) => seen.push(on) });
        assert.deepEqual([button.hidden, button.attributes['aria-checked']], [false, 'false']);

        await button.listeners.click[0].listener();
        assert.equal(button.attributes['aria-checked'], 'true');
        document.fire('fullscreenchange');
        assert.deepEqual(seen, [true]);

        document.fullscreenEnabled = false;
        document.webkitFullscreenEnabled = true;
        document.fire('fullscreenchange');
        assert.equal(button.hidden, true);
    });

    it('switches a browser that knows only the prefixed names, and hides the browser bar where it can', async () => {
        const { bindFullscreenSwitch, document } = load();
        const button = node();
        const asked = [];
        const target = { webkitRequestFullscreen: async () => { document.webkitFullscreenElement = target; } };
        document.fullscreenEnabled = undefined;
        document.fullscreenElement = undefined;
        document.webkitFullscreenEnabled = true;
        document.webkitExitFullscreen = async () => { document.webkitFullscreenElement = null; };

        bindFullscreenSwitch(button, { target });
        assert.equal(button.hidden, false);
        await button.listeners.click[0].listener();
        assert.equal(button.attributes['aria-checked'], 'true');
        await button.listeners.click[0].listener();
        assert.equal(button.attributes['aria-checked'], 'false');

        target.requestFullscreen = async (options) => asked.push(options.navigationUI);
        await button.listeners.click[0].listener();
        assert.deepEqual(asked, ['hide']);
    });

    it('writes a switch', () => {
        const { setSwitch } = load();
        const button = node();
        setSwitch(button, true);
        assert.equal(button.attributes['aria-checked'], 'true');
        setSwitch(button, false);
        assert.equal(button.attributes['aria-checked'], 'false');
    });
});
