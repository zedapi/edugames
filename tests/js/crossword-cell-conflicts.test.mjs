import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

import * as utils from '../../resources/js/materials/utils.js';

const source = readFileSync(new URL('../../resources/js/materials/crossword.js', import.meta.url), 'utf8');
const fixtures = JSON.parse(readFileSync(new URL('./fixtures/crossword-letter-token-layout.json', import.meta.url), 'utf8'));

function loadFactory() {
    const modules = {
        './utils': utils,
        './pdf-helpers': { setPdfFont: () => {} },
        './attempt': { awaitAttempt: async (payload) => payload, pendingAttempt: () => null },
    };
    const script = source.replace(
        /import\s*\{([\s\S]*?)\}\s*from\s*'([^']+)';/g,
        (_, names, path) => `const {${names}} = __modules[${JSON.stringify(path)}];`,
    );
    const context = { window: {}, __modules: modules };
    vm.runInNewContext(script, context);

    return context.window.crosswordMaterial;
}

function component(data, labels = {}) {
    const instance = loadFactory()({ mode: 'view', labels, savedMaterial: { payload: { data } } });
    instance.$nextTick = () => {};
    instance.$refs = {};

    return instance;
}

function clone(value) {
    return JSON.parse(JSON.stringify(value));
}

function word(data, text) {
    return data.grid.words.find((item) => item.word === text);
}

function column(data, x, from, length) {
    return Array.from({ length }, (_, index) => data.grid.cells[from + index]?.[x] ?? null);
}

function disagreements(data) {
    const seen = new Map();
    const found = [];

    data.grid.words.forEach((item) => {
        utils.crosswordWordTokens(item).forEach((letter, index) => {
            const x = item.direction === 'down' ? item.x : item.x + index;
            const y = item.direction === 'down' ? item.y + index : item.y;
            const key = `${x}:${y}`;

            if (seen.has(key) && seen.get(key) !== letter) {
                found.push(key);
            }

            seen.set(key, letter);
        });
    });

    return found;
}

describe('crossword letter-token layouts', () => {
    it('keeps an imported letter-token down word where its crossings agree', () => {
        const data = component(null).normalizeData(clone(fixtures.legacyStored));

        assert.equal(word(data, 'MASHINA').y, 0);
        assert.deepEqual(column(data, 12, 0, 7), ['M', 'A', 'S', 'H', 'I', 'N', 'A']);
        assert.deepEqual(disagreements(data), []);
    });

    it('repairs the AASHINA page payload on render instead of keeping the conflict', () => {
        const data = component(null).normalizeData(clone(fixtures.servedBeforeFix));

        assert.equal(word(data, 'MASHINA').y, 0);
        assert.deepEqual(column(data, 12, 0, 7), ['M', 'A', 'S', 'H', 'I', 'N', 'A']);
        assert.deepEqual(disagreements(data), []);
    });

    it('never moves a down word onto a cell a crossing word fills differently', () => {
        const data = {
            grid: {
                width: 3,
                height: 5,
                cells: [
                    ['X', 'A', 'Y'],
                    [null, 'Q', null],
                    [null, 'A', null],
                    ['P', 'B', 'R'],
                    [null, 'C', null],
                ],
                words: [
                    { word: 'XAY', clue: 'one', x: 0, y: 0, direction: 'across', number: 1, length: 3 },
                    { word: 'ABC', clue: 'two', x: 1, y: 0, direction: 'down', number: 2, length: 3 },
                    { word: 'PZR', clue: 'three', x: 0, y: 3, direction: 'across', number: 3, length: 3 },
                ],
            },
        };

        const normalized = component(null).normalizeData(clone(data));

        assert.equal(word(normalized, 'ABC').y, 0);
        assert.deepEqual(disagreements(normalized), []);
    });
});

describe('editing an imported letter-token crossword', () => {
    it('applies unchanged words without a false length mismatch', () => {
        const toasts = [];
        globalThis.window = { dispatchEvent: (event) => toasts.push(event.detail) };

        try {
            const instance = component(clone(fixtures.legacyStored), { editsApplied: 'applied', lengthMismatch: 'mismatch' });
            instance.init();
            instance.toggleEdit();
            instance.applyEdits();

            assert.deepEqual(toasts.map((toast) => toast.message), ['applied']);
            assert.equal(word(instance.data, 'MASHINA').length, 7);
            assert.deepEqual(column(instance.data, 12, 0, 7), ['M', 'A', 'S', 'H', 'I', 'N', 'A']);
        } finally {
            delete globalThis.window;
        }
    });
});

