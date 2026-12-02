import assert from 'node:assert/strict';
import { beforeEach, describe, it } from 'node:test';

import { pruneNamespacedKeys, stampedPayload } from '../../resources/js/lib/game-storage.js';

/**
 * Per-set play state is keyed by set uuid, so without a cap a teacher who opens
 * many sets slowly fills localStorage with entries nothing will ever read again.
 */

const createStorage = (seed = {}) => {
    const store = new Map(Object.entries(seed));

    return {
        get length() {
            return store.size;
        },
        key(index) {
            return [...store.keys()][index] ?? null;
        },
        getItem(key) {
            return store.has(key) ? store.get(key) : null;
        },
        setItem(key, value) {
            store.set(key, String(value));
        },
        removeItem(key) {
            store.delete(key);
        },
        snapshot() {
            return [...store.keys()];
        },
    };
};

const stateFor = (savedAt) => JSON.stringify({ usedIds: [], savedAt });

beforeEach(() => {
    globalThis.window = { localStorage: createStorage() };
});

describe('stampedPayload', () => {
    it('keeps the payload and adds the write time the prune pass reads', () => {
        const before = Date.now();
        const payload = stampedPayload({ ids: ['a', 'b'] });

        assert.deepEqual(payload.ids, ['a', 'b']);
        assert.ok(payload.savedAt >= before);
    });
});

describe('pruneNamespacedKeys', () => {
    it('survives a storage that throws, so a private-mode browser still plays', () => {
        globalThis.window.localStorage = {
            get length() {
                throw new Error('denied');
            },
        };

        assert.doesNotThrow(() => pruneNamespacedKeys('edugames:tickets:opened:', 2));
    });

    it('keeps only the most recently written entries of one namespace', () => {
        globalThis.window.localStorage = createStorage({
            'edugames:tickets:opened:a': stateFor(10),
            'edugames:tickets:opened:b': stateFor(40),
            'edugames:tickets:opened:c': stateFor(30),
            'edugames:tickets:opened:d': stateFor(20),
            'edugames:theme': 'light',
        });

        pruneNamespacedKeys('edugames:tickets:opened:', 2);

        assert.deepEqual(
            globalThis.window.localStorage.snapshot().sort(),
            ['edugames:theme', 'edugames:tickets:opened:b', 'edugames:tickets:opened:c'],
        );
    });

    it('never drops the entry the current game is still writing to', () => {
        globalThis.window.localStorage = createStorage({
            'edugames:jeopardy:state:one': stateFor(90),
            'edugames:jeopardy:state:two': stateFor(80),
            'edugames:jeopardy:state:live': stateFor(1),
        });

        pruneNamespacedKeys('edugames:jeopardy:state:', 1, 'edugames:jeopardy:state:live');

        assert.deepEqual(
            globalThis.window.localStorage.snapshot().sort(),
            ['edugames:jeopardy:state:live', 'edugames:jeopardy:state:one'],
        );
    });

    it('treats an unreadable or unstamped entry as the oldest', () => {
        globalThis.window.localStorage = createStorage({
            'edugames:tickets:opened:legacy': '["1","2"]',
            'edugames:tickets:opened:broken': '{oops',
            'edugames:tickets:opened:fresh': stateFor(50),
        });

        pruneNamespacedKeys('edugames:tickets:opened:', 1);

        assert.deepEqual(globalThis.window.localStorage.snapshot(), ['edugames:tickets:opened:fresh']);
    });

    it('does nothing while the namespace is still inside the cap', () => {
        globalThis.window.localStorage = createStorage({
            'edugames:tickets:opened:a': stateFor(10),
            'edugames:tickets:opened:b': stateFor(20),
        });

        pruneNamespacedKeys('edugames:tickets:opened:', 5);

        assert.equal(globalThis.window.localStorage.length, 2);
    });
});
