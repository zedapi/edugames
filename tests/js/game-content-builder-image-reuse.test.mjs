import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';
import * as errorReveal from '../../resources/js/lib/builder-error-reveal.js';

const appSource = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const buildersSource = appSource.slice(
    appSource.indexOf('const normalizeBuilderType = (type) =>'),
    appSource.indexOf('\nconst startAlpine = () =>'),
);

const UPLOAD_URL = 'https://edugames.test/uz/games/questions/image/upload';
const SHARED = '11111111-1111-4111-8111-111111111111';
const OTHER = '22222222-2222-4222-8222-222222222222';
const SAVED = '33333333-3333-4333-8333-333333333333';
const COVER = '44444444-4444-4444-8444-444444444444';

const settle = () => new Promise((resolve) => setImmediate(resolve));

function loadContext({ uploadMediaUuid = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', uploadReply = null, watchResult = null } = {}) {
    const deletes = [];
    const revoked = [];
    const uploads = [];
    const toasts = [];
    const storage = new Map();
    let blobCounter = 0;
    const listen = () => {};

    const window = {
        crypto: globalThis.crypto,
        location: { origin: 'https://edugames.test' },
        setTimeout: () => 0,
        clearTimeout: () => {},
        addEventListener: listen,
        dispatchEvent: (event) => toasts.push(event),
        HTMLFormElement: { prototype: { submit() {} } },
    };
    const context = {
        window,
        ...errorReveal,
        document: {
            documentElement: { lang: 'uz' },
            visibilityState: 'visible',
            addEventListener: listen,
            querySelector: () => null,
            getElementById: () => null,
        },
        localStorage: {
            getItem: (key) => (storage.has(key) ? storage.get(key) : null),
            setItem: (key, value) => storage.set(key, String(value)),
            removeItem: (key) => storage.delete(key),
        },
        URL,
        CustomEvent: class { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } },
        FormData: class {
            constructor() { this.entries = []; }
            append(name, value) { this.entries.push([name, value]); }
        },
        readMigrated: (key) => (storage.has(key) ? storage.get(key) : null),
        revokeObjectUrl: (url) => {
            if (typeof url === 'string' && url.startsWith('blob:')) {
                revoked.push(url);
            }
        },
        replaceObjectUrl: (target, key) => {
            if (typeof target[key] === 'string' && target[key].startsWith('blob:')) {
                revoked.push(target[key]);
            }
            blobCounter += 1;
            target[key] = `blob:https://edugames.test/local-${blobCounter}`;

            return target[key];
        },
        imageUploadError: () => '',
        resolveCachedImagePreviewUrl: async (url) => url,
        mediaReference: (uuid, legacy = '') => String(uuid ?? '').trim() || String(legacy ?? '').trim(),
        mediaFieldName: (base) => `${base}_uuid`,
        temporaryMediaDeleteUrl: (template, mediaId) => String(template).replace('__MEDIA__', mediaId),
        destroyTemporaryMedia: async (template, mediaId) => {
            deletes.push(mediaId);

            return true;
        },
        watchTemporaryImage: async () => watchResult || { state: 'ready', previewUrl: '', message: '' },
        requestJsonWithSessionRecovery: async (url, options = {}) => {
            if (options.method === 'POST' && url === UPLOAD_URL) {
                uploads.push(options.body.entries.map(([name, value]) => [name, typeof value === 'string' ? value : 'file']));

                if (uploadReply) {
                    return uploadReply;
                }

                return {
                    response: { ok: true, status: 200 },
                    payload: { data: { media_uuid: uploadMediaUuid, original_name: 'picked.png', preview_url: `/uz/games/temp-media/${uploadMediaUuid}/preview` } },
                };
            }

            return { response: { ok: true, status: 200 }, payload: {} };
        },
    };

    vm.runInNewContext(buildersSource, context);

    return { context, deletes, revoked, uploads, toasts, storage };
}

const question = (overrides = {}) => ({
    type: 'test',
    prompt: '',
    options: [{ text: 'A' }, { text: 'B' }],
    ...overrides,
});

function loadBuilder(questions, { imageReuse = { enabled: true, applied: 'Rasm qo\'yilgan savollar: :count' }, restoreDraft = false, labels = {}, gameKey = 'tug_of_war', ...rest } = {}) {
    const harness = loadContext(rest);
    const builder = harness.context.window.gameContentBuilder({
        min: 1,
        max: 20,
        draftKey: 'edugames:builder:tug_of_war:draft',
        imageUploadUrl: UPLOAD_URL,
        tempMediaDeleteUrlTemplate: '/uz/games/temp-media/__MEDIA__',
        restoreDraft,
        initial: { game_key: gameKey, visibility: 'private', questions },
        labels,
        imageReuse,
    });
    builder.$nextTick = (callback) => callback?.();
    builder.$refs = {};
    builder.init();

    return { ...harness, builder };
}

