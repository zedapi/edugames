import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { bootQuizMathJax, findMathSpans, renderApostropheBackticks } from '../../resources/js/lib/quiz-mathjax.js';

/*
 * Uzbek text writes the modifier apostrophe as a backtick (qo`shimcha, bo`lim).
 * The old pairing regex /`([^`]+)`/ turned two such apostrophes into an
 * AsciiMath span and collapsed the words between them into math garbage.
 * These tests lock the rule: letter`letter is never a delimiter, while a
 * backtick pair around real math keeps rendering.
 */

const bodies = (text) => findMathSpans(text).map((span) => span.body);

describe('findMathSpans', () => {
    it('never pairs apostrophe backticks between Latin letters', () => {
        assert.deepEqual(bodies('qo`shimcha savol va bo`lim'), []);
        assert.deepEqual(bodies("to`g`ri javobni belgilang"), []);
    });

    it('never pairs apostrophe backticks between Cyrillic or accented letters', () => {
        assert.deepEqual(bodies('қў`шимча савол ва бў`лим'), []);
        assert.deepEqual(bodies('groß`artig für`chterlich'), []);
    });

    it('still recognizes a whitespace-delimited math span', () => {
        assert.deepEqual(bodies('Solve `x^2+1=0` now'), ['x^2+1=0']);
    });

    it('still recognizes a formula-only string and punctuation-adjacent spans', () => {
        assert.deepEqual(bodies('`(a+b)/2`'), ['(a+b)/2']);
        assert.deepEqual(bodies('Natija: (`a/b`).'), ['a/b']);
        assert.deepEqual(bodies('`ax`'), ['ax']);
    });

    it('keeps real math while ignoring apostrophes in the same text', () => {
        assert.deepEqual(bodies('qo`shimcha misol `2x+2` va bo`lim'), ['2x+2']);
        assert.deepEqual(bodies('bo`limni toping: `x^2` va `y_1`'), ['x^2', 'y_1']);
    });

    it('closes a span on the backtick a suffix follows, as in `x`ni toping', () => {
        assert.deepEqual(bodies('Tenglamani yeching: `x`ni toping'), ['x']);
        assert.deepEqual(bodies('`x`ni toping va `y`ni yozing'), ['x', 'y']);
        assert.deepEqual(bodies('qo`shimcha: `2x`ni hisoblang va bo`lim'), ['2x']);
    });

    it('treats an escaped backtick as a literal character, never a delimiter', () => {
        assert.deepEqual(bodies('Yozing: \\`x\\` belgisi'), []);
        assert.deepEqual(bodies('`a\\`b`'), ['a\\`b']);
        assert.deepEqual(bodies('yo\\\\`x`'), ['x']);
    });

    it('never pairs backticks across a line break', () => {
        assert.deepEqual(bodies('Savol: `x^2\ny = 1` javob'), []);
        assert.deepEqual(bodies('Birinchi qator qo`\nikkinchi qatorda bo`'), []);
        assert.deepEqual(bodies('Savol:\n`x^2`\nJavob: `4`'), ['x^2', '4']);
    });

    it('reports delimiter offsets that include the backticks', () => {
        assert.deepEqual(findMathSpans('a `b` c'), [{ start: 2, end: 5, body: 'b' }]);
    });
});

/*
 * The scanner only refuses to pair an apostrophe backtick; without this step the
 * refused character still reached the page, so 96 tug-of-war and 4 tickets sets
 * printed qo`shimcha with a visible delimiter instead of an apostrophe.
 */
describe('renderApostropheBackticks', () => {
    it('renders a refused backtick as the apostrophe it stands for', () => {
        assert.equal(renderApostropheBackticks('qo`shimcha savol'), "qo'shimcha savol");
        assert.equal(renderApostropheBackticks('to`g`ri javobni belgilang'), "to'g'ri javobni belgilang");
        assert.equal(renderApostropheBackticks('қў`шимча савол'), "қў'шимча савол");
    });

    it('leaves a CJK-adjacent delimiter raw, because that script has no backtick apostrophe', () => {
        assert.equal(renderApostropheBackticks('把`(3)/(50)`化成小數是'), '把`(3)/(50)`化成小數是');
        assert.equal(renderApostropheBackticks('式`x^2`は'), '式`x^2`は');
    });

    it('needs both neighbours in a script that writes the apostrophe this way', () => {
        assert.equal(renderApostropheBackticks('groß`artig'), "groß'artig");
        assert.equal(renderApostropheBackticks('бў`лим'), "бў'лим");
        assert.equal(renderApostropheBackticks('式`x^2`は'), '式`x^2`は');
    });

    it('leaves a backtick that is not an apostrophe untouched', () => {
        assert.equal(renderApostropheBackticks('x = ` foo'), 'x = ` foo');
        assert.equal(renderApostropheBackticks('`'), '`');
        assert.equal(renderApostropheBackticks('a`'), 'a`');
        assert.equal(renderApostropheBackticks('`b'), '`b');
    });

    it('leaves an escaped backtick as the literal character', () => {
        assert.equal(renderApostropheBackticks('yoz\\`ing'), 'yoz\\`ing');
    });

    it('passes text without a backtick through unchanged', () => {
        assert.equal(renderApostropheBackticks('Tenglamani yeching'), 'Tenglamani yeching');
        assert.equal(renderApostropheBackticks(''), '');
        assert.equal(renderApostropheBackticks(null), '');
    });

    it('agrees with the scanner: every backtick it rewrites is one no span covers', () => {
        const text = 'qo`shimcha misol `2x+2` va bo`lim';
        const covered = new Set();

        for (const span of findMathSpans(text)) {
            for (let i = span.start; i < span.end; i += 1) {
                covered.add(i);
            }
        }

        const rewritten = [...text].map((ch, i) => (ch === '`' && !covered.has(i) ? i : null)).filter((i) => i !== null);

        assert.deepEqual(rewritten, [2, 29]);
        assert.equal(renderApostropheBackticks(text), "qo'shimcha misol `2x+2` va bo'lim");
    });
});

describe('bootQuizMathJax', () => {
    const boot = (ignored) => {
        const loaded = [];
        const node = { nodeValue: '`x^2`', parentElement: { tagName: 'LI', closest: (selector) => (ignored && selector === '.asciimath2jax_ignore' ? {} : null) } };

        globalThis.window = { setTimeout };
        globalThis.NodeFilter = { SHOW_TEXT: 4, FILTER_ACCEPT: 1, FILTER_REJECT: 2 };
        globalThis.HTMLScriptElement = class {};
        globalThis.document = {
            body: {},
            head: { appendChild: (script) => loaded.push(script.src) },
            querySelector: (selector) => (selector.startsWith('meta') ? { content: '/mathjax.js' } : null),
            createElement: () => ({ dataset: {}, addEventListener() {} }),
            createTreeWalker: (root, show, filter) => {
                const nodes = [node].filter((candidate) => filter.acceptNode(candidate) === 1);

                return { nextNode() { this.currentNode = nodes.shift(); return Boolean(this.currentNode); } };
            },
        };

        try {
            bootQuizMathJax();

            return loaded;
        } finally {
            delete globalThis.window;
            delete globalThis.document;
            delete globalThis.NodeFilter;
            delete globalThis.HTMLScriptElement;
        }
    };

    it('does not load the library for math under an ignored element, and does otherwise', () => {
        assert.deepEqual(boot(true), []);
        assert.deepEqual(boot(false), ['/mathjax.js']);
    });
});
