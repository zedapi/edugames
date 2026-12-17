import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';

import { generateSession } from '../../resources/free-games/mental-arithmetic/generator.js';
import {
    STAGES,
    STAGE_COUNT,
    matchesLegacyDefaults,
    matchesStage,
    nextStage,
    readPassedStages,
    resumeStage,
    stageSettings,
} from '../../resources/free-games/mental-arithmetic/stages.js';

const SERVER_CHAIN_PRESETS = [2, 3, 4, 5, 7, 10, 15, 20];
const SERVER_EXAMPLE_PRESETS = [5, 10, 15, 20, 30, 40];
const SERVER_PAUSE_PRESETS = [500, 1000, 1500, 2000, 3000, 4000];

const seeded = (seed) => {
    let state = seed >>> 0;

    return () => {
        state = (state * 1664525 + 1013904223) >>> 0;

        return state / 4294967296;
    };
};

describe('stage ladder', () => {
    it('has twelve stages numbered 1 to 12', () => {
        assert.equal(STAGE_COUNT, 12);
        assert.deepEqual(STAGES.map((stage) => stage.id), [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12]);
    });

    it('lists the specified technique, digits, numbers and pause of every stage', () => {
        assert.deepEqual(STAGES.map(({ law, digits, numbers, pause_ms }) => [law, digits, numbers, pause_ms]), [
            ['simple', 1, 3, 3000],
            ['simple', 1, 5, 2000],
            ['simple', 2, 5, 1500],
            ['five', 1, 3, 3000],
            ['five', 1, 5, 2000],
            ['five', 2, 5, 1500],
            ['ten', 1, 3, 3000],
            ['ten', 1, 5, 2000],
            ['ten', 2, 5, 1500],
            ['mix', 1, 5, 2000],
            ['mix', 2, 5, 1500],
            ['mix', 2, 10, 1000],
        ]);
    });

    it('labels a two-digit five-number stage by its digits and every other stage by its numbers', () => {
        assert.deepEqual(STAGES.map((stage) => stage.variant), [
            'numbers', 'numbers', 'digits',
            'numbers', 'numbers', 'digits',
            'numbers', 'numbers', 'digits',
            'numbers', 'digits', 'numbers',
        ]);
    });

    it('freezes the table', () => {
        assert.ok(Object.isFrozen(STAGES));
        assert.ok(Object.isFrozen(STAGES[0]));
    });

    for (let n = 1; n <= 12; n += 1) {
        it(`stage ${n} uses only server preset values`, () => {
            const settings = stageSettings(n);

            assert.equal(settings.operation, 'addsub');
            assert.equal(settings.examples, 10);
            assert.equal(settings.fiveFormulas, 'any');
            assert.equal(settings.tenFormulas, 'any');
            assert.ok(SERVER_CHAIN_PRESETS.includes(settings.numbers));
            assert.ok(SERVER_EXAMPLE_PRESETS.includes(settings.examples));
            assert.ok(SERVER_PAUSE_PRESETS.includes(settings.pause_ms));
            assert.ok([1, 2, 3].includes(settings.digits));
        });

        it(`stage ${n} generates 20 sessions without a throw and without a negative answer`, () => {
            const settings = stageSettings(n);

            for (let seed = 1; seed <= 20; seed += 1) {
                const { examples } = generateSession(settings, seeded(seed * 7919 + n));

                assert.equal(examples.length, 10);
                examples.forEach((example) => assert.ok(example.answer >= 0));
            }
        });
    }
});

describe('stageSettings', () => {
    it('returns null outside 1 to 12', () => {
        [0, 13, -1, 1.5, null, undefined, '3', NaN].forEach((value) => assert.equal(stageSettings(value), null));
    });

    it('returns a fresh object each call', () => {
        assert.notEqual(stageSettings(1), stageSettings(1));
    });
});