function loadQuiz(questions, { imageReuse = { enabled: true, applied: ':count' }, validationErrors = {}, labels = {}, ...rest } = {}) {
    const harness = loadContext(rest);
    const quiz = harness.context.window.onlineQuizSubjectForm({
        validationErrors,
        questionImageUploadUrl: UPLOAD_URL,
        tempMediaDeleteUrlTemplate: '/uz/games/temp-media/__MEDIA__',
        initial: { name: 'Quiz', questions },
        labels,
        imageReuse,
    });
    quiz.$nextTick = (callback) => callback?.();
    quiz.$refs = {};
    quiz.$root = { querySelector: () => null };
    quiz.init();

    return { ...harness, quiz };
}

const sharedTemp = (prompt) => question({ prompt, temp_image_uuid: SHARED, imagePreviewUrl: `/uz/games/temp-media/${SHARED}/preview` });

describe('content set builder: a temp upload held by several questions', () => {
    it('sends no DELETE while another question holds the id, and exactly one for the last holder', async () => {
        const { builder, deletes } = loadBuilder([sharedTemp('1'), sharedTemp('2'), sharedTemp('3')]);
        const [first, second, third] = builder.questions;

        builder.clearQuestionImage(first);
        await settle();
        assert.deepEqual(deletes, []);
        assert.equal(second.temp_image_id, SHARED);
        assert.equal(third.temp_image_id, SHARED);
        assert.equal(builder.questionHasImage(first), false);

        builder.removeQuestion(builder.questions.indexOf(second));
        await settle();
        assert.deepEqual(deletes, []);
        assert.equal(third.temp_image_id, SHARED);

        builder.clearQuestionImage(third);
        await settle();
        assert.deepEqual(deletes, [SHARED]);
    });

    it('does not ask the server to replace a shared temp upload when one holder picks a new file', async () => {
        const { builder, uploads, deletes } = loadBuilder([sharedTemp('1'), sharedTemp('2')]);
        const [first, second] = builder.questions;

        await builder.uploadQuestionImage(first, { target: { files: [{ name: 'new.png', size: 10 }], value: 'x' } });

        assert.equal(uploads.length, 1);
        assert.equal(uploads[0].some(([name]) => name.startsWith('replace_media')), false);
        assert.equal(second.temp_image_id, SHARED);
        assert.notEqual(first.temp_image_id, SHARED);
        assert.deepEqual(deletes, []);
    });

    it('still replaces a temp upload that no other question holds', async () => {
        const { builder, uploads } = loadBuilder([sharedTemp('1'), question({ prompt: '2' })]);

        await builder.uploadQuestionImage(builder.questions[0], { target: { files: [{ name: 'new.png', size: 10 }], value: 'x' } });

        assert.deepEqual(uploads[0].find(([name]) => name.startsWith('replace_media')), ['replace_media_uuid', SHARED]);
    });

    it('sends one DELETE per distinct temp id on Clear draft and none for a saved picture', async () => {
        const { builder, deletes } = loadBuilder([
            sharedTemp('1'),
            sharedTemp('2'),
            sharedTemp('3'),
            question({ prompt: '4', temp_image_uuid: OTHER }),
            question({ prompt: '5', existing_media_uuid: SAVED }),
            question({ prompt: '6', temp_image_uuid: SAVED }),
        ]);
        builder.coverMediaId = COVER;
        builder.coverIsTemporary = true;

        builder.clearDraft();
        await settle();

        assert.deepEqual([...deletes].sort(), [COVER, OTHER, SHARED].sort());
    });

    it('revokes a blob preview only after the last question showing it lets go', async () => {
        const { builder, revoked } = loadBuilder([question({ prompt: '1' }), question({ prompt: '2' })]);
        const [source, target] = builder.questions;

        await builder.uploadQuestionImage(source, { target: { files: [{ name: 'a.png', size: 10 }], value: 'x' } });
        const blob = source.imageLocalPreviewUrl;
        assert.match(blob, /^blob:/);

        builder.openImageReuse(source);
        builder.applyImageReuse();
        assert.equal(target.imagePreviewUrl, blob);

        builder.clearQuestionImage(source);
        assert.deepEqual(revoked, []);

        builder.clearQuestionImage(target);
        assert.deepEqual(revoked, [blob]);
    });

    it('keeps the shared ids through a draft round-trip', () => {
        const { builder, storage } = loadBuilder([sharedTemp('1'), sharedTemp('2'), question({ prompt: '3' })]);
        builder.persistDraft();

        const restored = loadBuilder([], { restoreDraft: true });
        restored.storage.set('edugames:builder:tug_of_war:draft', storage.get('edugames:builder:tug_of_war:draft'));
        restored.builder.restoreDraft();

        assert.deepEqual([...restored.builder.questions.map((row) => row.temp_image_id)], [SHARED, SHARED, '']);
        assert.equal(restored.builder.imageSharedCount(restored.builder.questions[0]), 2);
    });

    it('clears a restored shared picture without leaving a stale preview behind', async () => {
        const { builder, storage } = loadBuilder([sharedTemp('1'), sharedTemp('2')]);
        builder.persistDraft();

        const restored = loadBuilder([], { restoreDraft: true });
        restored.storage.set('edugames:builder:tug_of_war:draft', storage.get('edugames:builder:tug_of_war:draft'));
        restored.builder.restoreDraft();
        const [first, second] = restored.builder.questions;

        restored.builder.clearQuestionImage(first);
        await settle();

        assert.equal(restored.builder.questionHasImage(first), false);
        assert.equal(first.imagePreviewUrl, '');
        assert.equal(second.temp_image_id, SHARED);
        assert.deepEqual(restored.deletes, []);
    });

    it('keeps an applied saved picture when the draft is older than the temp-media window', () => {
        const { builder } = loadBuilder([]);
        const draft = {
            questions: [
                { prompt: '1', existing_media_id: SAVED, temp_image_id: '' },
                { prompt: '2', existing_media_id: '', temp_image_id: SAVED, imageServerPreviewUrl: '/saved.webp' },
                { prompt: '3', existing_media_id: '', temp_image_id: OTHER, imageServerPreviewUrl: '/temp.webp' },
            ],
        };

        builder.pruneExpiredTemporaryDraftMedia(draft);

        assert.deepEqual(draft.questions.map((row) => row.temp_image_id), ['', SAVED, '']);
    });
});

