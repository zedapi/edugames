import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';
import * as errorReveal from '../../resources/js/lib/builder-error-reveal.js';

const { preventImplicitSubmit, revealBuilderError, sortBuilderErrors } = errorReveal;

const appSource = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const builderSource = appSource.slice(
    appSource.indexOf('const normalizeBuilderType = (type) =>'),
    appSource.indexOf('\nwindow.onlineQuizSubjectForm = '),
);

const settle = () => new Promise((resolve) => setImmediate(resolve));

const LABELS = {
    titleRequired: 'title required',
    titleMin: 'title short',
    titleMax: 'title long',
    descriptionMax: 'description long',
    languageRequired: 'language required',
    gradeRequired: 'grade required',
    subjectRequired: 'subject required',
    subjectGrade: 'subject grade',
    promptRequired: 'prompt required',
    promptMax: 'prompt long',
    optionMax: 'option long',
    questionsMin: 'questions min',
    limitReached: 'limit reached',
    testOptionsRequired: 'options required',
    correctOptionRequired: 'correct option required',
    correctBoolRequired: 'correct bool required',
    legacyTestTitle: 'legacy items',
    imageUploading: 'uploading',
};

const SUBJECTS = [{ id: 7, name: 'Ingliz tili', grade_ids: [9] }, { id: 8, name: 'Kimyo', grade_ids: [10] }];

const validTest = (prompt) => ({ type: 'test', prompt, correct_option: 0, options: [{ text: 'A' }, { text: 'B' }] });

function loadBuilder({ initial = {}, min = 1, max = 10, matchMedia = null, serverErrors = {}, root = null, notify = null } = {}) {
    const toasts = [];
    const window = {
        crypto: globalThis.crypto,
        location: { origin: 'https://edugames.test' },
        setTimeout: () => 0,
        clearTimeout: () => {},
        addEventListener: () => {},
        dispatchEvent: (event) => toasts.push(event),
        matchMedia,
        HTMLFormElement: { prototype: { submit() { this.submits = (this.submits || 0) + 1; } } },
    };
    const context = {
        window,
        document: { documentElement: { lang: 'uz' }, visibilityState: 'visible', addEventListener: () => {}, querySelector: () => null },
        localStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
        URL,
        CustomEvent: class { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } },
        FormData: class { append() {} },
        readMigrated: () => null,
        ...errorReveal,
        ...(notify ? { notifyBuilderError: notify } : {}),
        revokeObjectUrl: () => {},
        replaceObjectUrl: () => {},
        resolveCachedImagePreviewUrl: async (url) => url,
        mediaReference: (uuid) => String(uuid ?? '').trim(),
        mediaFieldName: (base) => `${base}_uuid`,
        requestJsonWithSessionRecovery: async () => ({ response: { ok: true, status: 200 }, payload: {} }),
    };

    vm.runInNewContext(builderSource, context);

    const builder = context.window.gameContentBuilder({
        min,
        max,
        draftKey: '',
        subjects: SUBJECTS,
        serverErrors,
        initial: {
            game_key: 'tug_of_war',
            visibility: 'private',
            title: 'Toplam',
            language: 'uz',
            grade_ids: ['9'],
            subject_id: '7',
            questions: [validTest('Savol')],
            ...initial,
        },
        labels: LABELS,
    });
    builder.$nextTick = (callback) => callback?.();
    builder.$refs = {};
    builder.$root = root || { querySelector: () => null, querySelectorAll: () => [] };
    builder.init();

    return { builder, toasts, window };
}

const plain = (value) => JSON.parse(JSON.stringify(value));
const keys = (builder) => plain(builder.collectErrors().map((entry) => entry.key));

