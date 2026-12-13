import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
    collectJeopardyErrors,
    jeopardyCategoryKey,
    jeopardyServerTarget,
} from '../../resources/jeopardy/builder-errors.js';
import { sortBuilderErrors } from '../../resources/js/lib/builder-error-reveal.js';

const CATEGORIES = ['Tarix', 'Geografiya', 'Matematika'];

const complete = (category, level) => ({
    content_type: 'text',
    content: `${category} ${level}`,
    image_caption: '',
    answer_text: `Javob ${level}`,
    temp_image_id: '',
    existing_media_id: '',
});

function boardInput(overrides = {}, cells = {}) {
    const categories = overrides.categories || CATEGORIES;

    return {
        title: 'Jeopardy taxtasi',
        description: 'Jeopardy taxtasi uchun qisqacha izoh.',
        gradeCount: 1,
        coverUploading: false,
        language: 'uz',
        languageCodes: ['uz', 'ru', 'en'],
        subjectId: '7',
        subjectIds: ['7', 'other'],
        categories,
        rows: 3,
        minCategories: 3,
        maxCategories: 5,
        maxCells: 30,
        questionAt: (index, level) => {
            const key = `${index}:${level}`;

            return Object.prototype.hasOwnProperty.call(cells, key) ? cells[key] : complete(categories[index], level);
        },
        ...overrides,
    };
}

const translate = (key, replacements = {}) => Object.entries(replacements)
    .reduce((message, [name, value]) => message.replace(`:${name}`, String(value)), `${key}${Object.keys(replacements).length ? ' :' + Object.keys(replacements)[0] : ''}`);

const errorsOf = (overrides, cells) => collectJeopardyErrors(boardInput(overrides, cells), translate);
const keysOf = (overrides, cells) => errorsOf(overrides, cells).map((entry) => entry.key);
const only = (overrides, cells) => {
    const errors = errorsOf(overrides, cells);
    assert.equal(errors.length, 1, JSON.stringify(errors.map((entry) => entry.key)));

    return errors[0];
};