describe('content set builder: use this image in other questions', () => {
    it('pre-selects only the questions of the active type that have no picture, and applies the source id', async () => {
        const { builder, deletes, toasts, storage } = loadBuilder([
            question({ prompt: 'Manba' }),
            question({ prompt: 'Rasmsiz' }),
            question({ prompt: 'Rasmli', temp_image_uuid: OTHER, imagePreviewUrl: '/other.webp' }),
            question({ prompt: 'Mantiqiy', type: 'yes_no' }),
        ]);
        const [source, empty, withImage, yesNo] = builder.questions;
        await builder.uploadQuestionImage(source, { target: { files: [{ name: 'a.png', size: 10 }], value: 'x' } });
        const mediaId = source.temp_image_id;

        assert.equal(builder.canReuseImage(source), true);
        builder.openImageReuse(source);

        assert.deepEqual(builder.imageReuseRows(), [empty, withImage]);
        assert.deepEqual(builder.imageReuse.selected, [empty.id]);
        assert.equal(builder.imageReuseReplaceCount(), 0);

        builder.selectAllImageReuseRows();
        assert.equal(builder.imageReuseReplaceCount(), 1);

        builder.applyImageReuse();
        await settle();

        assert.equal(builder.imageReuse.open, false);
        assert.equal(empty.temp_image_id, mediaId);
        assert.equal(withImage.temp_image_id, mediaId);
        assert.equal(withImage.imageServerPreviewUrl, source.imageServerPreviewUrl);
        assert.equal(yesNo.temp_image_id, '');
        assert.deepEqual(deletes, [OTHER]);
        assert.equal(builder.imageSharedCount(source), 3);
        assert.equal(toasts.at(-1).detail.type, 'success');
        assert.equal(toasts.at(-1).detail.message, 'Rasm qo\'yilgan savollar: 2');

        const draft = JSON.parse(storage.get('edugames:builder:tug_of_war:draft'));
        assert.deepEqual(draft.questions.map((row) => row.temp_image_id), [mediaId, mediaId, mediaId, '']);
    });

    it('applies a saved picture by its id and never deletes it when a target is cleared', async () => {
        const { builder, deletes } = loadBuilder([
            question({ prompt: '1', existing_media_uuid: SAVED, imagePreviewUrl: '/saved.webp', imageName: 'saved.webp' }),
            question({ prompt: '2' }),
        ]);
        const [source, target] = builder.questions;

        builder.openImageReuse(source);
        builder.applyImageReuse();
        assert.equal(target.temp_image_id, SAVED);
        assert.equal(target.imagePreviewUrl, '/saved.webp');

        builder.clearQuestionImage(target);
        await settle();

        assert.deepEqual(deletes, []);
        assert.equal(builder.questionHasImage(target), false);
        assert.equal(source.existing_media_id, SAVED);
    });

    it('never deletes a question\'s own saved picture applied back to it once it is the last holder', async () => {
        const { builder, deletes } = loadBuilder([
            question({ prompt: '1', existing_media_uuid: SAVED, imagePreviewUrl: '/saved.webp', imageName: 'saved.webp' }),
            question({ prompt: '2', existing_media_uuid: SAVED, remove_image: true }),
        ]);
        const target = builder.questions[1];

        builder.openImageReuse(builder.questions[0]);
        builder.applyImageReuse();
        assert.equal(target.temp_image_id, SAVED);
        assert.equal(target.existing_media_id, SAVED);

        builder.removeQuestion(0);
        assert.deepEqual(builder.questions, [target]);

        builder.clearQuestionImage(target);
        await settle();

        assert.deepEqual(deletes, []);
    });

    it('releases a previous temp upload held by two targets once, after both are replaced', async () => {
        const { builder, deletes } = loadBuilder([
            question({ prompt: '1', temp_image_uuid: SHARED, imagePreviewUrl: '/a.webp' }),
            question({ prompt: '2', temp_image_uuid: OTHER, imagePreviewUrl: '/b.webp' }),
            question({ prompt: '3', temp_image_uuid: OTHER, imagePreviewUrl: '/b.webp' }),
        ]);

        builder.openImageReuse(builder.questions[0]);
        builder.selectAllImageReuseRows();
        builder.applyImageReuse();
        await settle();

        assert.deepEqual(deletes, [OTHER]);
    });

    it('offers nothing when the flag is off, while a picture uploads, or with no other question of the type', async () => {
        const off = loadBuilder([sharedTemp('1'), question({ prompt: '2' })], { imageReuse: null });
        assert.equal(off.builder.canReuseImage(off.builder.questions[0]), false);
        assert.equal(off.builder.imageSharedCount(off.builder.questions[0]), 0);
        off.builder.openImageReuse(off.builder.questions[0]);
        assert.equal(off.builder.imageReuse.open, false);

        const on = loadBuilder([sharedTemp('1'), question({ prompt: '2', type: 'yes_no' })]);
        assert.equal(on.builder.canReuseImage(on.builder.questions[0]), false);

        const busy = loadBuilder([sharedTemp('1'), question({ prompt: '2' })]);
        busy.builder.questions[0].imageUploading = true;
        assert.equal(busy.builder.canReuseImage(busy.builder.questions[0]), false);
        busy.builder.questions[0].imageUploading = false;
        busy.builder.questions[0].imageError = 'failed';
        assert.equal(busy.builder.canReuseImage(busy.builder.questions[0]), false);
    });

    it('keeps an uploading row out of the selection and shows the empty state when no other question is left', () => {
        const { builder } = loadBuilder([sharedTemp('1'), question({ prompt: '2' }), question({ prompt: '3' })]);
        const [source, uploading, idle] = builder.questions;
        uploading.imageUploading = true;

        builder.openImageReuse(source);
        assert.deepEqual(builder.imageReuse.selected, [idle.id]);
        builder.selectAllImageReuseRows();
        // Select all now adds the visible keys to what is already ticked (F22),
        // so the list is rebuilt: compare the values, not the array identity.
        assert.deepEqual([...builder.imageReuse.selected], [idle.id]);

        builder.questions.splice(1, 2);
        assert.deepEqual(builder.imageReuseRows(), []);
        assert.equal(builder.imageReuseSelectedRows().length, 0);
        builder.applyImageReuse();
        assert.equal(builder.imageReuse.open, true);
    });
});

