import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

/**
 * A grouping set of picture cards carries no caption, so its projected prompt is an image with an
 * empty text. The server sends `imageUrl` for it; these two clients dropped every such question at
 * their entry gate, which took all 22 published picture sets out of both advertised games. The
 * blocks are read from the shipped files, never retyped: reverting either gate reddens a case.
 */

const read = (relative) => readFileSync(new URL(`../../${relative}`, import.meta.url), 'utf8');

const block = (relative, from, to) => {
    const source = read(relative);
    const start = source.indexOf(from);
    const end = source.indexOf(to, start);

    assert.ok(start !== -1 && end > start, `${relative}: ${from.trim().slice(0, 40)} not found`);

    return source.slice(start, end);
};

describe('the tug of war question list', () => {
    const slice = `function sanitizeQuestions(data) {\n${block(
        'resources/tug-of-war/script.js',
        '    if (!Array.isArray(data)) return [];',
        '  resetQuestionOrders() {',
    ).replace(/\n\s*}\s*$/, '\n')}\n}\nsanitizeQuestions`;

    const sanitize = (data) => vm.runInNewContext(slice, { Set, Array, Object })(data);

    it('keeps a picture card that has no caption', () => {
        const kept = sanitize([
            { question: '', h: '8nc5u5', options: ['Mevalar', 'Sabzavotlar'], imageUrl: 'https://cdn/x.webp' },
        ]);

        assert.equal(kept.length, 1);
        assert.equal(kept[0].imageUrl, 'https://cdn/x.webp');
        assert.equal(kept[0].question, '');
    });

    it('keeps a captioned question', () => {
        const kept = sanitize([{ question: 'Olma nima?', h: 'abc123', options: ['Meva', 'Sabzavot'] }]);

        assert.equal(kept.length, 1);
        assert.equal(kept[0].question, 'Olma nima?');
    });

    it('drops a card with neither caption nor picture', () => {
        assert.equal(sanitize([{ question: '', h: 'abc123', options: ['Meva', 'Sabzavot'] }]).length, 0);
    });

    it('still drops a card with no answer hash or no options', () => {
        assert.equal(
            sanitize([
                { question: '', h: '', options: ['Meva', 'Sabzavot'], imageUrl: 'https://cdn/x.webp' },
                { question: '', h: 'abc123', options: [], imageUrl: 'https://cdn/x.webp' },
            ]).length,
            0,
        );
    });
});

describe('the wheel question list', () => {
    const slice = `const normalizeText = (value) => (value ?? "").toString().trim();\n`
        + `function normalizeQuestion(question, index = 0) {\n${block(
            'resources/js/baraban.js',
            '        if (!question || typeof question !== "object") {',
            '        const normalized = {',
        )}        return { prompt, imageUrl: normalizeText(question.imageUrl || question.questionImage) };\n}\nnormalizeQuestion`;

    const normalize = (question) => vm.runInNewContext(slice, { Array, Object, Boolean })(question);

    it('keeps a picture card that has no caption', () => {
        const kept = normalize({ type: 'test', format: 'image', prompt: '', imageUrl: 'https://cdn/x.webp' });

        assert.notEqual(kept, null);
        assert.equal(kept.imageUrl, 'https://cdn/x.webp');
    });

    it('keeps a captioned question', () => {
        assert.notEqual(normalize({ type: 'test', prompt: 'Olma nima?' }), null);
    });

    it('drops a card with neither caption nor picture', () => {
        assert.equal(normalize({ type: 'test', prompt: '' }), null);
    });
});