describe('builder error list order', () => {
    it('follows page order: grade before language although the old validation checked language first', () => {
        const { builder } = loadBuilder({ initial: { title: '', grade_ids: [], subject_id: '' } });
        builder.form.language = '';

        assert.deepEqual(keys(builder).slice(0, 4), ['title', 'grade', 'language', 'subject']);
    });

    it('puts the question count error at the section header, before any invalid question', () => {
        const { builder } = loadBuilder({
            min: 5,
            initial: { questions: [validTest('Bir'), { type: 'test', prompt: 'Ikki', options: [{ text: 'A' }, { text: 'B' }] }] },
        });
        const entries = builder.collectErrors();

        assert.deepEqual(plain(entries.map((entry) => entry.key)), ['questions', `question.${builder.questions[1].id}.correct`]);
        assert.equal(entries[0].message, 'questions min');
    });

    it('reports a restored set above the plan ceiling instead of blocking silently', () => {
        const { builder } = loadBuilder({ max: 2, initial: { questions: [validTest('Bir'), validTest('Ikki'), validTest('Uch')] } });

        assert.deepEqual(plain(builder.collectErrors().map((entry) => [entry.key, entry.message])), [['questions', 'limit reached']]);
    });

    it('reports over-long prompt, option and description values that a restored draft can carry', () => {
        const long = { type: 'test', prompt: 'x'.repeat(1001), correct_option: 0, options: [{ text: 'y'.repeat(501) }, { text: 'B' }] };
        const { builder } = loadBuilder({ initial: { description: 'd'.repeat(301), questions: [long] } });
        const id = builder.questions[0].id;

        assert.deepEqual(keys(builder), ['description', `question.${id}.prompt`, `question.${id}.options`]);
    });

    it('flags a subject that does not belong to the chosen grade', () => {
        const { builder } = loadBuilder();
        builder.form.grade_ids = ['10'];

        assert.equal(builder.subjectGradeError(), 'subject grade');
    });
});

describe('builder blocked click', () => {
    it('does not remove empty question cards when validation blocks the save', () => {
        const { builder } = loadBuilder({ initial: { title: '', questions: [validTest('Bir'), { type: 'test', prompt: '' }] } });
        const before = builder.questions.length;

        builder.prepareForSubmit({ preventDefault() {}, target: { submits: 0 } });

        assert.equal(builder.questions.length, before);
        assert.equal(builder.isSaving(), false);
        assert.equal(builder.revealedKey, 'title');
    });

    it('switches to the tab of a hidden invalid question and resolves its card only after the switch', async () => {
        const calls = [];
        const focusTarget = { focus: (options) => calls.push(['focus', options]), scrollIntoView: (options) => calls.push(['scroll-control', options]) };
        const { builder, toasts } = loadBuilder({
            initial: { questions: [validTest('Bir'), { type: 'yes_no', prompt: 'Gap', correct_bool: null }] },
        });
        const hidden = builder.questions[1];
        builder.activeType = 'test';
        const card = {
            dataset: { builderItem: hidden.id },
            scrollIntoView: (options) => calls.push(['scroll-card', options]),
            querySelector: (selector) => (selector === '[data-builder-correct-bool]' ? focusTarget : null),
            focus: () => calls.push(['focus-card']),
        };
        builder.$root = { querySelector: () => null, querySelectorAll: () => (builder.activeType === 'yes_no' ? [card] : []) };

        builder.prepareForSubmit({ preventDefault() {}, target: { submits: 0 } });
        await settle();

        assert.equal(builder.activeType, 'yes_no');
        assert.equal(toasts[0].detail.message, 'correct bool required');
        assert.deepEqual(JSON.parse(JSON.stringify(calls)), [['scroll-control', { block: 'center', behavior: 'smooth' }], ['focus', { preventScroll: true }]]);
    });

    it('scrolls instantly when the user prefers reduced motion', async () => {
        const calls = [];
        const { builder } = loadBuilder({ initial: { title: '' }, matchMedia: () => ({ matches: true }) });
        const field = { scrollIntoView: (options) => calls.push(options), focus: () => {}, getBoundingClientRect: () => ({ height: 900 }) };
        builder.$root = { querySelector: (selector) => (selector === '[data-builder-field="title"]' ? field : null), querySelectorAll: () => [] };

        builder.prepareForSubmit({ preventDefault() {}, target: { submits: 0 } });
        await settle();

        assert.equal(calls[0].behavior, 'instant');
        assert.equal(calls[0].block, 'center');
    });

    it('aligns an anchor taller than half the viewport to the top instead of the centre', async () => {
        const calls = [];
        const tall = { scrollIntoView: (options) => calls.push(options), focus: () => {}, getBoundingClientRect: () => ({ height: 600 }) };
        await revealBuilderError({ key: 'x', message: 'm', scrollTo: 'anchor', resolveAnchor: () => tall }, { win: { innerHeight: 740 } });

        assert.equal(calls[0].block, 'start');
    });

    it('aligns a notice taller than a third of a short phone to the top and centres a smaller one', async () => {
        const calls = [];
        const notice = (height) => ({ scrollIntoView: (options) => calls.push(options.block), focus: () => {}, getBoundingClientRect: () => ({ height }) });
        await revealBuilderError({ key: 'x', message: 'm', resolveAnchor: () => notice(282) }, { win: { innerHeight: 568 } });
        await revealBuilderError({ key: 'x', message: 'm', resolveAnchor: () => notice(180) }, { win: { innerHeight: 568 } });

        assert.deepEqual(calls, ['start', 'center']);
    });
});