describe('typing into an imported letter-token entry', () => {
    function entryInputs(instance, target) {
        return instance.cellsForWord(target).map((cell) => instance.inputs[instance.cellKey(cell.row, cell.col)] || '');
    }

    it('fills one letter per cell when a whole word is pasted or swiped in', () => {
        const instance = component(clone(fixtures.legacyStored));
        instance.init();
        instance.$root = { querySelector: () => null };
        const target = word(instance.data, 'MASHINA');

        instance.activateCell(target.y, target.x, { preferredDirection: 'down', focus: false });
        instance.handleCellPaste(target.y, target.x, { preventDefault() {}, clipboardData: { getData: () => 'mashina' } });

        assert.deepEqual(entryInputs(instance, target), ['M', 'A', 'S', 'H', 'I', 'N', 'A']);
        assert.equal(instance.entryCorrect('down', target.number), true);

        instance.inputs = {};
        instance.activateCell(target.y, target.x, { preferredDirection: 'down', focus: false });
        instance.handleCellInput(target.y, target.x, { target: { value: 'mashina' } });

        assert.deepEqual(entryInputs(instance, target), ['M', 'A', 'S', 'H', 'I', 'N', 'A']);
    });

    it('keeps digraph cells for a digraph entry', () => {
        const data = {
            grid: {
                width: 3,
                height: 1,
                cells: [['SH', 'A', 'R']],
                words: [{ word: 'SHAR', clue: 'ball', x: 0, y: 0, direction: 'across', number: 1, length: 3 }],
            },
            metadata: {},
        };
        const instance = component(clone(data));
        instance.init();
        instance.$root = { querySelector: () => null };
        const target = word(instance.data, 'SHAR');

        instance.activateCell(0, 0, { preferredDirection: 'across', focus: false });
        instance.handleCellPaste(0, 0, { preventDefault() {}, clipboardData: { getData: () => 'shar' } });

        assert.deepEqual(entryInputs(instance, target), ['SH', 'A', 'R']);
    });
});

describe('crossword with a stored crossing conflict', () => {
    const conflicting = {
        grid: {
            width: 3,
            height: 3,
            cells: [['C', 'A', 'T'], [null, 'X', null], [null, 'E', null]],
            words: [
                { word: 'CAT', clue: 'pet', x: 0, y: 0, direction: 'across', number: 1, length: 3 },
                { word: 'OXE', clue: 'bad', x: 1, y: 0, direction: 'down', number: 2, length: 3 },
            ],
        },
        metadata: {},
    };

    it('flags both clues and accepts either letter in the shared cell', () => {
        const instance = component(clone(conflicting), { across: 'Across', down: 'Down' });
        instance.init();

        assert.deepEqual([...instance.conflictClues()], ['1 (Across)', '2 (Down)']);
        assert.equal(instance.cellInfo(0, 1).conflict, true);

        instance.inputs = { '0:0': 'C', '0:1': 'A', '0:2': 'T' };
        assert.equal(instance.entryCorrect('across', 1), true);
        assert.equal(instance.isCellCorrect(0, 1), true);
        assert.equal(instance.entryCorrect('down', 2), false);

        instance.inputs = { '0:1': 'O', '1:1': 'X', '2:1': 'E' };
        assert.equal(instance.entryCorrect('down', 2), true);
        assert.equal(instance.isCellCorrect(0, 1), true);

        instance.showAnswers = true;
        assert.equal(instance.displayCellValue(0, 1), 'A/O');
    });

    it('lets both crossing clues turn correct so the puzzle can be completed', () => {
        const instance = component(clone(conflicting), { across: 'Across', down: 'Down' });
        instance.init();

        for (const shared of ['A', 'O']) {
            instance.inputs = { '0:0': 'C', '0:1': shared, '0:2': 'T', '1:1': 'X', '2:1': 'E' };
            assert.equal(instance.entryCorrect('across', 1), true, `across with ${shared}`);
            assert.equal(instance.entryCorrect('down', 2), true, `down with ${shared}`);
        }

        instance.inputs = { '0:0': 'C', '0:1': 'Z', '0:2': 'T', '1:1': 'X', '2:1': 'E' };
        assert.equal(instance.entryCorrect('across', 1), false);
        assert.equal(instance.entryCorrect('down', 2), false);

        instance.inputs = { '0:0': 'K', '0:1': 'A', '0:2': 'T', '1:1': 'X', '2:1': 'E' };
        assert.equal(instance.entryCorrect('across', 1), false);
        assert.equal(instance.entryCorrect('down', 2), true);
    });

    it('prints the same A/O answer in the PDF key as on screen, fitted to the cell', () => {
        const instance = component(clone(conflicting), { across: 'Across', down: 'Down' });
        instance.init();
        let fontSize = 0;
        const printed = [];
        const doc = {
            setDrawColor() {},
            setLineWidth() {},
            setFillColor() {},
            rect() {},
            setTextColor() {},
            setFontSize(size) { fontSize = size; },
            getTextWidth(text) { return text.length * fontSize * 0.2; },
            text(text) { printed.push({ text, width: String(text).length * fontSize * 0.2 }); },
        };
        const cell = 8;

        instance.drawPdfGrid(doc, instance.data.grid, 0, 0, cell, true);

        const letters = printed.filter((item) => !/^\d+$/.test(item.text)).map((item) => item.text);
        assert.deepEqual(letters.sort(), ['A/O', 'C', 'E', 'T', 'X']);
        assert.ok(printed.find((item) => item.text === 'A/O').width <= cell * 0.85);
    });

    it('reports no conflict for a clean layout', () => {
        const instance = component(clone(fixtures.legacyStored), { across: 'Across', down: 'Down' });
        instance.init();

        assert.deepEqual([...instance.conflictClues()], []);
    });
});
