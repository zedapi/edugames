import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { fractionHeight, hasFraction, lettersIn, runsOf, tied, writeIn, written } from '../../../resources/js/lessons/scenes/fraction.js';
import { markupOf } from '../../../resources/js/lessons/scenes/shapes.js';
import { lengthOf } from '../../../resources/js/lessons/scenes/support.js';

const textsOf = (markup) => [...markup.matchAll(/<text x="([-\d.]+)" y="([-\d.]+)" font-size="([\d.]+)"[^>]*>([^<]*)<\/text>/g)].map(([, x, y, size, text]) => ({ x: Number(x), y: Number(y), size: Number(size), text: text.replace('&lt;', '<') }));
const barsOf = (markup) => [...markup.matchAll(/<rect x="([-\d.]+)" y="([-\d.]+)" width="([\d.]+)" height="([\d.]+)"/g)].map((found) => found.slice(1).map(Number));

describe('fractions in a line', () => {
    it('finds every fraction and nothing else', () => {
        assert.deepEqual(runsOf('3/8 + 12/100 = ?'), [{ top: '3', low: '8' }, ' + ', { top: '12', low: '100' }, ' = ?']);
        ['6 km/soat', '1/2/3', '0,5/3', '1234/5', '36 : 4'].forEach((text) => assert.equal(hasFraction(text), false, text));
    });

    it('writes the same markup as the server and escapes the rest', () => {
        assert.equal(written('3/4 <'), '<span class="ls-frac"><span>3/4</span><span aria-hidden="true" data-top="3" data-low="4"></span></span> &lt;');
    });

    it('counts a fraction by its longer number', () => {
        assert.equal(lettersIn('3/8 + 12/15'), 6);
        assert.ok(lengthOf('3/8', 100) < lengthOf('3 8', 100));
    });
});

describe('fractions in a scene', () => {
    it('stacks the numbers over a bar, in the middle of the line', () => {
        const markup = markupOf({ shape: 'text', text: '3/8', size: 100, w: 200 });
        const [top, low] = textsOf(markup);
        const [[left, , width]] = barsOf(markup);

        assert.deepEqual([top.text, low.text], ['3', '8']);
        assert.ok(low.y - top.y > top.size * 0.95, 'the numbers touch');
        assert.ok(Math.abs(left + width / 2) < 0.1);
        assert.ok(fractionHeight(100) < 160 && low.y - top.y + top.size * 0.72 <= fractionHeight(100) + 0.1);
    });

    it('keeps the parts of a calculation apart and inside their length', () => {
        ['3/8 + 2/8 = 5/8', '11/12 − 5/12', '? < 1/10', '1/4'].forEach((text) => {
            ['start', undefined].forEach((align) => {
                const markup = markupOf({ shape: 'text', text, size: 60, w: lengthOf(text, 60), align });
                const spans = [
                    ...barsOf(markup).map(([x, , width]) => [x, x + width]),
                    ...textsOf(markup).filter(({ size }) => size === 60).map(({ x, text: words }) => [x - lengthOf(words, 60) / 2, x + lengthOf(words, 60) / 2]),
                ].sort((a, b) => a[0] - b[0]);

                assert.ok(spans[0][0] >= -lengthOf(text, 60) / 2 - 0.1 && spans.at(-1)[1] <= lengthOf(text, 60) / 2 + 0.1, text);
                spans.slice(1).forEach(([from], index) => assert.ok(from > spans[index][1] + 5, `${text}: parts touch`));
            });
        });
    });

    it('keeps a short sum in one piece and lets a long one break', () => {
        const shown = (text) => {
            const node = {};
            writeIn(node, text);

            return (node.textContent ?? node.innerHTML).replaceAll('\u00A0', '_');
        };

        assert.equal(tied('Endi 7 − 3 = ? Ayting.').replaceAll('\u00A0', '_'), 'Endi 7_−_3_=_? Ayting.');
        assert.equal(shown('Javob: 2 · 3 = 6.'), 'Javob: 2_·_3_=_6.');
        assert.equal(shown('Answer: 2 × 3 = 6.'), 'Answer: 2_×_3_=_6.');
        assert.equal(shown('Look: 12 ÷ 4 = 3'), 'Look: 12_÷_4_=_3');
        assert.equal(shown('25 + 17 + 30 = 72'), '25 + 17 + 30 = 72');
        assert.equal(shown('5 ta olma va 3 ta nok'), '5 ta olma va 3 ta nok');
        assert.match(shown('Demak, 2/9 + 5/9.'), /^Demak, <span class="ls-frac">.*<\/span>_\+_<span class="ls-frac">.*<\/span>\.$/);
    });

    it('draws a fraction in a pill and in a bar too', () => {
        [{ shape: 'pill', tone: 'blue', w: 200, h: 120, text: '1/3', size: 50 }, { shape: 'bar', tone: 'sun', w: 200, h: 120, text: '1/3', size: 50 }]
            .forEach((part) => assert.deepEqual(textsOf(markupOf(part)).map(({ text }) => text), ['1', '3']));
    });
});
