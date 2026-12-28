import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import { containsBadWord, loadBadWords } from '../../resources/js/lib/bad-words.js';

const read = (path) => JSON.parse(readFileSync(new URL(path, import.meta.url), 'utf8'));
const entries = read('../../resources/data/bad_words.json');
const names = read('../fixtures/player-names.json');

test('the shared table of player names holds in the browser module', () => {
    assert.deepEqual(names.allowed.filter((name) => containsBadWord(name, entries)), []);
    assert.deepEqual(names.refused.filter((name) => !containsBadWord(name, entries)), []);
});

test('the list is fetched once and keeps the inside mark', async (t) => {
    let calls = 0;
    t.mock.method(globalThis, 'fetch', async () => {
        calls += 1;

        return { ok: true, json: async () => [{ word: 'Mol', inside: true }, { word: 'Kot' }] };
    });

    const [first, second] = await Promise.all([loadBadWords('/list-once'), loadBadWords('/list-once')]);

    assert.equal(calls, 1);
    assert.equal(first, second);
    assert.equal(containsBadWord('Jamol', first), true);
    assert.equal(containsBadWord('Kotiba', first), false);
});

test('a list that cannot be read refuses nothing', async (t) => {
    t.mock.method(globalThis, 'fetch', async () => ({ ok: false }));

    assert.deepEqual(await loadBadWords('/list-gone'), []);

    t.mock.method(globalThis, 'fetch', async () => {
        throw new Error('offline');
    });

    assert.deepEqual(await loadBadWords('/list-offline'), []);
});
