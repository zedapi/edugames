import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import { loadFreeGame } from './support/free-game-harness.mjs';

const entries = JSON.parse(readFileSync(new URL('../../resources/data/bad_words.json', import.meta.url), 'utf8'));
const fetch = async (url) => ({
    ok: true,
    status: 200,
    json: async () => (String(url).includes('bad-words') ? entries : { ok: true, entries: [] }),
    text: async () => '{}',
});

for (const game of ['colors', 'flags', 'memory', 'mental-arithmetic']) {
    test(`${game} lets Kamola play and refuses a marked word inside another`, async () => {
        const { realm } = loadFreeGame(game, { fetch });

        await realm('ensureBadWords()');

        const check = game === 'flags' ? 'containsBadWord(NAME, badWordsList) === false' : 'isNameAllowed(NAME)';
        const allowed = (name) => realm(check.replaceAll('NAME', JSON.stringify(name)));

        assert.equal(allowed('Kamola'), true);
        assert.equal(allowed('Kotiba'), true);
        assert.equal(allowed('Alijalabbek'), false);
    });
}
