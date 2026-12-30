import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { countLines, cutText, fitNames, fitText } from '../../resources/js/grouping/text.js';

const measure = (text) => [...text].length * 0.5;

describe('text in a box', () => {
    it('is counted by lines the way a browser wraps it', () => {
        assert.deepEqual(countLines('aa bb cc', 2.5, measure), { lines: 2, broken: false });
        assert.deepEqual(countLines('aa\nbb', 10, measure), { lines: 2, broken: false });
        assert.deepEqual(countLines('aaaaaaaaaa', 2.5, measure), { lines: 2, broken: true });
    });

    it('takes the largest size that fits without a broken word', () => {
        assert.deepEqual(fitText({ text: 'Sher', width: 201, height: 60, min: 20, max: 44, measure }), { size: 44, lines: 1, fits: true });
        assert.equal(fitText({ text: 'Umurtqasizlar', width: 131, height: 200, min: 16, max: 44, measure }).size, 20);
        assert.deepEqual(fitText({ text: 'a'.repeat(300), width: 101, height: 60, min: 16, max: 17, measure }), { size: 16, lines: 25, fits: false });
    });

    it('is cut at its end, or at its beginning when asked', () => {
        const given = { text: 'abcdefghijklmnop', width: 81, size: 16, most: 1, measure };

        assert.equal(cutText(given), 'abcdefghi…');
        assert.equal(cutText({ ...given, end: true }), '…\u2060ijklmnop');
    });

    it('keeps the ends of two names with one beginning', () => {
        const names = ['Uzun nom bilan boshlangan birinchi guruh', 'Uzun nom bilan boshlangan ikkinchi guruh', 'Mevalar'];
        const boxes = names.map(() => ({ width: 129, most: 1, max: 20 }));
        const fitted = fitNames({ names, boxes, measure });

        assert.equal(fitted[2].text, 'Mevalar');
        assert.match(fitted[0].text, /^…/);
        assert.notEqual(fitted[0].text, fitted[1].text);
        assert.match(fitNames({ names: names.slice(1), boxes, measure })[0].text, /…$/);
    });
});