describe('matchesStage', () => {
    it('matches the drill values of the stage', () => {
        assert.equal(matchesStage(stageSettings(5), 5), true);
        assert.equal(matchesStage({ ...stageSettings(5), method: 'group', soundEnabled: false }, 5), true);
    });

    it('rejects another stage, an edited value and an invalid stage', () => {
        assert.equal(matchesStage(stageSettings(5), 6), false);
        assert.equal(matchesStage({ ...stageSettings(5), pause_ms: 1000 }, 5), false);
        assert.equal(matchesStage({ ...stageSettings(5), fiveFormulas: [1] }, 5), false);
        assert.equal(matchesStage({ ...stageSettings(5), operation: 'add' }, 5), false);
        assert.equal(matchesStage(stageSettings(5), 0), false);
        assert.equal(matchesStage(null, 5), false);
    });
});

describe('matchesLegacyDefaults', () => {
    it('is true for the pre-ladder defaults', () => {
        assert.equal(matchesLegacyDefaults({
            operation: 'addsub', law: 'simple', fiveFormulas: 'any', tenFormulas: 'any', numbers: 5, digits: 1, examples: 10, pause_ms: 1000,
        }), true);
    });

    it('is false when any drill value differs', () => {
        const base = {
            operation: 'addsub', law: 'simple', fiveFormulas: 'any', tenFormulas: 'any', numbers: 5, digits: 1, examples: 10, pause_ms: 1000,
        };

        assert.equal(matchesLegacyDefaults({ ...base, pause_ms: 2000 }), false);
        assert.equal(matchesLegacyDefaults({ ...base, law: 'five' }), false);
        assert.equal(matchesLegacyDefaults({ ...base, tenFormulas: [2] }), false);
        assert.equal(matchesLegacyDefaults({}), false);
    });
});

describe('nextStage', () => {
    it('advances by one and ends at 12', () => {
        assert.equal(nextStage(1), 2);
        assert.equal(nextStage(11), 12);
        assert.equal(nextStage(12), null);
        assert.equal(nextStage(0), null);
        assert.equal(nextStage(null), null);
    });
});

describe('readPassedStages', () => {
    it('reads a stored list sorted and without duplicates', () => {
        assert.deepEqual(readPassedStages('[3,1,3,12]'), [1, 3, 12]);
    });

    it('drops entries outside the ladder', () => {
        assert.deepEqual(readPassedStages('[0,1,13,"2",2.5,null,4]'), [1, 4]);
    });

    it('reads corrupt or foreign progress as empty', () => {
        ['', '{', 'null', '7', '{"1":true}', '"abc"', null, undefined, 12].forEach((raw) => assert.deepEqual(readPassedStages(raw), []));
    });
});

describe('resumeStage', () => {
    it('keeps an unpassed stage', () => {
        assert.equal(resumeStage(4, [1, 2, 3]), 4);
    });

    it('moves a passed stage to the next unpassed one after it', () => {
        assert.equal(resumeStage(4, [4]), 5);
        assert.equal(resumeStage(4, [4, 5, 6]), 7);
        assert.equal(resumeStage(1, [1, 2, 4]), 3);
    });

    it('keeps the stored stage when nothing after it is open', () => {
        assert.equal(resumeStage(12, [12]), 12);
        assert.equal(resumeStage(10, [10, 11, 12]), 10);
    });
});

describe('start screen markup', () => {
    it('renders the same ladder rows the script applies', () => {
        const view = readFileSync(new URL('../../resources/views/pages/games/free/mental-arithmetic.blade.php', import.meta.url), 'utf8');
        const block = /\$stageRows = \[([\s\S]*?)\n    \];/.exec(view)[1];
        const rows = [...block.matchAll(/\[(\d+), '(\w+)', (\d+), (\d+), (\d+)\]/g)]
            .map(([, id, law, digits, numbers, pause]) => [Number(id), law, Number(digits), Number(numbers), Number(pause)]);

        assert.deepEqual(rows, STAGES.map(({ id, law, digits, numbers, pause_ms }) => [id, law, digits, numbers, pause_ms]));
    });
});
