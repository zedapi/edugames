import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';
import * as errorReveal from '../../resources/js/lib/builder-error-reveal.js';
import * as quizPlayable from '../../resources/js/lib/online-quiz-playable.js';
import * as pluralChoice from '../../resources/js/lib/plural-choice.js';

const appSource = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const buildersSource = appSource.slice(
    appSource.indexOf('const normalizeBuilderType = (type) =>'),
    appSource.indexOf('\nconst startAlpine = () =>'),
);

const LABELS = {
    titleRequired: 'name required',
    titleMin: 'name min',
    titleMax: 'name max :max',
    descriptionMax: 'description max :max',
    languageRequired: 'language required',
    gradeRequired: 'grade required',
    subjectRequired: 'subject required',
    subjectGrade: 'subject grade',
    promptRequired: 'text required',
    promptMax: 'text max :max',
    optionRequired: ':attribute required',
    optionMax: 'option max :max',
    optionPlaceholder: 'Option :letter',
    correctOptionRequired: 'correct required',
    timeRange: 'time range',
    timeInteger: 'time integer',
    pointsRange: 'points range',
    pointsInteger: 'points integer',
    imageUploading: 'uploading',
    addQuestion: 'add a question',
    limitReached: 'limit reached',
};

const SUBJECTS = [
    { id: 7, name: 'Kimyo', grade_ids: [9] },
    { id: 8, name: 'Fizika', grade_ids: [5] },
];

const validQuestion = (text = 'Savol', overrides = {}) => ({
    question_text: text,
    option_a: 'A',
    option_b: 'B',
    correct_option: 0,
    time_limit_sec: 20,
    points: 1000,
    ...overrides,
});

const fakeNode = (name, extra = {}) => ({
    name,
    disabled: false,
    dataset: {},
    focused: 0,
    scrolled: [],
    focus() { this.focused += 1; },
    scrollIntoView(options) { this.scrolled.push(options); },
    getBoundingClientRect: () => ({ height: 40 }),
    getAttribute: () => null,
    querySelector: () => null,
    ...extra,
});

function loadQuiz({ initial = {}, serverErrors = {}, validationErrors = {}, maxQuestions = 100, minQuestions = 5, nodes = {} } = {}) {
    const listeners = {};
    const toasts = [];
    const nativeSubmits = [];
    const ticks = [];
    const window = {
        crypto: globalThis.crypto,
        location: { origin: 'https://edugames.test' },
        innerHeight: 800,
        setTimeout: () => 0,
        clearTimeout: () => {},
        matchMedia: () => ({ matches: false }),
        addEventListener: (type, handler) => (listeners[type] ||= []).push(handler),
        dispatchEvent: (event) => toasts.push(event.detail),
        HTMLFormElement: { prototype: { submit() { nativeSubmits.push(this); } } },
    };
    const context = {
        window,
        ...errorReveal,
        ...quizPlayable,
        ...pluralChoice,
        document: {
            documentElement: { lang: 'uz' },
            visibilityState: 'visible',
            addEventListener: () => {},
            querySelector: () => null,
            getElementById: () => null,
        },
        localStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
        URL,
        CustomEvent: class { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } },
        FormData: class { append() {} },
        readMigrated: () => null,
        revokeObjectUrl: () => {},
        replaceObjectUrl: () => '',
        imageUploadError: () => '',
        resolveCachedImagePreviewUrl: async (url) => url,
        mediaReference: (uuid, legacy = '') => String(uuid ?? '').trim() || String(legacy ?? '').trim(),
        mediaFieldName: (base) => `${base}_uuid`,
        temporaryMediaDeleteUrl: (template, mediaId) => String(template).replace('__MEDIA__', mediaId),
        destroyTemporaryMedia: async () => true,
        requestJsonWithSessionRecovery: async () => ({ response: { ok: true, status: 200 }, payload: {} }),
    };

    vm.runInNewContext(buildersSource, context);

    const quiz = window.onlineQuizSubjectForm({
        subjects: SUBJECTS,
        minQuestions,
        maxQuestions,
        validationErrors,
        serverErrors,
        labels: LABELS,
        initial: {
            name: 'Kimyo viktorinasi',
            description: '',
            language: 'uz',
            grade_ids: ['9'],
            subject_id: '7',
            questions: [validQuestion()],
            ...initial,
        },
    });
    quiz.$nextTick = (callback) => {
        ticks.push(callback);
        Promise.resolve().then(() => callback?.());
    };
    quiz.$refs = {};
    quiz.$root = {
        querySelector: (selector) => nodes[selector] || null,
        querySelectorAll: () => Object.values(nodes).filter((node) => node.dataset?.builderItem),
    };
    quiz.init();

    return { quiz, listeners, toasts, nativeSubmits, ticks };
}