describe('jeopardy collectErrors (brief BSV-03, BSV-13; parity D and shared rows)', () => {
    it('returns nothing for a valid board', () => {
        assert.deepEqual(errorsOf(), []);
    });

    it('needs a title, then at least 3 characters, and at most 150', () => {
        assert.deepEqual([only({ title: '   ' }).key, only({ title: '   ' }).message], ['title', 'title_required']);
        assert.equal(only({ title: ' ab ' }).message, 'title_min');
        assert.deepEqual(errorsOf({ title: 'abc' }), []);
        assert.equal(only({ title: 'x'.repeat(151) }).message, 'title_max 150');
        assert.deepEqual(errorsOf({ title: 'x'.repeat(150) }), []);
    });

    it('limits the description to 300 characters and refuses one under 20', () => {
        assert.deepEqual([only({ description: 'd'.repeat(301) }).key, only({ description: 'd'.repeat(301) }).message], ['description', 'description_max 300']);
        assert.deepEqual(errorsOf({ description: 'd'.repeat(300) }), []);
        assert.deepEqual([only({ description: '' }).key, only({ description: '' }).message], ['description', 'description_required']);
        assert.deepEqual([only({ description: 'd'.repeat(19) }).key, only({ description: 'd'.repeat(19) }).message], ['description', 'description_min 20']);
        assert.deepEqual(errorsOf({ description: 'd'.repeat(20) }), []);
    });

    it('needs a grade', () => {
        assert.deepEqual([only({ gradeCount: 0, subjectIds: null }).key, only({ gradeCount: 0, subjectIds: null }).message], ['grade', 'grade_required']);
    });

    it('blocks while the cover is uploading and anchors it at the cover', () => {
        const entry = only({ coverUploading: true });

        assert.deepEqual([entry.key, entry.message, entry.target], ['uploads', 'uploading', { type: 'field', name: 'cover' }]);
    });

    it('needs a language from the configured codes', () => {
        assert.equal(only({ language: '' }).message, 'language_required');
        assert.equal(only({ language: '', languageCodes: null }).message, 'language_required');
        assert.equal(only({ language: 'xx' }).key, 'language');
        assert.deepEqual(errorsOf({ language: 'ru' }), []);
    });

    it('needs a subject that belongs to the chosen grades', () => {
        assert.equal(only({ subjectId: '' }).message, 'subject_required');
        assert.deepEqual([only({ subjectId: '9' }).key, only({ subjectId: '9' }).message], ['subject', 'subject_grade']);
        assert.deepEqual(errorsOf({ subjectId: 'other' }), []);
    });

    it('needs between the minimum and the maximum number of categories', () => {
        const fewer = only({ categories: ['A', 'B'], minCategories: 3 });
        const more = errorsOf({ categories: ['A', 'B', 'C', 'D', 'E', 'F'], maxCells: 0 });

        assert.deepEqual([fewer.key, fewer.message, fewer.target], ['categories.min', 'min_categories_required 3', { type: 'field', name: 'board' }]);
        assert.deepEqual(more.map((entry) => [entry.key, entry.message]), [['categories.max', 'max_categories_reached 5']]);
    });

    it('refuses a board above the plan cell maximum', () => {
        const entry = only({ maxCells: 8 });

        assert.deepEqual([entry.key, entry.message, entry.target], ['board.max', 'plan_limit_reached 8', { type: 'field', name: 'board' }]);
        assert.deepEqual(errorsOf({ maxCells: 9 }), []);
        assert.deepEqual(errorsOf({ maxCells: 0 }), []);
    });

    it('flags an empty and an over-long category name at its header', () => {
        const empty = only({ categories: ['Tarix', '  ', 'Matematika'] });
        const long = only({ categories: ['Tarix', 'g'.repeat(121), 'Matematika'] });

        assert.deepEqual([empty.key, empty.message, empty.target], ['category.1', 'category_required', { type: 'category', index: 1 }]);
        assert.deepEqual([long.key, long.message], ['category.1', 'category_max 120']);
        assert.deepEqual(errorsOf({ categories: ['Tarix', 'g'.repeat(120), 'Matematika'] }), []);
    });

    it('flags the second of two categories the server folds to one name (spaces collapsed, case folded)', () => {
        const entry = only({ categories: ['Ona  tili', 'Tarix', 'ONA TILI'] });

        assert.deepEqual([entry.key, entry.message], ['category.2', 'category_duplicate']);
        assert.equal(jeopardyCategoryKey('  Ona \t TILI '), 'ona tili');
    });

    it('anchors an incomplete board at the first empty cell in reading order, once', () => {
        const errors = errorsOf({}, { '2:1': null, '0:2': null });

        assert.deepEqual(errors.map((entry) => [entry.key, entry.message, entry.target.slot]), [['board.incomplete', 'complete_board', '2:1']]);
    });

    it('needs the text question prompt and limits it to 2000 characters', () => {
        assert.deepEqual(keysOf({}, { '1:2': { ...complete('Geografiya', 2), content: ' ' } }), ['cell.1:2.prompt']);
        assert.equal(only({}, { '1:2': { ...complete('Geografiya', 2), content: 'p'.repeat(2001) } }).message, 'prompt_max 2000');
        assert.equal(only({}, { '1:2': { ...complete('Geografiya', 2), content: ' ' } }).message, 'question_required');
        assert.deepEqual(errorsOf({}, { '1:2': { ...complete('Geografiya', 2), content: 'p'.repeat(2000) } }), []);
    });

    it('needs an image on an image question, from a fresh upload or the stored media', () => {
        const image = { ...complete('Tarix', 1), content_type: 'image', content: '' };

        assert.deepEqual([only({}, { '0:1': image }).key, only({}, { '0:1': image }).message], ['cell.0:1.image', 'image_required']);
        assert.deepEqual(errorsOf({}, { '0:1': { ...image, temp_image_id: 'temp-uuid' } }), []);
        assert.deepEqual(errorsOf({}, { '0:1': { ...image, existing_media_id: 'media-uuid' } }), []);
    });

    it('limits the caption to 255 characters', () => {
        assert.deepEqual([only({}, { '0:3': { ...complete('Tarix', 3), image_caption: 'c'.repeat(256) } }).key, only({}, { '0:3': { ...complete('Tarix', 3), image_caption: 'c'.repeat(256) } }).message], ['cell.0:3.caption', 'caption_max 255']);
        assert.deepEqual(errorsOf({}, { '0:3': { ...complete('Tarix', 3), image_caption: 'c'.repeat(255) } }), []);
    });

    it('needs the answer and limits it to 2000 characters', () => {
        assert.deepEqual([only({}, { '2:3': { ...complete('Matematika', 3), answer_text: '' } }).key, only({}, { '2:3': { ...complete('Matematika', 3), answer_text: '' } }).message], ['cell.2:3.answer', 'answer_required']);
        assert.equal(only({}, { '2:3': { ...complete('Matematika', 3), answer_text: 'a'.repeat(2001) } }).message, 'answer_max 2000');
        assert.deepEqual(errorsOf({}, { '2:3': { ...complete('Matematika', 3), answer_text: 'a'.repeat(2000) } }), []);
    });

    it('lists every error in page order: meta fields, board header, category headers, then cells row by row and prompt before answer', () => {
        const errors = errorsOf({
            title: '',
            description: 'd'.repeat(301),
            gradeCount: 0,
            subjectIds: null,
            coverUploading: true,
            language: '',
            subjectId: '',
            categories: ['Tarix', 'tarix', 'Matematika', 'Fizika', 'Kimyo', 'Biologiya'],
            maxCells: 0,
        }, {
            '1:1': { ...complete('tarix', 1), content: '', answer_text: '' },
            '0:2': null,
        });
        const keys = errors.map((entry) => entry.key);

        assert.deepEqual(keys, ['title', 'description', 'grade', 'uploads', 'language', 'subject', 'categories.max', 'category.1', 'cell.1:1.prompt', 'cell.1:1.answer', 'board.incomplete']);
        assert.deepEqual(sortBuilderErrors([...errors].reverse()).map((entry) => entry.key), keys);
    });

    it('never reads a touched or attempted flag: the same input gives the same list', () => {
        const input = boardInput({ subjectId: '' });

        assert.deepEqual(collectJeopardyErrors(input, translate), collectJeopardyErrors({ ...input, submissionAttempted: false, touched: {} }, translate));
    });
});

