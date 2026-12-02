import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/materials/math-crossword.js', import.meta.url), 'utf8');

const serverTokens = JSON.parse(readFileSync(new URL('./fixtures/math-crossword-tokens.json', import.meta.url), 'utf8'));

function component(data) {
    const script = source.replace(
        /import\s*\{([\s\S]*?)\}\s*from\s*'([^']+)';/g,
        (_, names) => `const {${names}} = {};`,
    );
    const context = { window: {} };
    vm.runInNewContext(script, context);
    const instance = context.window.mathCrosswordMaterial({ mode: 'view', savedMaterial: { payload: { data } } });
    instance.$nextTick = () => {};
    instance.$refs = {};

    return instance;
}

function crossing() {
    return {
        grid: {
            width: 5,
            height: 5,
            cells: [['12', '+', '3', '=', '15'], [null, null, null, null, '-'], [null, null, null, null, '3'], [null, null, null, null, '='], [null, null, null, null, '12']],
            words: [
                { word: '12+3=15', clue: '__ + 3 = 15', x: 0, y: 0, direction: 'across', length: 5, number: 1 },
                { word: '15 - 3 = 12', clue: '15 - 3 = __', x: 4, y: 0, direction: 'down', length: 5, number: 2 },
            ],
            hiddenCells: ['0:0', '4:4'],
        },
    };
}

describe('math crossword player tokenizer', () => {
    it('splits every expression into the same tokens as SavedMaterialService::splitMathCrosswordTokens', () => {
        const instance = component(crossing());

        for (const [input, expected] of serverTokens) {
            assert.deepEqual(Array.from(instance.splitTokens(input)), expected, JSON.stringify(input));
        }
    });

    it('renders a spaced expression "15 - 3 = 12" on the five cells the server laid out', () => {
        const data = crossing();
        const instance = component(data);
        instance.initializeGameplay();
        const down = data.grid.words[1];
        const cells = Array.from(instance.cellsForWord(down));

        assert.equal(cells.length, 5);
        assert.deepEqual(cells.map(({ row, col }) => instance.cellInfo(row, col)?.solution), ['15', '-', '3', '=', '12']);
        assert.equal(instance.cellInfo(4, 4).editable, true);
        assert.deepEqual(Array.from(instance.cellInfo(0, 4).entries, (entry) => entry.length), [5, 5]);
    });
});