const settle = () => new Promise((resolve) => setImmediate(resolve));
const keysOf = (quiz) => quiz.collectErrors().map((entry) => entry.key);
const messageOf = (quiz, key) => quiz.collectErrors().find((entry) => entry.key === key)?.message;
const form = () => ({ submits: 0 });

describe('online quiz subject form: one pure error list', () => {
    it('lists every error before any field was touched or Save was clicked', () => {
        const { quiz } = loadQuiz({ initial: { name: '', grade_ids: [], subject_id: '', questions: [validQuestion('')] } });

        assert.equal(quiz.submissionAttempted, false);
        assert.deepEqual(Object.values(quiz.touchedFields), [false, false, false, false]);
        assert.deepEqual(keysOf(quiz), ['name', 'grade', 'subject', `oq.${quiz.questions[0].uid}.text`]);
        assert.deepEqual(
            [quiz.titleError(), quiz.gradeError(), quiz.subjectError(), quiz.fieldError(0, 'question_text')],
            ['', '', '', ''],
        );

        quiz.form.description = 'd'.repeat(501);
        quiz.form.language = '';
        quiz.questions = [];
        assert.deepEqual([quiz.descriptionError(), quiz.languageError(), quiz.questionsError()], ['', '', '']);

        quiz.submissionAttempted = true;
        assert.deepEqual(
            [quiz.titleError(), quiz.descriptionError(), quiz.languageError(), quiz.gradeError(), quiz.subjectError(), quiz.questionsError()],
            ['name required', 'description max 500', 'language required', 'grade required', 'subject required', 'add a question'],
        );
    });

    it('has no entry for a valid one-question quiz: the five-question readiness hint never blocks', () => {
        const { quiz } = loadQuiz({ minQuestions: 5 });

        assert.equal(quiz.isReadyForLive(), false);
        assert.deepEqual(quiz.collectErrors(), []);
    });

    const metaRows = [
        ['name empty', (quiz) => { quiz.form.name = ''; }, 'name', 'name required'],
        ['name under 3 characters', (quiz) => { quiz.form.name = 'ab'; }, 'name', 'name min'],
        ['name over 180 characters', (quiz) => { quiz.form.name = 'n'.repeat(181); }, 'name', 'name max 180'],
        ['description over 500 characters', (quiz) => { quiz.form.description = 'd'.repeat(501); }, 'description', 'description max 500'],
        ['no grade', (quiz) => { quiz.form.grade_ids = []; quiz.form.grade_id = ''; }, 'grade', 'grade required'],
        ['no language', (quiz) => { quiz.form.language = ''; }, 'language', 'language required'],
        ['no subject', (quiz) => { quiz.form.subject_id = ''; }, 'subject', 'subject required'],
        ['no question', (quiz) => { quiz.questions = []; }, 'questions', 'add a question'],
    ];

    for (const [title, mutate, key, message] of metaRows) {
        it(`reports ${title}`, () => {
            const { quiz } = loadQuiz();
            mutate(quiz);

            assert.deepEqual(keysOf(quiz), [key]);
            assert.equal(messageOf(quiz, key), message);
        });
    }

    it('keeps the name and description limits on trimmed values, as the server trims them', () => {
        const { quiz } = loadQuiz({ initial: { name: `  ${'n'.repeat(180)}  `, description: ` ${'d'.repeat(500)} ` } });

        assert.deepEqual(quiz.collectErrors(), []);
    });

    it('counts lengths in characters like the server, not in UTF-16 units', () => {
        const { quiz } = loadQuiz({ initial: { name: '\u{1F600}'.repeat(180), description: '\u{1F600}'.repeat(500), questions: [validQuestion('\u{1F600}'.repeat(1000), { option_c: '\u{1F600}'.repeat(255) })] } });

        assert.deepEqual(quiz.collectErrors(), []);

        quiz.form.name = '\u{1F600}'.repeat(181);
        quiz.questions[0].option_c = '\u{1F600}'.repeat(256);
        assert.deepEqual(keysOf(quiz), ['name', `oq.${quiz.questions[0].uid}.option_c`]);
    });

    it('reports a subject that does not belong to the chosen grade', () => {
        const { quiz } = loadQuiz();
        quiz.form.subject_id = '8';

        assert.deepEqual(keysOf(quiz), ['subject']);
        assert.equal(messageOf(quiz, 'subject'), 'subject grade');
    });

    it('accepts the fallback subject for any grade and leaves a subject without grades to the grade entry', () => {
        const { quiz } = loadQuiz();
        quiz.form.subject_id = 'other';

        assert.deepEqual(quiz.collectErrors(), []);

        quiz.form.subject_id = '8';
        quiz.form.grade_ids = [];
        quiz.form.grade_id = '';
        assert.deepEqual(keysOf(quiz), ['grade']);
    });

    it('reports more questions than the plan allows at the questions header', () => {
        const { quiz } = loadQuiz({ maxQuestions: 2, initial: { questions: [validQuestion('1'), validQuestion('2'), validQuestion('3')] } });

        assert.deepEqual(keysOf(quiz), ['questions']);
        assert.equal(messageOf(quiz, 'questions'), 'limit reached');
    });

    it('reports a cover upload in progress and never an image check error', () => {
        const { quiz } = loadQuiz();
        quiz.coverError = 'too large';
        quiz.questions[0].imageError = 'too large';

        assert.deepEqual(quiz.collectErrors(), []);

        quiz.coverUploading = true;
        assert.deepEqual(keysOf(quiz), ['cover']);
        assert.equal(messageOf(quiz, 'cover'), 'uploading');
    });

    const questionRows = [
        ['empty question text', { question_text: '' }, 'text', 'text required'],
        ['question text over 1000 characters', { question_text: 't'.repeat(1001) }, 'text', 'text max 1000'],
        ['empty option A', { option_a: '', correct_option: 1 }, 'option_a', 'Option A required'],
        ['empty option B', { option_b: '' }, 'option_b', 'Option B required'],
        ['option C over 255 characters', { option_c: 'c'.repeat(256) }, 'option_c', 'option max 255'],
        ['option D over 255 characters', { option_d: 'd'.repeat(256) }, 'option_d', 'option max 255'],
        ['no correct option', { correct_option: null }, 'correct', 'correct required'],
        ['a correct option without text', { correct_option: 2 }, 'correct', 'correct required'],
        ['a fractional time limit', { time_limit_sec: 7.5 }, 'time', 'time integer'],
        ['a fractional time limit from old input', { time_limit_sec: '7.5' }, 'time', 'time integer'],
        ['an empty time limit', { time_limit_sec: '' }, 'time', 'time integer'],
        ['a time limit with a leading zero', { time_limit_sec: '007' }, 'time', 'time integer'],
        ['a time limit typed as 020', { time_limit_sec: '020' }, 'time', 'time integer'],
        ['a time limit typed as 20.0', { time_limit_sec: '20.0' }, 'time', 'time integer'],
        ['points typed as 1000.0', { points: '1000.0' }, 'points', 'points integer'],
        ['a time limit that is not a number', { time_limit_sec: 'abc' }, 'time', 'time integer'],
        ['a time limit under 5', { time_limit_sec: 4 }, 'time', 'time range'],
        ['a time limit over 120', { time_limit_sec: 121 }, 'time', 'time range'],
        ['fractional points', { points: 150.5 }, 'points', 'points integer'],
        ['points under 100', { points: 99 }, 'points', 'points range'],
        ['points over 5000', { points: 5001 }, 'points', 'points range'],
    ];

    for (const [title, overrides, control, message] of questionRows) {
        it(`reports ${title} at that control`, () => {
            const { quiz } = loadQuiz({ initial: { questions: [validQuestion('Savol', overrides)] } });
            const key = `oq.${quiz.questions[0].uid}.${control}`;

            assert.deepEqual(keysOf(quiz), [key]);
            assert.equal(messageOf(quiz, key), message);
        });
    }

    it('never accepts a number that is not a plain number or string', () => {
        const { quiz } = loadQuiz();

        assert.equal(quiz.integerRangeError(['20'], 5, 120, 'integer', 'range'), 'integer');
        assert.equal(quiz.integerRangeError(null, 5, 120, 'integer', 'range'), 'integer');
        assert.equal(quiz.integerRangeError(' 20 ', 5, 120, 'integer', 'range'), '');
    });

    it('accepts the time and points bounds and points that are not a multiple of 50', () => {
        const { quiz } = loadQuiz({ initial: { questions: [validQuestion('1', { time_limit_sec: 5, points: 130 }), validQuestion('2', { time_limit_sec: '120', points: '5000' })] } });

        assert.deepEqual(quiz.collectErrors(), []);
    });

    it('reports a question image that is still uploading', () => {
        const { quiz } = loadQuiz();
        quiz.questions[0].imageUploading = true;

        assert.deepEqual(keysOf(quiz), [`oq.${quiz.questions[0].uid}.image`]);
        assert.equal(messageOf(quiz, `oq.${quiz.questions[0].uid}.image`), 'uploading');
    });

    it('sorts entries in page order: metadata top to bottom, then questions by index and control', () => {
        const { quiz } = loadQuiz({
            initial: {
                name: '',
                description: 'd'.repeat(501),
                language: '',
                grade_ids: [],
                subject_id: '',
                questions: [
                    validQuestion('', { option_b: '', correct_option: null, time_limit_sec: 1, points: 1 }),
                    validQuestion('', { option_a: '', correct_option: 1 }),
                ],
            },
        });
        quiz.form.language = '';
        quiz.coverUploading = true;
        quiz.questions[1].imageUploading = true;
        const [first, second] = quiz.questions;

        assert.deepEqual(keysOf(quiz), [
            'name',
            'description',
            'grade',
            'cover',
            'language',
            'subject',
            `oq.${first.uid}.text`,
            `oq.${first.uid}.option_b`,
            `oq.${first.uid}.correct`,
            `oq.${first.uid}.time`,
            `oq.${first.uid}.points`,
            `oq.${second.uid}.text`,
            `oq.${second.uid}.image`,
            `oq.${second.uid}.option_a`,
        ]);
    });

    it('puts the question count error before any invalid question', () => {
        const { quiz } = loadQuiz({ maxQuestions: 1, initial: { questions: [validQuestion(''), validQuestion('2')] } });

        assert.deepEqual(keysOf(quiz), ['questions', `oq.${quiz.questions[0].uid}.text`]);
    });
});

