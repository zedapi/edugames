import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/materials/attempt.js', import.meta.url), 'utf8');

function extract(name) {
    const marker = `function ${name}(`;
    const start = source.indexOf(marker);

    assert.notEqual(start, -1, `${name} is not declared in resources/js/materials/attempt.js`);

    const open = source.indexOf('{', start);
    let depth = 0;
    for (let i = open; i < source.length; i += 1) {
        if (source[i] === '{') { depth += 1; } else if (source[i] === '}') {
            depth -= 1;
            if (depth === 0) { return source.slice(start, i + 1); }
        }
    }

    throw new Error(`${name} has no balanced body`);
}

function harness({ echoNow = false, ensureEcho = null } = {}) {
    const joined = [];
    const left = [];
    const echo = {
        private: (name) => {
            joined.push(name);

            return { listen: () => {} };
        },
        leave: (name) => left.push(name),
    };
    const context = { window: { Echo: echoNow ? echo : undefined } };
    if (ensureEcho) { context.window.ensureEcho = () => ensureEcho(echo); }
    context.globalThis = context;
    vm.createContext(context);
    vm.runInContext(`${extract('listen')}\nglobalThis.listen = listen;`, context);

    return { joined, left, stop: context.listen(77, () => {}) };
}

describe('attempt wait subscription', () => {
    it('subscribes at once when the socket is already up', () => {
        const run = harness({ echoNow: true });

        assert.deepEqual(run.joined, ['materials.attempt.77']);
        run.stop();
        assert.deepEqual(run.left, ['materials.attempt.77']);
    });

    it('waits for the lazy Echo loader when the socket is not up yet', async () => {
        let resolve;
        const run = harness({ ensureEcho: (echo) => new Promise((r) => { resolve = () => r(echo); }) });

        assert.deepEqual(run.joined, [], 'nothing can be joined before the module loads');
        resolve();
        await new Promise((r) => setImmediate(r));
        assert.deepEqual(run.joined, ['materials.attempt.77'], 'the shortcut must survive the lazy import');
    });

    it('never subscribes when the wait ended before the loader resolved', async () => {
        let resolve;
        const run = harness({ ensureEcho: (echo) => new Promise((r) => { resolve = () => r(echo); }) });

        run.stop();
        resolve();
        await new Promise((r) => setImmediate(r));
        assert.deepEqual(run.joined, []);
        assert.deepEqual(run.left, []);
    });

    it('answers a no-op when the loader is absent altogether', () => {
        const run = harness();

        assert.deepEqual(run.joined, []);
        run.stop();
    });
});
