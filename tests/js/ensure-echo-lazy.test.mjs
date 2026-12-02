import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const bootstrapSource = readFileSync(new URL('../../resources/js/bootstrap.js', import.meta.url), 'utf8');

function load() {
    const calls = [];
    const context = {
        window: {},
        loadEchoModule: async () => {
            calls.push(true);

            return context.echoModule();
        },
        echoModule: async () => {},
    };
    context.globalThis = context;
    vm.createContext(context);
    vm.runInContext(bootstrapSource.replace("import('./echo')", 'loadEchoModule()'), context);

    return { context, calls };
}

describe('lazy Echo bootstrap', () => {
    it('keeps the realtime stack out of the entry and loads it from ./echo on demand', () => {
        assert.match(bootstrapSource, /await import\('\.\/echo'\)/);
        assert.doesNotMatch(bootstrapSource, /^import\s/m);
    });

    it('imports the echo module on the first call and reuses the instance afterwards', async () => {
        const { context, calls } = load();
        const echo = { leave() {} };
        context.echoModule = async () => {
            context.window.Echo = echo;
        };

        assert.equal(await context.window.ensureEcho(), echo);
        assert.equal(calls.length, 1);
        assert.equal(await context.window.ensureEcho(), echo);
        assert.equal(calls.length, 1, 'a second caller must not re-import the module');
    });

    it('answers null instead of rejecting when the chunk cannot be fetched', async () => {
        const { context } = load();
        context.echoModule = async () => {
            throw new Error('Failed to fetch dynamically imported module');
        };

        assert.equal(await context.window.ensureEcho(), null);
    });

    it('answers null when the module loads but the reverb meta tags configure nothing', async () => {
        const { context } = load();

        assert.equal(await context.window.ensureEcho(), null);
    });
});