describe('online quiz subject form: Save click', () => {
    it('blocks a click with errors: no post, no in-flight state, one toast naming the revealed field', async () => {
        const { quiz, toasts, nativeSubmits } = loadQuiz({ initial: { subject_id: '' } });
        let prevented = 0;

        quiz.prepareForSubmit({ preventDefault() { prevented += 1; }, target: form() });
        assert.equal(quiz.submitting, false);
        await settle();

        assert.equal(prevented, 1);
        assert.equal(quiz.submitting, false);
        assert.equal(quiz.submissionAttempted, true);
        assert.equal(quiz.revealedKey, 'subject');
        assert.deepEqual(toasts, [{ type: 'warning', message: 'subject required' }]);
        assert.equal(nativeSubmits.length, 0);
    });

    it('focuses the field to fix and scrolls its group into view', async () => {
        const trigger = fakeNode('trigger');
        const anchor = fakeNode('anchor');
        const { quiz } = loadQuiz({ initial: { subject_id: '' }, nodes: { '[data-builder-field="subject"]': anchor, '#subject_id': trigger } });

        quiz.prepareForSubmit({ preventDefault() {}, target: form() });
        await settle();

        assert.equal(trigger.focused, 1);
        assert.deepEqual(anchor.scrolled, [{ block: 'center', behavior: 'smooth' }]);
        assert.equal(quiz.isMarked('subject'), true);
        quiz.form.name = '';
        assert.equal(quiz.isMarked('name'), false);
        quiz.form.name = 'Kimyo viktorinasi';

        quiz.form.subject_id = '7';
        assert.equal(quiz.isMarked('subject'), false);
    });

    it('marks a question control and focuses it inside its card', async () => {
        const points = fakeNode('points');
        const card = fakeNode('card', { querySelector: (selector) => (selector.startsWith('#onlineQuizPoints-') ? points : null) });
        const { quiz } = loadQuiz({ initial: { questions: [validQuestion('1', { points: 150.5 })] } });
        card.dataset.builderItem = String(quiz.questions[0].uid);
        quiz.$root.querySelectorAll = () => [card];

        quiz.prepareForSubmit({ preventDefault() {}, target: form() });
        await settle();

        assert.equal(points.focused, 1);
        assert.deepEqual(points.scrolled, [{ block: 'center', behavior: 'smooth' }]);
        assert.equal(quiz.isQuestionMarked(quiz.questions[0]), true);
        assert.equal(quiz.fieldError(0, 'points'), 'points integer');
        assert.equal(quiz.optionCardClass(quiz.questions[0], 0, 'option_a').includes('border-error-400'), false);

        quiz.questions[0].points = 150;
        assert.equal(quiz.isQuestionMarked(quiz.questions[0]), false);
    });

    it('frames a marked answer option in the error colour and only that option', async () => {
        const { quiz } = loadQuiz({ initial: { questions: [validQuestion('1', { option_c: 'c'.repeat(256) })] } });

        quiz.prepareForSubmit({ preventDefault() {}, target: form() });
        await settle();

        const [question] = quiz.questions;
        assert.equal(quiz.revealedKey, `oq.${question.uid}.option_c`);
        assert.equal(quiz.optionCardClass(question, 2, 'option_c').includes('border-error-400'), true);
        assert.equal(quiz.optionCardClass(question, 1, 'option_b').includes('border-error-400'), false);

        question.option_c = 'C';
        assert.equal(quiz.optionCardClass(question, 2, 'option_c').includes('border-error-400'), false);
    });

    it('focuses the add-question button at the questions header when no question is left', async () => {
        const add = fakeNode('add');
        const header = fakeNode('header');
        const { quiz } = loadQuiz({ nodes: { '[data-builder-field="questions"]': header, '[data-builder-add-question]': add } });
        quiz.questions = [];

        quiz.prepareForSubmit({ preventDefault() {}, target: form() });
        await settle();

        assert.equal(quiz.revealedKey, 'questions');
        assert.equal(add.focused, 1);
    });

    it('posts a valid form exactly once after a render tick, even when clicked twice', async () => {
        const { quiz, nativeSubmits } = loadQuiz();
        const target = form();
        let prevented = 0;

        quiz.prepareForSubmit({ preventDefault() { prevented += 1; }, target });
        assert.equal(prevented, 1);
        assert.equal(quiz.submitting, true);
        quiz.prepareForSubmit({ preventDefault() {}, target });
        await settle();

        assert.deepEqual(nativeSubmits, [target]);
    });

    it('re-checks after the render tick and posts nothing when a field became invalid meanwhile', async () => {
        const { quiz, nativeSubmits, toasts } = loadQuiz();

        quiz.prepareForSubmit({ preventDefault() {}, target: form() });
        quiz.questions[0].time_limit_sec = 7.5;
        await settle();

        assert.equal(nativeSubmits.length, 0);
        assert.equal(quiz.submitting, false);
        assert.equal(quiz.revealedKey, `oq.${quiz.questions[0].uid}.time`);
        assert.deepEqual(toasts, [{ type: 'warning', message: 'time integer' }]);
    });

    it('clears the in-flight state when the page comes back from the back-forward cache', () => {
        const { quiz, listeners } = loadQuiz();
        quiz.submitting = true;

        listeners.pageshow.forEach((handler) => handler({ persisted: false }));
        assert.equal(quiz.submitting, true);

        listeners.pageshow.forEach((handler) => handler({ persisted: true }));
        assert.equal(quiz.submitting, false);
    });

    it('stops the native submit when the form is missing', async () => {
        const { quiz, nativeSubmits } = loadQuiz();

        quiz.prepareForSubmit({ preventDefault() {} });
        await settle();

        assert.equal(nativeSubmits.length, 0);
        assert.equal(quiz.submitting, false);
    });
});