describe('builder error reveal helpers', () => {
    it('sorts lexicographically by order and keeps insertion order for ties', () => {
        const sorted = sortBuilderErrors([
            { key: 'b', order: [20, 1, 0] },
            { key: 'a', order: [5, -1, 0] },
            { key: 'c', order: [20, 0, 3] },
            { key: 'd', order: [20, 0, 3] },
        ]);

        assert.deepEqual(sorted.map((entry) => entry.key), ['a', 'c', 'd', 'b']);
    });

    it('keeps an entry whose message is empty so a missing label never lets the save through', () => {
        assert.equal(sortBuilderErrors([{ key: 'title', message: '', order: [0] }]).length, 1);
    });

    it('shows the message before any DOM work and falls back to it when the anchor is missing', async () => {
        const seen = [];
        const result = await revealBuilderError(
            { key: 'x', message: 'fix me', reveal: () => { throw new Error('boom'); }, resolveAnchor: () => null },
            { notify: (message) => seen.push(message) },
        );

        assert.equal(result, false);
        assert.deepEqual(seen, ['fix me']);
    });

    it('focuses the anchor itself when the focus target is disabled', async () => {
        const calls = [];
        const anchor = { scrollIntoView: () => {}, focus: () => calls.push('anchor') };
        await revealBuilderError(
            { key: 'subject', message: 'm', resolveAnchor: () => anchor, resolveFocus: () => ({ disabled: true, focus: () => calls.push('trigger') }) },
            { win: {} },
        );

        assert.deepEqual(calls, ['anchor']);
    });

    it('blocks implicit submission from single-line inputs only', () => {
        const run = (target, extra = {}) => {
            let prevented = false;
            preventImplicitSubmit({ key: 'Enter', target, preventDefault: () => { prevented = true; }, ...extra });

            return prevented;
        };

        assert.equal(run({ tagName: 'INPUT', type: 'text' }), true);
        assert.equal(run({ tagName: 'INPUT', type: 'number' }), true);
        assert.equal(run({ tagName: 'TEXTAREA' }), false);
        assert.equal(run({ tagName: 'BUTTON', type: 'submit' }), false);
        assert.equal(run({ tagName: 'INPUT', type: 'text' }, { isComposing: true }), false);
        assert.equal(run({ tagName: 'INPUT', type: 'text' }, { key: 'a' }), false);
    });
});

