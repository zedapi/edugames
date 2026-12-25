import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/lib/press-feedback.js', import.meta.url), 'utf8')
    .replace('export function ', 'globalThis.bindPressFeedback = bindPressFeedback; function ');

function bind({ reduced = false } = {}) {
    const context = { window: { matchMedia: () => ({ matches: reduced }) } };
    vm.runInNewContext(source, context);
    const runs = [];
    let heard;
    context.bindPressFeedback({ addEventListener: (type, listener, capture) => { heard = { type, listener, capture }; } }, '.answer');
    const button = { disabled: false, animate: (frames, options) => runs.push({ frames, options }) };
    const press = (target = button) => heard.listener({ target: { closest: (selector) => (selector === '.answer' ? target : null) } });

    return { heard, runs, button, press };
}

describe('the movement of a pressed answer button', () => {
    it('runs for 180 ms from the capture phase', () => {
        const { heard, runs, press } = bind();
        press();

        assert.deepEqual([heard.type, heard.capture], ['click', true]);
        assert.equal(runs[0].options.duration, 180);
        assert.deepEqual(Array.from(runs[0].frames, ({ scale }) => scale), [1, 0.93, 1]);
    });

    it('rests for a disabled button, another element and less motion', () => {
        const quiet = bind();
        quiet.button.disabled = true;
        quiet.press();
        quiet.press(null);
        assert.equal(quiet.runs.length, 0);

        const reduced = bind({ reduced: true });
        reduced.press();
        assert.equal(reduced.runs.length, 0);
    });
});