describe('online quiz subject form: a temp upload held by several questions', () => {
    const quizQuestion = (text, overrides = {}) => ({ question_text: text, option_a: 'A', option_b: 'B', correct_option: 0, ...overrides });

    it('sends no DELETE while another question holds the id, and exactly one for the last holder', async () => {
        const { quiz, deletes } = loadQuiz([
            quizQuestion('1', { temp_image_uuid: SHARED, imagePreviewUrl: '/a.webp' }),
            quizQuestion('2', { temp_image_uuid: SHARED, imagePreviewUrl: '/a.webp' }),
            quizQuestion('3', { temp_image_uuid: SHARED, imagePreviewUrl: '/a.webp' }),
        ]);
        const [first, second, third] = quiz.questions;

        quiz.clearQuestionImage(first);
        quiz.removeQuestion(quiz.questions.indexOf(second));
        await settle();
        assert.deepEqual(deletes, []);
        assert.equal(third.temp_image_id, SHARED);

        quiz.clearQuestionImage(third);
        await settle();
        assert.deepEqual(deletes, [SHARED]);
    });

    it('applies one upload to the selected questions and skips the replace for a shared id', async () => {
        const { quiz, uploads, deletes } = loadQuiz([quizQuestion('1'), quizQuestion('2'), quizQuestion('3')]);
        const [source, second, third] = quiz.questions;
        await quiz.uploadQuestionImage(source, { target: { files: [{ name: 'a.png', size: 10 }], value: 'x' } });
        const mediaId = source.temp_image_id;

        quiz.openImageReuse(source);
        assert.deepEqual(quiz.imageReuse.selected, [String(second.uid), String(third.uid)]);
        quiz.applyImageReuse();
        assert.deepEqual([second.temp_image_id, third.temp_image_id], [mediaId, mediaId]);
        assert.equal(quiz.questionTempMediaValue(third), mediaId);

        await quiz.uploadQuestionImage(second, { target: { files: [{ name: 'b.png', size: 10 }], value: 'x' } });
        assert.equal(uploads[1].some(([name]) => name.startsWith('replace_media')), false);
        assert.equal(third.temp_image_id, mediaId);
        assert.deepEqual(deletes, []);
    });

    it('drops the server picture error once Apply or Clear settles that question', async () => {
        const gone = 'The picture for “Savol 2” is no longer available. Please upload it again.';
        const { quiz } = loadQuiz([quizQuestion('1'), quizQuestion('2'), quizQuestion('3')], {
            validationErrors: { 'questions.1.image': [gone], 'questions.2.image': [gone] },
        });
        const [source, second, third] = quiz.questions;
        await quiz.uploadQuestionImage(source, { target: { files: [{ name: 'a.png', size: 10 }], value: 'x' } });
        assert.equal(quiz.fieldError(1, 'image'), gone);

        quiz.openImageReuse(source);
        quiz.imageReuse.selected = [String(second.uid)];
        quiz.applyImageReuse();
        assert.equal(quiz.fieldError(1, 'image'), '');
        assert.equal(quiz.fieldError(2, 'image'), gone);

        quiz.clearQuestionImage(third);
        assert.equal(quiz.fieldError(2, 'image'), '');
    });

    it('does not offer a question whose picture the server refused as a source until it is uploaded again', async () => {
        const { quiz } = loadQuiz([
            quizQuestion('1', { temp_image_uuid: SHARED, imagePreviewUrl: '/a.webp' }),
            quizQuestion('2'),
            quizQuestion('3'),
        ], { validationErrors: { 'questions.0.image': ['gone'] } });
        const [source] = quiz.questions;
        assert.equal(quiz.canReuseImage(source), false);

        await quiz.uploadQuestionImage(source, { target: { files: [{ name: 'a.png', size: 10 }], value: 'x' } });
        assert.equal(quiz.canReuseImage(source), true);
    });
});

