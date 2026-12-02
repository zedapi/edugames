import assert from 'node:assert/strict';
import { test } from 'node:test';

import { createContentProtection } from '../../resources/js/lib/content-protection.js';

function createTarget() {
    const listeners = new Map();
    const dispatched = [];

    return {
        addEventListener(type, listener) {
            listeners.set(type, listener);
        },
        dispatchEvent(event) {
            dispatched.push(event);
            return true;
        },
        listener(type) {
            return listeners.get(type);
        },
        dispatched,
    };
}

test('content protection emits one security violation when devtools shortcut is pressed', () => {
    const target = createTarget();
    const protection = createContentProtection({
        target,
        now: () => 1000,
        dimensions: () => ({ outerWidth: 1000, innerWidth: 1000, outerHeight: 800, innerHeight: 800 }),
        setInterval: () => 1,
        clearInterval: () => {},
    });

    protection.start();

    let prevented = false;
    let stopped = false;
    target.listener('keydown')({
        key: 'F12',
        preventDefault: () => {
            prevented = true;
        },
        stopPropagation: () => {
            stopped = true;
        },
    });

    assert.equal(prevented, true);
    assert.equal(stopped, true);
    assert.equal(target.dispatched.length, 1);
    assert.equal(target.dispatched[0].type, 'edugames:security-violation');
    assert.equal(target.dispatched[0].detail.reason, 'shortcut');
});

test('content protection emits a devtools-open violation when viewport gap crosses threshold', () => {
    const target = createTarget();
    let intervalCallback;
    const protection = createContentProtection({
        target,
        now: () => 1000,
        dimensions: () => ({ outerWidth: 1400, innerWidth: 900, outerHeight: 900, innerHeight: 900 }),
        setInterval: (callback) => {
            intervalCallback = callback;
            return 1;
        },
        clearInterval: () => {},
    });

    protection.start();
    intervalCallback();

    assert.equal(target.dispatched.length, 1);
    assert.equal(target.dispatched[0].detail.reason, 'devtools-open');
});

test('content protection emits a debugger violation when execution pauses too long', () => {
    const target = createTarget();
    let intervalCallback;
    const protection = createContentProtection({
        target,
        now: () => 1000,
        dimensions: () => ({ outerWidth: 1000, innerWidth: 1000, outerHeight: 800, innerHeight: 800 }),
        debuggerProbe: () => 150,
        setInterval: (callback) => {
            intervalCallback = callback;
            return 1;
        },
        clearInterval: () => {},
    });

    protection.start();
    intervalCallback();

    assert.equal(target.dispatched.length, 1);
    assert.equal(target.dispatched[0].detail.reason, 'debugger');
});
