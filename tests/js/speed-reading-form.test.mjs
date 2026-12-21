import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8');
const source = read('../../resources/js/speed-reading-form.js');

function loadForm(config = {}) {
    const { fetch: fetchStub, ...options } = config;
    const context = {
        window: {},
        document: { querySelector: () => ({ getAttribute: () => 'csrf' }) },
        fetch: fetchStub ?? (async () => ({ ok: true, json: async () => ({}) })),
    };
    context.globalThis = context;
    vm.createContext(context);
    vm.runInContext(source, context);

    const component = context.window.speedReadingForm({
        generateUrl: '/uz/games/speed-reading/generate',
        attemptStatusUrlTemplate: '/uz/attempts/__ATTEMPT__',
        messages: { waiting: 'waiting', done: 'done', failed: 'failed' },
        ...options,
    });

    const gradeOptions = [
        { value: '', textContent: '' },
        { value: '3', textContent: '3-sinf' },
        { value: '4', textContent: '4-sinf' },
    ];

    component.$refs = {
        title: { value: '' },
        body: { value: '' },
        language: { value: 'uz' },
        grade: { value: '', options: gradeOptions, selectedOptions: [] },
    };

    return component;
}

function loadFormWithGrade(number, config = {}) {
    const component = loadForm(config);
    const option = component.$refs.grade.options.find((candidate) => candidate.value === String(number));

    component.$refs.grade.value = option.value;
    component.$refs.grade.selectedOptions = [option];

    return component;
}

describe('speedReadingForm', () => {
    it('counts the words of the body it was seeded with', () => {
        const form = loadForm({ bodyText: 'Bir kuni kichkina quyon ormonga chiqdi', titleLength: 6 });

        assert.equal(form.bodyWordCount(), 6);
        assert.equal(form.titleLength, 6);
        assert.equal(form.wordCountLabel(':count so\'z'), "6 so'z");
    });

    it('counts nothing for a body of whitespace', () => {
        const form = loadForm({ bodyText: '   \n\n  ' });

        assert.equal(form.bodyWordCount(), 0);
    });

    // The generator writes straight onto the elements, so without this the counters
    // beside the fields would keep showing the figures of the replaced text.
    it('moves the counters when the generator fills the fields', () => {
        const form = loadForm();

        form.applyPassage({ title: 'Kuzgi bog', body: 'Bir ikki uch tort besh', grade_label: '3-sinf' });

        assert.equal(form.$refs.title.value, 'Kuzgi bog');
        assert.equal(form.titleLength, 'Kuzgi bog'.length);
        assert.equal(form.bodyText, 'Bir ikki uch tort besh');
        assert.equal(form.bodyWordCount(), 5);
        assert.equal(form.$refs.grade.value, '3');
    });

    // The generator is given the grade the teacher reads, not the row id, and the
    // reply comes back carrying that same label.
    it('sends the chosen grade as its label and leaves a grade already chosen alone', async () => {
        const sent = [];
        const form = loadFormWithGrade(4, {
            fetch: async (url, options) => {
                sent.push({ url, body: JSON.parse(options.body) });

                return { ok: true, json: async () => ({ data: { message: 'failed' } }) };
            },
        });

        form.topic = 'Kuz fasli';

        await form.generate();

        assert.equal(sent.length, 1);
        assert.equal(sent[0].body.grade_label, '4-sinf');
        assert.equal(sent[0].body.language, 'uz');

        form.applyPassage({ title: 'Kuzgi bog', body: 'bir ikki uch', grade_label: '3-sinf' });

        assert.equal(form.$refs.grade.value, '4');
    });

    it('keeps a title the author already wrote', () => {
        const form = loadForm({ titleLength: 5 });
        form.$refs.title.value = 'Mening sarlavham';

        form.applyPassage({ title: 'AI sarlavhasi', body: 'bir ikki uch' });

        assert.equal(form.$refs.title.value, 'Mening sarlavham');
        assert.equal(form.titleLength, 5);
    });

    it('defaults an unknown visibility to private', () => {
        assert.equal(loadForm({ visibility: 'nonsense' }).visibility, 'private');
        assert.equal(loadForm({ visibility: 'public' }).visibility, 'public');
    });
});