describe('a refused replacement in the question builders', () => {
    const REFUSED = {
        response: { ok: false, status: 422 },
        payload: { message: 'Rasm qabul qilinmadi', errors: { image: ['Rasm qabul qilinmadi'] } },
    };
    const ACCEPTED_THEN_REFUSED = {
        reply: {
            response: { ok: true, status: 202 },
            payload: { data: { media_uuid: 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', original_name: 'new.png', preview_url: '', state: 'processing' } },
        },
        watch: { state: 'blocked', previewUrl: '', message: 'Rasm qabul qilinmadi' },
    };
    const pick = { target: { files: [{ name: 'new.png', size: 10 }], value: 'x' } };

    it('keeps the temporary upload a question already had when the upload itself is refused', async () => {
        const { builder } = loadBuilder([question()], { uploadReply: REFUSED });
        const first = builder.questions[0];

        first.temp_image_id = 'uuid-A';
        first.imageServerPreviewUrl = '/uz/games/temp-media/uuid-A/preview';
        first.imagePreviewUrl = '/uz/games/temp-media/uuid-A/preview';
        first.imageName = 'a.png';

        await builder.uploadQuestionImage(first, pick);

        // A 422 is answered before the server stores anything, so the replaced upload is alive.
        assert.equal(first.temp_image_id, 'uuid-A');
        assert.equal(first.imagePreviewUrl, '/uz/games/temp-media/uuid-A/preview');
        assert.equal(first.remove_image, false);
    });

    it('falls back to the saved picture when an accepted question upload is then refused', async () => {
        const { builder } = loadBuilder([question()], {
            uploadReply: ACCEPTED_THEN_REFUSED.reply,
            watchResult: ACCEPTED_THEN_REFUSED.watch,
        });
        const first = builder.questions[0];

        first.temp_image_id = 'uuid-A';
        first.imageServerPreviewUrl = '/uz/games/temp-media/uuid-A/preview';
        first.existingImagePreviewUrl = '/uz/images/saved';

        await builder.uploadQuestionImage(first, pick);

        // The server purged the replaced row once it stored the new one.
        assert.equal(first.temp_image_id, '');
        assert.equal(first.imagePreviewUrl, '/uz/images/saved');
    });

    it('keeps the temporary cover the builder already had when the upload itself is refused', async () => {
        const { builder } = loadBuilder([question()], { uploadReply: REFUSED });

        builder.coverUploadUrl = UPLOAD_URL;
        builder.coverMediaId = 'uuid-COVER';
        builder.coverIsTemporary = true;
        builder.coverPreviewUrl = '/uz/games/temp-media/uuid-COVER/preview';

        await builder.uploadCoverImage(pick);

        assert.equal(builder.coverMediaId, 'uuid-COVER');
        assert.equal(builder.coverIsTemporary, true);
    });

    it('keeps the temporary upload a quiz question already had when the upload itself is refused', async () => {
        const { quiz } = loadQuiz([{ question: 'Savol', options: ['A', 'B'], correct: 0 }], { uploadReply: REFUSED });
        const first = quiz.questions[0];

        first.temp_image_id = 'uuid-A';
        first.imageServerPreviewUrl = '/uz/games/temp-media/uuid-A/preview';

        await quiz.uploadQuestionImage(first, pick);

        assert.equal(first.temp_image_id, 'uuid-A');
        assert.equal(first.imagePreviewUrl, '/uz/games/temp-media/uuid-A/preview');
    });
});

describe('a refused cover replacement in the quiz subject form', () => {
    it('keeps the temporary cover it already had when the upload itself is refused', async () => {
        const { quiz } = loadQuiz([{ question: 'Savol', options: ['A', 'B'], correct: 0 }], {
            uploadReply: { response: { ok: false, status: 422 }, payload: { message: 'Rasm qabul qilinmadi' } },
        });

        quiz.coverUploadUrl = UPLOAD_URL;
        quiz.coverMediaId = 'uuid-COVER';
        quiz.coverIsTemporary = true;
        quiz.coverPreviewUrl = '/uz/games/temp-media/uuid-COVER/preview';

        await quiz.uploadCoverImage({ target: { files: [{ name: 'new.png', size: 10 }], value: 'x' } });

        assert.equal(quiz.coverMediaId, 'uuid-COVER');
        assert.equal(quiz.coverIsTemporary, true);
        assert.equal(quiz.coverPreviewUrl, '/uz/games/temp-media/uuid-COVER/preview');
    });
});

describe('a cover upload the server accepted and the CDN then refused', () => {
    it('falls back to the saved cover the builder save will keep', async () => {
        const { builder } = loadBuilder([question()], {
            uploadReply: {
                response: { ok: true, status: 202 },
                payload: { data: { media_uuid: 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', original_name: 'new.png', preview_url: '', state: 'processing' } },
            },
            watchResult: { state: 'blocked', previewUrl: '', message: 'Rasm qabul qilinmadi' },
        });

        builder.coverUploadUrl = UPLOAD_URL;
        builder.coverMediaId = 'uuid-COVER';
        builder.coverIsTemporary = true;
        builder.coverPreviewUrl = '/uz/games/temp-media/uuid-COVER/preview';
        builder.existingCoverPreviewUrl = '/uz/images/saved-cover';

        await builder.uploadCoverImage({ target: { files: [{ name: 'new.png', size: 10 }], value: 'x' } });

        // The server purged the replaced cover once it stored the new one, so the slot shows what
        // the save will keep rather than a url nothing serves.
        assert.equal(builder.coverMediaId, '');
        assert.equal(builder.coverIsTemporary, false);
        assert.equal(builder.coverPreviewUrl, '/uz/images/saved-cover');
    });
});

describe('a refusal and the removal the operator had already asked for', () => {
    const REFUSED_AT_UPLOAD = { response: { ok: false, status: 422 }, payload: { message: 'Rasm qabul qilinmadi' } };
    const ACCEPTED = {
        response: { ok: true, status: 202 },
        payload: { data: { media_uuid: 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', original_name: 'new.png', preview_url: '', state: 'processing' } },
    };
    const REFUSED_BY_CDN = { state: 'blocked', previewUrl: '', message: 'Rasm qabul qilinmadi' };
    const pick = { target: { files: [{ name: 'new.png', size: 10 }], value: 'x' } };

    /**
     * Choosing a file cancels a pending removal, so a refusal has to hand that decision back. A
     * refusal that left the flag cleared would keep a picture the operator had asked to drop, and
     * show it as though they had changed their mind.
     */
    it('hands the question removal back when the upload itself is refused', async () => {
        const { builder } = loadBuilder([question()], { uploadReply: REFUSED_AT_UPLOAD });
        const first = builder.questions[0];

        first.existing_media_id = SAVED;
        first.existingImagePreviewUrl = '/uz/images/saved';
        first.imagePreviewUrl = '';
        first.remove_image = true;

        await builder.uploadQuestionImage(first, pick);

        assert.equal(first.remove_image, true, 'the refusal must not cancel the removal');
        assert.equal(first.imagePreviewUrl, '', 'nothing stands in for a picture the save is dropping');
    });

    it('hands the question removal back when the CDN refuses an upload the server accepted', async () => {
        const { builder } = loadBuilder([question()], { uploadReply: ACCEPTED, watchResult: REFUSED_BY_CDN });
        const first = builder.questions[0];

        first.existing_media_id = SAVED;
        first.existingImagePreviewUrl = '/uz/images/saved';
        first.imagePreviewUrl = '';
        first.remove_image = true;

        await builder.uploadQuestionImage(first, pick);

        assert.equal(first.remove_image, true, 'the refusal must not cancel the removal');
        assert.equal(first.imagePreviewUrl, '');
    });

    it('hands the quiz question removal back when the upload itself is refused', async () => {
        const { quiz } = loadQuiz([{ question: 'Savol', options: ['A', 'B'], correct: 0 }], { uploadReply: REFUSED_AT_UPLOAD });
        const first = quiz.questions[0];

        first.existing_media_id = SAVED;
        first.existingImagePreviewUrl = '/uz/images/saved';
        first.imagePreviewUrl = '';
        first.remove_image = true;

        await quiz.uploadQuestionImage(first, pick);

        assert.equal(first.remove_image, true);
        assert.equal(first.imagePreviewUrl, '');
    });

    it('hands the cover removal back when the upload itself is refused', async () => {
        const { builder } = loadBuilder([question()], { uploadReply: REFUSED_AT_UPLOAD });

        builder.coverUploadUrl = UPLOAD_URL;
        builder.existingCoverMediaId = COVER;
        builder.existingCoverPreviewUrl = '/uz/images/saved-cover';
        builder.coverPreviewUrl = '';
        builder.removeCover = true;

        await builder.uploadCoverImage(pick);

        assert.equal(builder.removeCover, true, 'the refusal must not cancel the removal');
        assert.equal(builder.coverPreviewUrl, '');
    });

    it('hands the cover removal back when the CDN refuses an upload the server accepted', async () => {
        const { builder } = loadBuilder([question()], { uploadReply: ACCEPTED, watchResult: REFUSED_BY_CDN });

        builder.coverUploadUrl = UPLOAD_URL;
        builder.existingCoverMediaId = COVER;
        builder.existingCoverPreviewUrl = '/uz/images/saved-cover';
        builder.coverPreviewUrl = '';
        builder.removeCover = true;

        await builder.uploadCoverImage(pick);

        assert.equal(builder.removeCover, true, 'the refusal must not cancel the removal');
        assert.equal(builder.coverPreviewUrl, '');
    });

    it('hands the quiz cover removal back when the CDN refuses an upload the server accepted', async () => {
        const { quiz } = loadQuiz([{ question: 'Savol', options: ['A', 'B'], correct: 0 }], {
            uploadReply: ACCEPTED,
            watchResult: REFUSED_BY_CDN,
        });

        quiz.coverUploadUrl = UPLOAD_URL;
        quiz.existingCoverMediaId = COVER;
        quiz.existingCoverPreviewUrl = '/uz/images/saved-cover';
        quiz.coverPreviewUrl = '';
        quiz.removeCover = true;

        await quiz.uploadCoverImage(pick);

        assert.equal(quiz.removeCover, true);
        assert.equal(quiz.coverPreviewUrl, '');
    });
});

describe('what the quiz subject form calls the saved picture', () => {
    /**
     * An `old()` replay seeds the current fields from whatever the refused form posted, so a slot
     * holding a temporary upload carries that upload's url. Naming it the saved picture would make
     * a later refusal fall back to a url the server has already purged.
     */
    it('does not take a temporary upload url as the saved one', () => {
        const { quiz } = loadQuiz([{
            question: 'Savol',
            options: ['A', 'B'],
            correct: 0,
            temp_image_uuid: SHARED,
            imagePreviewUrl: `/uz/games/temp-media/${SHARED}/preview`,
            imageName: 'temp.png',
        }]);

        assert.equal(quiz.questions[0].existingImagePreviewUrl, '');
        assert.equal(quiz.questions[0].existingImageName, '');
        assert.equal(quiz.questions[0].temp_image_id, SHARED);
    });

    it('takes the slot url as the saved one when no temporary upload sits over it', () => {
        const { quiz } = loadQuiz([{
            question: 'Savol',
            options: ['A', 'B'],
            correct: 0,
            existing_media_uuid: SAVED,
            imagePreviewUrl: '/uz/images/saved',
            imageName: 'saved.png',
        }]);

        assert.equal(quiz.questions[0].existingImagePreviewUrl, '/uz/images/saved');
        assert.equal(quiz.questions[0].existingImageName, 'saved.png');
    });

    it('prefers the saved url the server named over the slot url', () => {
        const { quiz } = loadQuiz([{
            question: 'Savol',
            options: ['A', 'B'],
            correct: 0,
            existing_media_uuid: SAVED,
            temp_image_uuid: SHARED,
            existing_image_preview_url: '/uz/images/saved',
            existing_image_name: 'saved.png',
            imagePreviewUrl: `/uz/games/temp-media/${SHARED}/preview`,
        }]);

        assert.equal(quiz.questions[0].existingImagePreviewUrl, '/uz/images/saved');
        assert.equal(quiz.questions[0].existingImageName, 'saved.png');
    });
});

describe('what an unfinished upload writes on the form', () => {
    const ACCEPTED = {
        response: { ok: true, status: 202 },
        payload: { data: { media_uuid: 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', original_name: 'new.png', preview_url: '', state: 'processing' } },
    };
    const STILL_WORKING = { state: 'processing', previewUrl: '', message: '' };
    const WAITING = { imageProcessing: 'Tekshirilmoqda' };
    const pick = { target: { files: [{ name: 'new.png', size: 10 }], value: 'x' } };

    /**
     * "Checking the image..." is not a refusal, and the field it used to be written into is painted
     * as one. The waiting sentence belongs on the neutral status line.
     */
    it('leaves the quiz question error field empty while the CDN is still working', async () => {
        const { quiz } = loadQuiz([{ question: 'Savol', options: ['A', 'B'], correct: 0 }], {
            uploadReply: ACCEPTED,
            watchResult: STILL_WORKING,
            labels: WAITING,
        });
        const first = quiz.questions[0];

        await quiz.uploadQuestionImage(first, pick);

        assert.equal(first.imageError, '', 'the waiting sentence must not be painted as an error');
        assert.equal(first.imageProcessing, false, 'the status line is only on while the poll runs');
        assert.equal(first.temp_image_id, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc');
    });

    it('leaves the cover error field empty while the CDN is still working', async () => {
        const { builder } = loadBuilder([question()], { uploadReply: ACCEPTED, watchResult: STILL_WORKING, labels: WAITING });

        builder.coverUploadUrl = UPLOAD_URL;

        await builder.uploadCoverImage(pick);

        assert.equal(builder.coverError, '');
        assert.equal(builder.coverProcessing, false);
    });

    it('leaves the quiz cover error field empty while the CDN is still working', async () => {
        const { quiz } = loadQuiz([{ question: 'Savol', options: ['A', 'B'], correct: 0 }], {
            uploadReply: ACCEPTED,
            watchResult: STILL_WORKING,
            labels: WAITING,
        });

        quiz.coverUploadUrl = UPLOAD_URL;

        await quiz.uploadCoverImage(pick);

        assert.equal(quiz.coverError, '');
        assert.equal(quiz.coverProcessing, false);
    });
});

const pick = { target: { files: [{ name: 'new.png', size: 10 }], value: 'x' } };
const replaceField = (upload) => upload.find(([name]) => name.startsWith('replace_media'));

describe('Odd One Out builder: option picture upload', () => {
    const optionQuestion = (tempId = '') => question({
        prompt: 'Which one?',
        options: [{ text: '', temp_image_uuid: tempId }, { text: 'B' }, { text: 'C' }, { text: 'D' }],
    });

    it('asks the server to free the temporary upload a replacement supersedes, and sends nothing on a first upload', async () => {
        const { builder, uploads } = loadBuilder([optionQuestion(SHARED)], { gameKey: 'odd_one_out' });
        const [slot] = builder.questions[0].options;

        await builder.uploadOptionImage(builder.questions[0], slot, pick);
        assert.deepEqual(replaceField(uploads[0]), ['replace_media_uuid', SHARED]);

        const first = loadBuilder([optionQuestion()], { gameKey: 'odd_one_out' });
        await first.builder.uploadOptionImage(first.builder.questions[0], first.builder.questions[0].options[0], pick);
        assert.equal(replaceField(first.uploads[0]), undefined);
    });
});

describe('Odd One Out builder: the four-item floor', () => {
    const labels = { testOptionsRequired: 'two', testOptionsFourRequired: 'four', optionPlaceholder: 'Option :letter', optionOptionalPlaceholder: 'Option :letter optional' };
    const withOptions = (texts) => question({ prompt: 'Which one?', options: texts.map((text) => ({ text })) });

    it('refuses three filled items for this game and accepts four, an image-only item counting', () => {
        const { builder } = loadBuilder([withOptions(['A', 'B', 'C', ''])], { gameKey: 'odd_one_out', labels });
        const [q] = builder.questions;

        assert.equal(builder.testOptionsError(q), 'four');

        q.options[3].temp_image_id = SHARED;
        assert.equal(builder.testOptionsError(q), '');
    });

    it('keeps the two-item floor for another game', () => {
        const { builder } = loadBuilder([withOptions(['A', 'B', '', ''])], { labels });

        assert.equal(builder.testOptionsError(builder.questions[0]), '');
    });

    it('points the options error past an item that holds a picture', () => {
        const { builder } = loadBuilder([withOptions(['', 'B', '', ''])], { gameKey: 'odd_one_out', labels });
        const [q] = builder.questions;
        q.options[0].temp_image_id = SHARED;

        builder.builderItem = () => ({ querySelector: (selector) => selector });

        assert.equal(builder.questionTarget(q, 0, 'options').resolveFocus(), '[data-builder-option="2"]');
    });
});
