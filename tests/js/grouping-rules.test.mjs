import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { cleanRules, DEFAULT_RULES, readRules, rulesInForce, RULES_KEY, saveRules } from '../../resources/js/grouping/rules.js';

const ROOM = { groups: 4, width: 1440, height: 900 };

describe('the rules of a round', () => {
    it('are one player, at once, no limit, no hearts unless chosen', () => {
        assert.deepEqual(cleanRules(null), { check: 'now', time: 0, hearts: 0, teams: 1 });
        assert.deepEqual(cleanRules({ check: 'end', time: 2, hearts: 3, teams: 2 }), { check: 'end', time: 2, hearts: 3, teams: 2 });
    });

    it('fall back row by row from an impossible value', () => {
        assert.deepEqual(cleanRules({ check: 'x', time: 9, hearts: '3', teams: 2, more: 1 }), { ...DEFAULT_RULES, teams: 2 });
        ['a', 5, [], undefined].forEach((value) => assert.deepEqual(cleanRules(value), { ...DEFAULT_RULES }));
    });

    it('are kept on the device and read again', () => {
        const kept = new Map();
        const storage = () => ({ getItem: (key) => kept.get(key) ?? null, setItem: (key, value) => kept.set(key, value) });

        assert.equal(saveRules(storage, { ...DEFAULT_RULES, time: 3 }), true);
        assert.equal(kept.has(RULES_KEY), true);
        assert.equal(readRules(storage).time, 3);
        kept.set(RULES_KEY, '{broken');
        assert.deepEqual(readRules(storage), { ...DEFAULT_RULES });
        assert.equal(saveRules(() => { throw new Error('closed'); }, DEFAULT_RULES), false);
        assert.deepEqual(readRules(() => { throw new Error('closed'); }), { ...DEFAULT_RULES });
    });

    it('leave out hearts at the end and two teams without room', () => {
        const wanted = { check: 'end', time: 1, hearts: 3, teams: 2 };

        assert.deepEqual(rulesInForce(wanted, ROOM), { check: 'end', time: 1, hearts: 0, teams: 2 });
        assert.equal(rulesInForce(wanted, { ...ROOM, groups: 5 }).teams, 1);
        assert.equal(rulesInForce(wanted, { ...ROOM, width: 1023 }).teams, 1);
        assert.equal(rulesInForce({ ...wanted, check: 'now' }, ROOM).hearts, 3);
    });
});
