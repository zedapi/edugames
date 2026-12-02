import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';
import { jsPDF } from 'jspdf';

const source = readFileSync(new URL('../../resources/js/materials/math-crossword.js', import.meta.url), 'utf8');
const stylesheet = readFileSync(new URL('../../resources/css/materials.css', import.meta.url), 'utf8');

const MM_PER_PT = 25.4 / 72;
const ADVANCE_EM = 0.6;

function component(data) {
    const script = source.replace(
        /import\s*\{([\s\S]*?)\}\s*from\s*'([^']+)';/g,
        (_, names) => `const {${names}} = __stubs;`,
    );
    const context = { window: {}, __stubs: { cleanPdfText: (value) => String(value ?? ''), setPdfFont: () => {} } };
    vm.runInNewContext(script, context);
    const instance = context.window.mathCrosswordMaterial({ mode: 'view', savedMaterial: { payload: { data } } });
    instance.$nextTick = () => {};
    instance.$refs = {};

    return instance;
}

function recordingDoc() {
    let fontSize = 12;
    const texts = [];

    return {
        texts,
        setLineWidth() {},
        saveGraphicsState() {},
        restoreGraphicsState() {},
        setDrawColor() {},
        setFillColor() {},
        setTextColor() {},
        rect() {},
        setFontSize(size) {
            fontSize = size;
        },
        getTextWidth(text) {
            return String(text).length * fontSize * ADVANCE_EM * MM_PER_PT;
        },
        text(text, x, y, options = {}) {
            texts.push({ text, x, fontSize, width: String(text).length * fontSize * ADVANCE_EM * MM_PER_PT, scale: options.horizontalScale ?? 1, });
        },
    };
}

const SIX_DIGIT = {
    grid: {
        width: 5,
        height: 1,
        cells: [['517260', '/', '30', '=', '17242']],
        words: [{ word: '517260/30=17242', clue: '517260 / __ = __', x: 0, y: 0, direction: 'across', length: 5, number: 1 }],
        hiddenCells: ['0:2', '0:4'],
    },
};

describe('math crossword PDF export glyphs', () => {
    it('draws a six-digit given at 7 pt or more, condensed to fit inside its cell', () => {
        const cell = 5.14;
        const instance = component(SIX_DIGIT);
        const doc = recordingDoc();

        instance.drawPdfGrid(doc, SIX_DIGIT.grid, 0, 0, cell, true);

        const given = doc.texts.find(({ text }) => text === '517260');
        assert.ok(given, 'the six-digit given is drawn');

        for (const glyph of doc.texts) {
            assert.ok(glyph.fontSize >= 7, `${glyph.text} drawn at ${glyph.fontSize} pt`);

            const left = glyph.x - Math.floor(glyph.x / cell) * cell;
            const right = cell - left - glyph.width * glyph.scale;
            assert.ok(left >= 0 && right >= 0, `${glyph.text} stays inside its cell`);
            assert.ok(Math.abs(left - right) < 0.01, `${glyph.text} is centred in its cell`);
        }
    });
});

function horizontalScaleAt(stream, marker) {
    const stack = [];
    let scale = 100;

    for (const line of stream.slice(0, stream.indexOf(marker)).split('\n')) {
        if (line === 'q') stack.push(scale);
        if (line === 'Q') scale = stack.pop() ?? 100;
        const match = line.match(/^([\d.]+) Tz$/);
        if (match) scale = Number(match[1]);
    }

    return scale;
}

describe('math crossword PDF export text state', () => {
    it('leaves text drawn after the grid, such as the footer, at full width', () => {
        const instance = component(SIX_DIGIT);
        const doc = new jsPDF({ unit: 'mm', format: 'a4', compress: false });

        instance.drawPdfGrid(doc, SIX_DIGIT.grid, 10, 10, 5.14, true);
        doc.text('FOOTER', 10, 280);

        const stream = doc.output();
        assert.match(stream, /\d Tz/);
        assert.equal(horizontalScaleAt(stream, '(FOOTER) Tj'), 100);
    });
});

describe('math crossword print stylesheet', () => {
    it('condenses printed tokens without typed CSS division, which Firefox before 158 and Safari before 26 lack', () => {
        const start = stylesheet.indexOf('.math-crossword-stage .crossword-cell-input,');
        const rules = stylesheet.slice(start, stylesheet.indexOf('/* Screen-only helpers', start));

        assert.match(rules, /transform: scaleX\(/);
        assert.doesNotMatch(rules, /calc\([^;]*\/\s*\d+(\.\d+)?(pt|px|mm)\b/);
        assert.doesNotMatch(rules, /calc\(1px \/ 1px\)/);
    });
});