describe('jeopardy server error keys map to their parity D entry (brief BSV-07, T-11)', () => {
    const context = {
        categories: ['Tarix', 'Geografiya', 'Matematika'],
        rows: 3,
        pointStep: 100,
        postedSlots: [
            { category: 'Tarix', points: 100 },
            { category: 'Geografiya', points: 200 },
            { category: 'matematika', points: 300 },
            { category: 'Yo‘q', points: 100 },
            { category: 'Tarix', points: 900 },
        ],
    };
    const mapped = (key) => {
        const target = jeopardyServerTarget(key, context);

        return target ? [target.key, target.target] : null;
    };

    it('maps the shared metadata keys to their fields', () => {
        assert.deepEqual(mapped('title'), ['title', { type: 'field', name: 'title' }]);
        assert.deepEqual(mapped('description'), ['description', { type: 'field', name: 'description' }]);
        assert.deepEqual(mapped('language'), ['language', { type: 'field', name: 'language' }]);
        assert.deepEqual(mapped('visibility'), ['visibility', { type: 'field', name: 'visibility' }]);
        assert.deepEqual(mapped('subject_id'), ['subject', { type: 'field', name: 'subject' }]);

        for (const key of ['grade_id', 'grade_ids', 'grade_ids.3']) {
            assert.deepEqual(mapped(key), ['grade', { type: 'field', name: 'grade' }], key);
        }

        for (const key of ['cover_image', 'cover_media_uuid', 'cover_media_id', 'existing_cover_media_uuid', 'existing_cover_media_id', 'remove_cover_image']) {
            assert.deepEqual(mapped(key), ['cover', { type: 'field', name: 'cover' }], key);
        }
    });

    it('maps the board keys to the board header and a category key to its header', () => {
        for (const key of ['board_rows', 'point_step', 'categories', 'questions']) {
            assert.deepEqual(mapped(key), ['board', { type: 'field', name: 'board' }], key);
        }

        assert.deepEqual(mapped('categories.2'), ['category.2', { type: 'category', index: 2 }]);
        assert.deepEqual(mapped('categories.7'), ['board', { type: 'field', name: 'board' }]);
    });

    it('maps questions.N through the posted category and points of question N, never through its position on the board', () => {
        assert.deepEqual(mapped('questions.0.prompt'), ['cell.0:1.prompt', { type: 'slot', slot: '0:1', control: 'prompt' }]);
        assert.deepEqual(mapped('questions.1.answer'), ['cell.1:2.answer', { type: 'slot', slot: '1:2', control: 'answer' }]);
        assert.deepEqual(mapped('questions.1.caption'), ['cell.1:2.caption', { type: 'slot', slot: '1:2', control: 'caption' }]);

        for (const key of ['questions.0.image', 'questions.0.temp_image_uuid', 'questions.0.temp_image_id', 'questions.0.existing_media_uuid', 'questions.0.existing_media_id']) {
            assert.deepEqual(mapped(key), ['cell.0:1.image', { type: 'slot', slot: '0:1', control: 'image' }], key);
        }

        for (const key of ['questions.1.category', 'questions.1.points', 'questions.1.content_type']) {
            assert.deepEqual(mapped(key), ['cell.1:2.cell', { type: 'slot', slot: '1:2', control: 'cell' }], key);
        }

        assert.deepEqual(mapped('questions.2.answer'), ['cell.2:3.answer', { type: 'slot', slot: '2:3', control: 'answer' }]);
    });

    it('leaves a key unmapped when its posted slot is not on the board, so only the summary lists it', () => {
        assert.equal(mapped('questions.3.prompt'), null);
        assert.equal(mapped('questions.4.prompt'), null);
        assert.equal(mapped('questions.9.prompt'), null);
        assert.equal(mapped('board_title'), null);
    });
});
