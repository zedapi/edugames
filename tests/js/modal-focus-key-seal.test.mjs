import assert from 'node:assert/strict';
import { describe, it, beforeEach } from 'node:test';

class StubElement {
    constructor(id = '') {
        this.id = id;
        this.hidden = false;
        this.children = [];
        this.parent = null;
        this.style = {};
        this.focused = false;
        this.focusable = true;
        this.selector = null;
    }

    append(child) {
        child.parent = this;
        this.children.push(child);

        return child;
    }

    contains(node) {
        if (node === this) {
            return true;
        }

        return this.children.some((child) => child.contains(node));
    }

    querySelectorAll(selector) {
        if (typeof selector === 'string' && selector.includes('button:not([disabled])')) {
            return this.children.filter((child) => child.focusable);
        }

        return this.children;
    }

    closest() {
        return null;
    }

    getAttribute() {
        return null;
    }

    matches(selector) {
        return this.selector === selector;
    }

    querySelector(selector) {
        return this.children.find((child) => child.matches(selector)) ?? null;
    }

    focus() {
        documentStub.activeElement = this;
    }
}

let documentStub;
let handlers;

function install() {
    handlers = [];
    documentStub = new StubElement('document');
    documentStub.body = new StubElement('body');
    documentStub.activeElement = null;
    documentStub.addEventListener = (type, handler, capture) => {
        handlers.push({ type, handler, capture });
    };
    documentStub.removeEventListener = (type, handler) => {
        handlers = handlers.filter((entry) => entry.handler !== handler);
    };

    globalThis.HTMLElement = StubElement;
    globalThis.document = documentStub;
}

function press(key, { shiftKey = false } = {}) {
    const event = {
        key,
        shiftKey,
        prevented: false,
        stopped: false,
        preventDefault() {
            this.prevented = true;
        },
        stopPropagation() {
            this.stopped = true;
        },
    };

    handlers.filter((entry) => entry.type === 'keydown').forEach((entry) => entry.handler(event));

    return event;
}

describe('shared dialog initial focus', () => {
    it('focuses a configured target the focusable list does not hold', async () => {
        install();

        const { trapDialogFocus } = await import(`../../resources/js/lib/modal-focus.js?initial=${Math.random()}`);

        const dialog = new StubElement('dialog');
        const heading = dialog.append(new StubElement('heading'));
        const replay = dialog.append(new StubElement('replay'));

        // The heading carries `tabindex="-1"`, so it is a real focus target that
        // FOCUSABLE_SELECTOR deliberately excludes; the button is the first focusable.
        heading.selector = '[data-initial-focus]';
        heading.focusable = false;

        const release = trapDialogFocus(dialog, { initialFocus: '[data-initial-focus]' });

        assert.equal(documentStub.activeElement, heading, 'the configured target was skipped for the first focusable');
        assert.notEqual(documentStub.activeElement, replay);

        release();
    });
});

describe('shared dialog key seal', () => {
    let dialog;
    let close;
    let cta;
    let escapes;
    let release;
    let trap;

    beforeEach(async () => {
        install();

        const { trapDialogFocus } = await import(`../../resources/js/lib/modal-focus.js?seal=${Math.random()}`);

        dialog = new StubElement('dialog');
        close = dialog.append(new StubElement('close'));
        cta = dialog.append(new StubElement('cta'));
        escapes = 0;

        trap = trapDialogFocus;
        release = trapDialogFocus(dialog, { onEscape: () => { escapes += 1; } });
    });

    it('stops an Escape it handled from reaching a handler under the dialog', () => {
        const event = press('Escape');

        assert.equal(escapes, 1);
        assert.equal(event.prevented, true);
        assert.equal(event.stopped, true, 'Escape leaked past the trap');

        release();
    });

    it('stops Tab whether or not the trap had to move focus', () => {
        documentStub.activeElement = cta;

        const wrapped = press('Tab');

        assert.equal(wrapped.prevented, true);
        assert.equal(documentStub.activeElement, close);
        assert.equal(wrapped.stopped, true, 'wrapping Tab leaked past the trap');

        documentStub.activeElement = close;

        const inside = press('Tab');

        assert.equal(inside.prevented, false);
        assert.equal(inside.stopped, true, 'in-dialog Tab leaked past the trap');

        release();
    });

    it('stops Tab in a dialog with nothing to focus', () => {
        release();

        const empty = new StubElement('empty');
        const releaseEmpty = trap(empty, { onEscape: () => {} });

        const event = press('Tab');

        assert.equal(event.prevented, true);
        assert.equal(event.stopped, true, 'Tab leaked past a dialog with no focusable child');
        assert.equal(documentStub.activeElement, empty);

        releaseEmpty();
    });

    it('owns no key while another layer has paused it', () => {
        release();

        let gate = true;
        const releasePaused = trap(dialog, { onEscape: () => {}, paused: () => gate });

        for (const key of ['Tab', 'Escape']) {
            const event = press(key);
            assert.equal(event.prevented, false);
            assert.equal(event.stopped, false);
        }

        gate = false;
        assert.equal(press('Escape').stopped, true);
        releasePaused();
    });

    it('leaves a key the trap does not own alone', () => {
        const event = press('a');

        assert.equal(event.prevented, false);
        assert.equal(event.stopped, false);

        release();
    });
});