describe('builder server errors after a redirect back', () => {
    const anchorRoot = (calls) => ({
        querySelector: (selector) => (selector.startsWith('[data-builder-field=') ? { scrollIntoView: () => calls.push(selector), focus: () => {} } : null),
        querySelectorAll: () => [],
    });

    it('turns mapped server errors into entries that stop the next click until the field changes', () => {
        const { builder } = loadBuilder({ serverErrors: { subject_id: ['subject not in grade'] } });

        assert.deepEqual(plain(builder.collectErrors().map((entry) => [entry.key, entry.message])), [['subject', 'subject not in grade']]);

        builder.form.subject_id = 'other';

        assert.deepEqual(keys(builder), []);
    });

    it('reveals the first server error in page order with exactly one toast', async () => {
        const calls = [];
        const { builder, toasts } = loadBuilder({
            serverErrors: { 'questions.0.prompt': ['bad prompt'], title: ['bad title'] },
            root: anchorRoot(calls),
        });
        await settle();

        assert.equal(builder.revealedKey, 'title');
        assert.deepEqual(calls, ['[data-builder-field="title"]']);
        assert.equal(toasts.length, 1);
        assert.equal(toasts[0].detail.message, 'bad title');
        assert.equal('serverSummaryCollapsed' in builder, false);
    });

    it('ignores a server key that has no field and still reveals the mapped one', async () => {
        const { builder } = loadBuilder({ serverErrors: { game_key: ['bad game'], title: ['bad title'] }, root: anchorRoot([]) });
        await settle();

        assert.deepEqual(keys(builder), ['title']);
        assert.equal(builder.revealedKey, 'title');
    });

    it('still names the first server error in a toast when its field cannot be found on the page', async () => {
        const { builder, toasts } = loadBuilder({ serverErrors: { title: ['bad title'] } });
        await settle();

        assert.equal(builder.revealedKey, 'title');
        assert.equal(toasts[0].detail.message, 'bad title');
    });
});

describe('builder entries the first pass left untested', () => {
    it('reports a restored title above 150 characters', () => {
        const { builder } = loadBuilder({ initial: { title: 't'.repeat(151) } });

        assert.deepEqual(plain(builder.collectErrors().map((entry) => [entry.key, entry.message])), [['title', 'title long']]);
    });

    it('stops the save while the cover or a question image is still uploading', () => {
        const { builder } = loadBuilder();
        builder.coverUploading = true;
        builder.questions[0].imageUploading = true;

        assert.deepEqual(keys(builder), ['cover', `question.${builder.questions[0].id}.image`]);
    });

    it('never blocks the save on a failed client image check, which the user cannot clear', () => {
        const { builder } = loadBuilder();
        builder.coverError = 'cover too large';
        builder.questions[0].imageError = 'image too large';

        assert.deepEqual(keys(builder), []);
    });
});

describe('builder error toast', () => {
    const fakeStore = () => {
        let nextId = 1;
        const store = {
            items: [],
            push(toast) {
                const id = nextId++;
                store.items.push({ id, visible: true, type: toast.type, message: toast.message });
                return id;
            },
            remove(id) {
                store.items = store.items.map((toast) => (toast.id === id ? { ...toast, visible: false } : toast));
            },
            mutate(id, callback) {
                store.items = store.items.map((toast) => (toast.id === id ? callback({ ...toast }) : toast));
            },
        };

        return store;
    };

    it('replaces the previous builder warning so two different errors are never shown at once', () => {
        const store = fakeStore();
        const win = { Alpine: { store: () => store } };
        store.push({ type: 'success', message: 'saved earlier' });

        errorReveal.notifyBuilderError('subject required', win);
        errorReveal.notifyBuilderError('answer required', win);

        assert.deepEqual(store.items.filter((toast) => toast.visible).map((toast) => toast.message), ['saved earlier', 'answer required']);
    });

    it('falls back to the toast event when the store is not available', () => {
        const events = [];
        errorReveal.notifyBuilderError('title required', { dispatchEvent: (event) => events.push(event) });

        assert.equal(events[0].detail.message, 'title required');
    });
});

describe('question set builder warning', () => {
    it('sends the revealed message through the shared builder warning', () => {
        const seen = [];
        const { builder } = loadBuilder({ initial: { title: '' }, notify: (message) => seen.push(message) });

        builder.prepareForSubmit({ preventDefault() {}, target: { submits: 0 } });

        assert.deepEqual(seen, ['title required']);
    });
});
