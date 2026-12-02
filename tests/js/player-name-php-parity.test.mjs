import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';

import { normalizePlayerName } from '../../resources/free-games/shared/player-name.js';

const cases = JSON.parse(readFileSync(new URL('./fixtures/player-name-php.json', import.meta.url), 'utf8'));

describe('player name parity with the server', () => {
    it('sanitizes every recorded input to the same full string the production PHP 8.3 rule produced', () => {
        const mismatches = cases.filter(([input, expected]) => normalizePlayerName(input) !== expected);

        assert.equal(cases.length >= 2000, true);
        assert.deepEqual(mismatches.slice(0, 5), []);
    });

    for (const [input, expected] of cases.slice(0, 22)) {
        it(`sanitizes ${JSON.stringify(input)} as the server does`, () => {
            assert.equal(normalizePlayerName(input), expected);
        });
    }
});
