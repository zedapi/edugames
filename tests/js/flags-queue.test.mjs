import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { afterEach, describe, it } from 'node:test';

import { createFlagQueue, pickAnswers } from '../../resources/free-games/flags/core.js';
import { LOOKALIKE_FLAGS, looksAlike } from '../../resources/free-games/flags/lookalikes.js';

const CODES = [...readFileSync(new URL('../../resources/data/flags/countries.php', import.meta.url), 'utf8').matchAll(/'([a-z]{2})'/g)].map(([, code]) => code);
const FLAGS = CODES.map((code) => ({ code }));
const NAMED_IN_THE_BRIEF = [['ro', 'td'], ['id', 'mc'], ['id', 'pl'], ['nl', 'lu'], ['ie', 'ci'], ['sn', 'ml'], ['gn', 'ml'], ['au', 'nz']];
const { random } = Math;

afterEach(() => {
    Math.random = random;
});

const keepOrder = () => {
    Math.random = () => 0.999999;
};

const some = (...codes) => codes.map((code) => ({ code }));
const codesOf = (flags) => flags.map(({ code }) => code);

describe('the answers of a flag question', () => {
    it('hold the right country and three others, once each', () => {
        for (const question of FLAGS) {
            const codes = codesOf(pickAnswers(question, FLAGS));

            assert.equal(new Set(codes).size, 4);
            assert.ok(codes.includes(question.code));
        }
    });

    it('list every pair the brief names, with countries of the game', () => {
        for (const [one, other] of NAMED_IN_THE_BRIEF) {
            assert.ok(looksAlike(one, other) && looksAlike(other, one), `${one}-${other}`);
        }

        assert.deepEqual(LOOKALIKE_FLAGS.flat().filter((code) => !CODES.includes(code)), []);
        assert.equal(looksAlike('eg', 'ye'), false);
    });

    for (const [one, other] of LOOKALIKE_FLAGS) {
        it(`never offer ${one} and ${other} together`, () => {
            keepOrder();

            for (const [question, near] of [[one, other], [other, one]]) {
                const codes = codesOf(pickAnswers({ code: question }, some(near, question, 'uz', 'jp', 'br', 'ca')));

                assert.equal(codes.length, 4);
                assert.ok(!codes.includes(near), `${near} beside the right answer ${question}`);
            }

            const wrong = codesOf(pickAnswers({ code: 'uz' }, some(one, other, 'uz', 'jp', 'br', 'ca')));

            assert.equal(wrong.length, 4);
            assert.ok(wrong.includes(one) && !wrong.includes(other), 'both as wrong answers');
        });
    }
});

describe('the queue of a flags round', () => {
    const play = (queue, failing) => {
        const seen = [];

        while (queue.current) {
            const { code } = queue.current;

            if (failing(code, seen)) {
                const outcome = queue.fail();
                seen.push(`${code}:${outcome}`);

                if (outcome === 'stopped') {
                    break;
                }
            } else {
                queue.shown();
                seen.push(code);
                queue.pass();
            }
        }

        return seen;
    };

    it('asks as many flags as were chosen, none twice', () => {
        const seen = play(createFlagQueue(FLAGS, 50), () => false);

        assert.equal(seen.length, 50);
        assert.equal(new Set(seen).size, 50);
    });

    it('puts a flag that does not come behind every other one and asks another instead', () => {
        keepOrder();
        const queue = createFlagQueue(some('uz', 'jp', 'br', 'ca'), 2);

        assert.equal(queue.fail(), 'later');
        assert.equal(queue.number, 1);
        assert.deepEqual(play(queue, () => false), ['jp', 'br']);
    });

    it('tries it once more in a round that needs every flag, then counts it as not answered', () => {
        keepOrder();
        const queue = createFlagQueue(some('uz', 'jp', 'br', 'ca'), 4);

        assert.deepEqual(play(queue, (code) => code === 'jp'), ['uz', 'jp:later', 'br', 'ca', 'jp:unanswered']);
        assert.equal(queue.number, 4);
    });

    for (const broken of [2, 3, 5]) {
        it(`finishes a round of every flag with ${broken} pictures that never come`, () => {
            keepOrder();
            const codes = CODES.filter((_, index) => index % 30 === 10).slice(0, broken);
            const seen = play(createFlagQueue(FLAGS, FLAGS.length), (code) => codes.includes(code));
            const ending = (outcome) => seen.filter((entry) => entry.endsWith(`:${outcome}`)).length;

            assert.deepEqual([ending('stopped'), ending('later'), ending('unanswered')], [0, broken, broken]);
            assert.equal(seen.filter((entry) => !entry.includes(':')).length, FLAGS.length - broken);
        });
    }

    it('lets a flag that comes on the second try be answered', () => {
        keepOrder();
        const queue = createFlagQueue(some('uz', 'jp', 'br', 'ca'), 4);

        assert.deepEqual(play(queue, (code, seen) => code === 'jp' && seen.length < 2), ['uz', 'jp:later', 'br', 'ca', 'jp']);
    });

    it('stops at three failures in a row, and only in a row', () => {
        keepOrder();
        assert.deepEqual(play(createFlagQueue(FLAGS, 20), () => true).map((entry) => entry.split(':')[1]), ['later', 'later', 'stopped']);
        assert.deepEqual(play(createFlagQueue(FLAGS, FLAGS.length), (code) => CODES.indexOf(code) >= 90).slice(90).map((entry) => entry.split(':')[1]), ['later', 'later', 'stopped']);

        let turn = 0;
        const seen = play(createFlagQueue(FLAGS, 20), () => {
            turn += 1;

            return turn % 3 !== 0;
        });

        assert.equal(seen.filter((entry) => !entry.includes(':')).length, 20);
        assert.ok(!seen.some((entry) => entry.endsWith('stopped')));
    });

    it('names the next flags of the round and none beyond it', () => {
        keepOrder();
        const queue = createFlagQueue(some('uz', 'jp', 'br', 'ca'), 3);

        assert.deepEqual(codesOf(queue.next(2)), ['jp', 'br']);
        queue.pass();
        assert.deepEqual(codesOf(queue.next(2)), ['br']);
        queue.pass();
        assert.deepEqual(queue.next(2), []);
    });
});
