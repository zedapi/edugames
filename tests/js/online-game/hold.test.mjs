import { test } from "node:test";
import assert from "node:assert/strict";
import { bindHoldGuard } from "../../../resources/js/lib/hold-guard.js";

test("REG-02: a held Enter or Space does not press a button again, fields and arrows stay free", () => {
    let listener = null;
    bindHoldGuard({ addEventListener: (type, handler) => (listener = handler) });
    const stopped = (key, kind, repeat = true) => {
        let prevented = false;
        const matches = (selector) => selector.split(", ").some((part) => part === kind);
        listener({ key, repeat, target: { matches }, preventDefault: () => (prevented = true) });
        return prevented;
    };

    for (const kind of ["button", '[role="button"]', '[role="switch"]', 'input[type="submit"]']) {
        assert.deepEqual([stopped("Enter", kind), stopped(" ", kind), stopped("Enter", kind, false)], [true, true, false], kind);
    }
    assert.deepEqual([stopped("Enter", 'input[type="radio"]'), stopped(" ", 'input[type="radio"]')], [true, false]);
    assert.deepEqual([stopped("Enter", 'input[type="range"]'), stopped("Enter", 'input[type="text"]'), stopped("ArrowDown", "button")], [false, false, false]);
});