describe('online quiz subject form: old input is rendered unchanged', () => {
    it('keeps a rejected fractional or empty number as the user sent it', () => {
        const { quiz } = loadQuiz({ initial: { questions: [validQuestion('1', { time_limit_sec: '7.5', points: null })] } });

        assert.equal(quiz.questions[0].time_limit_sec, '7.5');
        assert.equal(quiz.questions[0].points, '');
    });

    it('shows no correct option for an empty or missing one instead of selecting option A', () => {
        const { quiz } = loadQuiz({ initial: { questions: [validQuestion('1', { correct_option: '' }), validQuestion('2', { correct_option: null }), validQuestion('3', { correct_option: '0' })] } });

        assert.deepEqual(quiz.questions.map((question) => question.correct_option), [null, null, 0]);
    });

    it('fills the defaults only for a question that carries no number', () => {
        const { quiz } = loadQuiz({ initial: { questions: [{ question_text: '1' }] } });

        assert.equal(quiz.questions[0].time_limit_sec, quiz.defaultTimeLimit);
        assert.equal(quiz.questions[0].points, quiz.defaultPoints);
    });
});

describe('online quiz subject form: server errors after a redirect back', () => {
    const mapped = [
        ['name', 'name'],
        ['description', 'description'],
        ['language', 'language'],
        ['grade_id', 'grade'],
        ['grade_ids', 'grade'],
        ['grade_ids.0', 'grade'],
        ['subject_id', 'subject'],
        ['visibility', 'visibility'],
        ['cover_image', 'cover'],
        ['cover_media_uuid', 'cover'],
        ['cover_media_id', 'cover'],
        ['existing_cover_media_uuid', 'cover'],
        ['existing_cover_media_id', 'cover'],
        ['remove_cover_image', 'cover'],
        ['questions', 'questions'],
        ['questions.1.question_id', 'card'],
        ['questions.1.question_text', 'text'],
        ['questions.1.option_a', 'option_a'],
        ['questions.1.option_b', 'option_b'],
        ['questions.1.option_c', 'option_c'],
        ['questions.1.option_d', 'option_d'],
        ['questions.1.correct_option', 'correct'],
        ['questions.1.time_limit_sec', 'time'],
        ['questions.1.points', 'points'],
        ['questions.1.image', 'image'],
        ['questions.1.temp_image_uuid', 'image'],
        ['questions.1.existing_media_uuid', 'image'],
    ];

    for (const [serverKey, clientKey] of mapped) {
        it(`maps ${serverKey} to its field`, () => {
            const { quiz } = loadQuiz({ initial: { questions: [validQuestion('1'), validQuestion('2')] } });
            const target = quiz.serverErrorTarget(serverKey);
            const expected = serverKey.startsWith('questions.1.') ? `oq.${quiz.questions[1].uid}.${clientKey}` : clientKey;

            assert.equal(target?.key, expected);
            assert.equal(target.order[1], serverKey.startsWith('questions.1.') ? 1 : -1);
        });
    }

    for (const unmapped of ['theme.preset', 'theme.background_color', 'questions.5.question_text', 'something_else']) {
        it(`leaves ${unmapped} to the server summary`, () => {
            const { quiz } = loadQuiz();

            assert.equal(quiz.serverErrorTarget(unmapped), null);
        });
    }

    it('reveals the first mapped server error with one toast and stops the next click until the field changes', async () => {
        const { quiz, toasts, nativeSubmits } = loadQuiz({
            initial: { questions: [validQuestion('1', { time_limit_sec: '7.5' }), validQuestion('2')] },
            serverErrors: { 'questions.1.points': ['Server points.'], 'theme.preset': ['Theme.'] },
        });
        await settle();

        assert.equal(quiz.submissionAttempted, true);
        assert.equal(quiz.revealedKey, `oq.${quiz.questions[0].uid}.time`);
        assert.deepEqual(toasts, [{ type: 'warning', message: 'time integer' }]);

        quiz.questions[0].time_limit_sec = 30;
        quiz.prepareForSubmit({ preventDefault() {}, target: form() });
        await settle();
        assert.equal(quiz.revealedKey, `oq.${quiz.questions[1].uid}.points`);
        assert.equal(toasts.at(-1).message, 'Server points.');
        assert.equal(nativeSubmits.length, 0);

        quiz.questions[1].points = 900;
        quiz.prepareForSubmit({ preventDefault() {}, target: form() });
        await settle();
        assert.equal(nativeSubmits.length, 1);
    });

    it('drops a server picture error once the file picker is opened for that question', () => {
        const { quiz } = loadQuiz({
            initial: { questions: [validQuestion('1'), validQuestion('2')] },
            validationErrors: { 'questions.1.image': ['The picture is gone.'] },
            serverErrors: { 'questions.1.image': ['The picture is gone.'] },
        });

        assert.deepEqual(keysOf(quiz), [`oq.${quiz.questions[1].uid}.image`]);

        quiz.clearFieldError(1, 'image');
        assert.deepEqual(quiz.collectErrors(), []);
    });

    it('keeps a question count refusal until the number of questions changes', () => {
        const { quiz } = loadQuiz({ initial: { questions: [validQuestion('1'), validQuestion('2')] }, serverErrors: { questions: ['Too many.'] } });

        quiz.questions[0].question_text = 'Changed';
        assert.deepEqual(keysOf(quiz), ['questions']);

        quiz.removeQuestion(1);
        assert.deepEqual(quiz.collectErrors(), []);
    });

    it('shows a server line only while its server entry is unchanged and the client reports nothing for that field', () => {
        const { quiz } = loadQuiz({ serverErrors: { name: ['Name taken.'], subject_id: ['Subject refused.'] } });

        assert.equal(quiz.showsServerError('name', ''), true);
        assert.equal(quiz.showsServerError('subject', ''), true);
        assert.equal(quiz.showsServerError('name', 'name min'), false);
        assert.equal(quiz.showsServerError('description', ''), false);

        quiz.form.name = 'Kimyo viktorinasi 2';
        assert.equal(quiz.showsServerError('name', ''), false);
        assert.equal(quiz.showsServerError('subject', ''), true);

        quiz.form.name = 'Kimyo viktorinasi';
        assert.equal(quiz.showsServerError('name', ''), true);
    });
});
