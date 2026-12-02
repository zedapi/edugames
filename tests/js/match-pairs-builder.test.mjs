import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';
import * as errorReveal from '../../resources/js/lib/builder-error-reveal.js';

const source = readFileSync(new URL('../../resources/js/match-pairs-builder.js', import.meta.url), 'utf8');

const createStorage = (seed = {}) => {
    const store = new Map(Object.entries(seed));

    return {
        getItem: (key) => (store.has(key) ? store.get(key) : null),
        setItem: (key, value) => store.set(key, String(value)),
        removeItem: (key) => store.delete(key),
    };
};

function loadBuilder({ storage = createStorage(), uploadResult = null, draftSyncUrl = '', draftResponse = async () => ({ response: { ok: true, status: 200 }, payload: {} }), serverErrors = {}, watchResult = null } = {}) {
    let blobs = 0;
    const listeners = {};
    const timers = new Map();
    const timerDelays = [];
    let timerId = 0;
    const draftWrites = [];
    const toasts = [];
    const listen = (type, handler) => {
        (listeners[type] ||= []).push(handler);
    };
    const window = {
        crypto: globalThis.crypto,
        builderErrorReveal: errorReveal,
        location: { origin: 'https://edugames.test' },
        setTimeout: (callback, delay) => {
            timerId += 1;
            timers.set(timerId, callback);
            timerDelays.push(delay);

            return timerId;
        },
        clearTimeout: (id) => timers.delete(id),
        addEventListener: listen,
        dispatchEvent: (event) => toasts.push(event),
        HTMLFormElement: { prototype: { submit() { this.submits += 1; } } },
        URL: { createObjectURL: () => `blob:https://edugames.test/${++blobs}` },
        edugamesWatchTemporaryImage: async () => watchResult || { state: 'processing', previewUrl: '', message: '' },
        edugamesRequestJson: async (url, options = {}, config = {}) => {
            if (options.method === 'PUT') {
                draftWrites.push({ url, keepalive: options.keepalive === true, config });

                return draftResponse();
            }

            return uploadResult;
        },
    };
    const document = {
        documentElement: { lang: 'uz' },
        addEventListener: listen,
        querySelector: () => null,
        visibilityState: 'visible',
    };
    const context = {
        window,
        document,
        localStorage: storage,
        URL,
        CustomEvent: class { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } },
        FormData: class { append() {} },
    };

    vm.runInNewContext(source, context);

    const builder = context.window.matchPairsBuilder({
        min: 1,
        max: 10,
        draftKey: 'edugames:builder:match_pairs:draft',
        draftSyncUrl,
        imageUploadUrl: '/uz/games/questions/image/upload',
        restoreDraft: true,
        labels: { leftImageRequired: 'left image required', gradeRequired: 'grade required', draftSuperseded: 'draft superseded' },
        initial: { game_key: 'match_pairs', visibility: 'private', pairs: [] },
        serverErrors,
    });
    builder.$nextTick = (callback) => callback?.();
    builder.$refs = {};
    builder.draftWrites = draftWrites;
    builder.toasts = toasts;
    builder.storage = storage;
    builder.timerDelays = timerDelays;
    builder.hidePage = () => {
        document.visibilityState = 'hidden';
        ['visibilitychange', 'pagehide', 'beforeunload'].forEach((type) => (listeners[type] || []).forEach((handler) => handler({ preventDefault() {}, returnValue: '' })));
    };
    builder.restoreFromBackForwardCache = () => (listeners.pageshow || []).forEach((handler) => handler({ persisted: true }));
    builder.runTimers = () => {
        const pending = [...timers.values()];
        timers.clear();
        pending.forEach((callback) => callback());
    };

    return builder;
}

const draftWith = (pairs) => JSON.stringify({
    v: 1,
    gameKey: 'match_pairs',
    updatedAt: new Date().toISOString(),
    form: { game_key: 'match_pairs', title: 'Hayvonlar', language: 'uz', grade_ids: ['6'], subject_id: '1', visibility: 'private' },
    cover: {},
    pairs,
});

describe('match pairs builder', () => {
    it('posts no persisted id for a pair restored from a draft that was never saved', () => {
        const storage = createStorage({
            'edugames:builder:match_pairs:draft': draftWith([
                { id: 'a8027c3b-d1a0-40cf-a231-ad96a5f94d7a', persistedId: '', left_type: 'text', left_text: 'Chap', right_type: 'text', right_text: "O'ng" },
                { id: 'b9138d4c-e2b1-41d0-b342-be07b6a05e8b', persistedId: '42', left_type: 'text', left_text: 'Eski', right_type: 'text', right_text: 'Juft' },
            ]),
        });
        const builder = loadBuilder({ storage });

        builder.init();

        assert.equal(builder.form.title, 'Hayvonlar');
        assert.deepEqual(Array.from(builder.pairs, (pair) => pair.persistedId), ['', '42']);
    });

    it('does not treat a side whose upload failed as having an image', async () => {
        const builder = loadBuilder({
            uploadResult: { response: { ok: false, status: 422 }, payload: { errors: { image: ['Rasm yuklanmadi.'] } } },
        });
        builder.init();
        const pair = builder.pairs[0];
        builder.setSideType(pair, 'left', 'image');

        await builder.uploadSideImage(pair, 'left', { target: { files: [{ name: 'pic.png', size: 100 }], value: 'pic.png' } });
        builder.submissionAttempted = true;

        assert.equal(pair.left_imageError, 'Rasm yuklanmadi.');
        assert.equal(builder.sideHasImage(pair, 'left'), false);
        assert.equal(builder.pairImageError(pair, 'left'), 'left image required');
    });

    it('keeps the temporary cover the builder already had when the upload itself is refused', async () => {
        const builder = loadBuilder({
            uploadResult: { response: { ok: false, status: 422 }, payload: { errors: { image: ['Rasm qabul qilinmadi.'] } } },
        });
        builder.init();
        builder.coverUploadUrl = '/uz/games/cover/image/upload';
        builder.coverMediaId = 'uuid-COVER';
        builder.coverIsTemporary = true;
        builder.coverPreviewUrl = '/uz/temp/COVER.webp';

        await builder.uploadCoverImage({ target: { files: [{ name: 'pic.png', size: 100 }], value: 'pic.png' } });

        // A 422 is answered before the server stores anything, so the replaced cover is alive.
        assert.equal(builder.coverMediaId, 'uuid-COVER');
        assert.equal(builder.coverIsTemporary, true);
        assert.equal(builder.coverPreviewUrl, '/uz/temp/COVER.webp');
    });

    it('leaves the cover error field empty while the CDN is still working', async () => {
        const builder = loadBuilder({
            uploadResult: {
                response: { ok: true, status: 202 },
                payload: { data: { media_uuid: 'uuid-NEW', original_name: 'pic.png', preview_url: '', state: 'processing' } },
            },
            watchResult: { state: 'processing', previewUrl: '', message: '' },
        });
        builder.init();
        builder.labels = { ...builder.labels, imageProcessing: 'Tekshirilmoqda' };
        builder.coverUploadUrl = '/uz/games/cover/image/upload';

        await builder.uploadCoverImage({ target: { files: [{ name: 'pic.png', size: 100 }], value: 'pic.png' } });

        assert.equal(builder.coverError, '', 'the waiting sentence must not be painted as an error');
        assert.equal(builder.coverProcessing, false);
    });

    it('hands the cover removal back when the upload itself is refused', async () => {
        const builder = loadBuilder({
            uploadResult: { response: { ok: false, status: 422 }, payload: { errors: { image: ['Rasm qabul qilinmadi.'] } } },
        });
        builder.init();
        builder.coverUploadUrl = '/uz/games/cover/image/upload';
        builder.existingCoverMediaId = 'uuid-SAVED';
        builder.existingCoverPreviewUrl = '/uz/images/saved-cover';
        builder.coverPreviewUrl = '';
        builder.removeCover = true;

        await builder.uploadCoverImage({ target: { files: [{ name: 'pic.png', size: 100 }], value: 'pic.png' } });

        assert.equal(builder.removeCover, true, 'the refusal must not cancel the removal');
        assert.equal(builder.coverPreviewUrl, '');
    });

    it('keeps the temporary upload a side already had when the upload itself is refused', async () => {
        const builder = loadBuilder({
            uploadResult: { response: { ok: false, status: 422 }, payload: { errors: { image: ['Rasm qabul qilinmadi.'] } } },
        });
        builder.init();
        const pair = builder.pairs[0];
        builder.setSideType(pair, 'left', 'image');
        pair.left_temp_image_id = 'uuid-A';
        pair.left_imagePreviewUrl = '/uz/temp/A.webp';
        pair.left_imageServerPreviewUrl = '/uz/temp/A.webp';
        pair.left_imageName = 'a.webp';

        await builder.uploadSideImage(pair, 'left', { target: { files: [{ name: 'pic.png', size: 100 }], value: 'pic.png' } });

        // A 422 is answered before the server stores anything, so the replaced upload is alive.
        assert.equal(pair.left_temp_image_id, 'uuid-A');
        assert.equal(pair.left_imagePreviewUrl, '/uz/temp/A.webp');
        assert.equal(pair.left_remove_image, false);
    });

    it('falls back to the saved picture when a side upload the server accepted is then refused', async () => {
        const builder = loadBuilder({
            uploadResult: { response: { ok: true, status: 202 }, payload: { data: { media_uuid: 'uuid-NEW', preview_url: '', original_name: 'new.webp', state: 'processing' } } },
            watchResult: { state: 'blocked', previewUrl: '', message: 'Rasm qabul qilinmadi.' },
        });
        builder.init();
        const pair = builder.pairs[0];
        builder.setSideType(pair, 'left', 'image');
        pair.left_temp_image_id = 'uuid-A';
        pair.left_imagePreviewUrl = '/uz/temp/A.webp';
        pair.left_imageServerPreviewUrl = '/uz/temp/A.webp';
        pair.left_existingImagePreviewUrl = '/uz/images/saved';
        pair.left_imageName = 'a.webp';

        await builder.uploadSideImage(pair, 'left', { target: { files: [{ name: 'pic.png', size: 100 }], value: 'pic.png' } });

        // The server purged the replaced row once it stored the new one, so the slot shows what the
        // save will keep rather than a url nothing serves.
        assert.equal(pair.left_temp_image_id, '');
        assert.equal(pair.left_imagePreviewUrl, '/uz/images/saved');
        assert.equal(pair.left_remove_image, false);
    });

    it('keeps the server preview of an uploaded side in the draft instead of the page-bound blob url', async () => {
        const builder = loadBuilder({
            uploadResult: {
                response: { ok: true, status: 200 },
                payload: { data: { media_uuid: '6c30e7c4-4a7b-4a39-8c25-573e423424b6', original_name: 'pic.png', preview_url: '/uz/games/questions/image?token=abc' } },
            },
        });
        builder.init();
        const pair = builder.pairs[0];
        builder.setSideType(pair, 'left', 'image');

        await builder.uploadSideImage(pair, 'left', { target: { files: [{ name: 'pic.png', size: 100 }], value: 'pic.png' } });

        assert.match(pair.left_imagePreviewUrl, /^blob:/);
        assert.equal(builder.buildDraftPayload().pairs[0].left_imagePreviewUrl, '/uz/games/questions/image?token=abc');
        assert.equal(builder.buildDraftPayload().pairs[0].left_temp_image_id, '6c30e7c4-4a7b-4a39-8c25-573e423424b6');
    });

    it('writes no draft once the form submit has started, neither from the pending timer nor from hiding the page', async () => {
        const storage = createStorage();
        let localWrites = 0;
        const countingStorage = { ...storage, setItem: (key, value) => { localWrites += 1; storage.setItem(key, value); } };
        const builder = loadBuilder({ storage: countingStorage, draftSyncUrl: 'https://edugames.test/uz/games/drafts' });
        builder.init();
        builder.form.title = 'Hayvonlar';
        builder.persistDraft();
        builder.collectErrors = () => [];

        builder.prepareForSubmit({ preventDefault() {}, target: null });
        assert.equal(builder.isSaving(), true);
        const localWritesAtSubmit = localWrites;
        builder.runTimers();
        builder.hidePage();
        builder.runTimers();
        await Promise.resolve();

        assert.deepEqual(builder.draftWrites, []);
        assert.equal(localWrites, localWritesAtSubmit);
        assert.match(storage.getItem('edugames:builder:match_pairs:draft'), /Hayvonlar/);
    });

    // A reload here lands on the `beforeunload` unsaved-changes guard this builder
    // registers, so a recycled session has to be recovered by refreshing the token.
    it('asks the autosave for a token refresh rather than a page reload', async () => {
        const builder = loadBuilder({ draftSyncUrl: 'https://edugames.test/uz/games/drafts' });
        builder.init();
        builder.form.title = 'Hayvonlar';
        builder.persistDraft();
        builder.hidePage();
        await Promise.resolve();

        assert.equal(builder.draftWrites.length, 1);
        assert.equal(builder.draftWrites[0].config.onCsrfMismatch, 'refresh');
    });

    it('keeps writing the server draft when client validation blocks the submit', async () => {
        const builder = loadBuilder({ draftSyncUrl: 'https://edugames.test/uz/games/drafts' });
        builder.init();
        builder.form.title = 'Hayvonlar';
        builder.persistDraft();
        let prevented = false;

        builder.prepareForSubmit({ preventDefault() { prevented = true; } });
        builder.hidePage();
        await Promise.resolve();

        assert.equal(prevented, true);
        assert.equal(builder.draftWrites.length, 1);
        assert.equal(builder.draftWrites[0].keepalive, true);
    });
});

const settle = () => new Promise((resolve) => setImmediate(resolve));

const deferred = () => {
    let resolve;
    let reject;
    const promise = new Promise((res, rej) => { resolve = res; reject = rej; });

    return { promise, resolve, reject };
};

const submitEvent = () => {
    const form = { submits: 0 };

    return { form, prevented: 0, target: form, preventDefault() { this.prevented += 1; } };
};

describe('match pairs builder submit while a server draft write is in flight', () => {
    async function builderWithDraftWrite(draftResponse) {
        const builder = loadBuilder({ draftSyncUrl: 'https://edugames.test/uz/games/drafts', draftResponse });
        builder.init();
        builder.form.title = 'Hayvonlar';
        builder.persistDraft();
        builder.runTimers();
        await settle();
        assert.equal(builder.draftWrites.length, 1);
        builder.collectErrors = () => [];

        return builder;
    }

    it('holds the native submit until the in-flight draft write answers, then submits once', async () => {
        const write = deferred();
        const builder = await builderWithDraftWrite(() => write.promise);
        const event = submitEvent();

        assert.equal(builder.canSubmit(), true);
        builder.prepareForSubmit(event);
        assert.equal(event.prevented, 1);
        assert.equal(builder.canSubmit(), false);
        const again = submitEvent();
        builder.prepareForSubmit(again);
        assert.equal(again.prevented, 1);
        builder.hidePage();
        await settle();
        assert.equal(event.form.submits, 0);

        write.resolve({ response: { ok: true, status: 200 }, payload: {} });
        await settle();

        assert.equal(event.form.submits, 1);
        assert.equal(again.form.submits, 0);
        assert.equal(builder.canSubmit(), false);
        const late = submitEvent();
        builder.prepareForSubmit(late);
        assert.equal(late.prevented, 1);
        await settle();
        assert.equal(late.form.submits, 0);
        assert.equal(builder.draftWrites.length, 1);
    });

    it('shows the save as busy while it is held behind the draft write', async () => {
        const write = deferred();
        const builder = await builderWithDraftWrite(() => write.promise);

        assert.equal(builder.isSaving(), false);
        builder.prepareForSubmit(submitEvent());

        assert.equal(builder.submitHeldForServerDraft, true);
        assert.equal(builder.isSaving(), true);
        assert.equal(builder.canSubmit(), false);
    });

    it('clears a held save when the page comes back from the back-forward cache', async () => {
        const write = deferred();
        const builder = await builderWithDraftWrite(() => write.promise);
        builder.prepareForSubmit(submitEvent());
        assert.equal(builder.isSaving(), true);

        builder.restoreFromBackForwardCache();

        assert.equal(builder.isSaving(), false);
        assert.equal(builder.canSubmit(), true);
    });

    it('does not show a save that client validation blocks as busy', async () => {
        const write = deferred();
        const builder = await builderWithDraftWrite(() => write.promise);
        builder.collectErrors = () => [{ key: 'title', message: 'title required', order: [0] }];

        builder.prepareForSubmit(submitEvent());

        assert.equal(builder.isSaving(), false);
    });

    it('submits once the in-flight draft write fails', async () => {
        const write = deferred();
        const builder = await builderWithDraftWrite(() => write.promise);
        const event = submitEvent();

        builder.prepareForSubmit(event);
        await settle();
        assert.equal(event.form.submits, 0);
        write.reject(new TypeError('Failed to fetch'));
        await settle();

        assert.equal(event.form.submits, 1);
    });

    it('submits after a bounded wait when the in-flight draft write never answers', async () => {
        const builder = await builderWithDraftWrite(() => new Promise(() => {}));
        const event = submitEvent();
        const delaysBefore = builder.timerDelays.length;

        builder.prepareForSubmit(event);
        await settle();
        assert.equal(event.form.submits, 0);
        builder.runTimers();
        await settle();

        assert.equal(event.form.submits, 1);
        assert.deepEqual(builder.timerDelays.slice(delaysBefore), [3000]);
        assert.equal(builder.draftWrites.length, 1);
    });

    it('does not hold a submit that client validation blocks, and keeps drafting', async () => {
        const write = deferred();
        const builder = await builderWithDraftWrite(() => write.promise);
        builder.collectErrors = () => [{ key: 'title', message: 'title required', order: [0] }];
        const event = submitEvent();

        builder.prepareForSubmit(event);
        assert.equal(event.prevented, 1);
        assert.equal(builder.submitHeldForServerDraft, false);
        write.resolve({ response: { ok: true, status: 200 }, payload: {} });
        await settle();
        assert.equal(event.form.submits, 0);
        builder.form.title = 'Boshqa nom';
        builder.hidePage();
        await settle();

        assert.equal(builder.draftWrites.length, 2);
    });

    it('posts through the native submit without a hold when no draft write is in flight', async () => {
        const builder = await builderWithDraftWrite(async () => ({ response: { ok: true, status: 200 }, payload: {} }));
        const event = submitEvent();

        builder.prepareForSubmit(event);
        await settle();

        assert.equal(event.prevented, 1);
        assert.equal(builder.submitHeldForServerDraft, false);
        assert.equal(event.form.submits, 1);
    });

    it('re-checks after the hold and reveals instead of posting when a pair became invalid during the wait', async () => {
        const write = deferred();
        const builder = await builderWithDraftWrite(() => write.promise);
        let blocked = false;
        builder.collectErrors = () => (blocked ? [{ key: 'pairs', message: 'pairs required', order: [10] }] : []);
        const event = submitEvent();

        builder.prepareForSubmit(event);
        blocked = true;
        write.resolve({ response: { ok: true, status: 200 }, payload: {} });
        await settle();

        assert.equal(event.form.submits, 0);
        assert.equal(builder.isSaving(), false);
        assert.equal(builder.revealedKey, 'pairs');
    });
});

describe('match pairs builder restore above the plan ceiling', () => {
    const pairs = (count) => Array.from({ length: count }, (_, index) => ({ id: `p-${index}`, left_type: 'text', left_text: `L${index}`, right_type: 'text', right_text: `R${index}` }));

    it('keeps every restored pair and reports the ceiling at the pairs header', () => {
        const storage = createStorage({ 'edugames:builder:match_pairs:draft': draftWith(pairs(13)) });
        const builder = loadBuilder({ storage });
        builder.labels.limitReached = 'limit reached';
        builder.init();

        assert.equal(builder.pairs.length, 13);
        assert.deepEqual(JSON.parse(JSON.stringify(builder.collectErrors().map((entry) => [entry.key, entry.message]))), [['pairs', 'limit reached']]);
    });

    it('keeps every pair from old input after a redirect back', () => {
        const builder = loadBuilder();
        builder.$refs = {};
        builder.applyInitial({ game_key: 'match_pairs', pairs: pairs(13) });
        builder.ensureMinimumPairs();

        assert.equal(builder.pairs.length, 13);
    });
});

describe('match pairs builder server draft refused as superseded', () => {
    const refused = async () => ({ response: { ok: false, status: 409 }, payload: { message: 'server text' } });

    it('stops writing the server draft after a 409, tells the teacher once, and keeps the local draft', async () => {
        const builder = loadBuilder({ draftSyncUrl: 'https://edugames.test/uz/games/drafts', draftResponse: refused });
        builder.init();
        builder.form.title = 'Hayvonlar';
        builder.persistDraft();
        builder.runTimers();
        builder.hidePage();
        await settle();
        const writesAfterRefusal = builder.draftWrites.length;

        builder.form.title = 'Boshqa nom';
        builder.persistDraft();
        builder.runTimers();
        builder.hidePage();
        await settle();

        assert.equal(writesAfterRefusal, 2);
        assert.equal(builder.draftWrites.length, writesAfterRefusal);
        assert.deepEqual(JSON.parse(JSON.stringify(builder.toasts.map((event) => [event.type, event.detail]))), [['toast', { type: 'warning', message: 'draft superseded' }]]);
        assert.match(builder.storage.getItem('edugames:builder:match_pairs:draft'), /Boshqa nom/);
    });

    it('keeps writing the server draft after a refusal that is not a 409', async () => {
        const builder = loadBuilder({ draftSyncUrl: 'https://edugames.test/uz/games/drafts', draftResponse: async () => ({ response: { ok: false, status: 500 }, payload: {} }) });
        builder.init();
        builder.form.title = 'Hayvonlar';
        builder.persistDraft();
        builder.runTimers();
        await settle();
        builder.form.title = 'Boshqa nom';
        builder.persistDraft();
        builder.runTimers();
        await settle();

        assert.equal(builder.draftWrites.length, 2);
        assert.deepEqual(builder.toasts, []);
    });
});

describe('match pairs builder error list', () => {
    const fullLabels = {
        titleRequired: 'title required', titleMin: 'title short', titleMax: 'title long', descriptionMax: 'description long',
        languageRequired: 'language required', gradeRequired: 'grade required', subjectRequired: 'subject required', subjectGrade: 'subject grade',
        leftTextRequired: 'left text required', rightTextRequired: 'right text required', leftImageRequired: 'left image required', rightImageRequired: 'right image required',
        pairTextMax: 'text long', pairRequired: 'pairs required', limitReached: 'limit reached', imageUploading: 'uploading',
    };
    const validInitial = (overrides = {}) => ({
        game_key: 'match_pairs', visibility: 'private', title: 'Hayvonlar', language: 'uz', grade_ids: ['9'], subject_id: '7',
        pairs: [{ id: 'p-1', left_type: 'text', left_text: 'Mushuk', right_type: 'text', right_text: 'Cat' }],
        ...overrides,
    });
    const build = (initial, serverErrors = {}) => {
        const storage = createStorage();
        const builder = loadBuilder({ storage });
        builder.labels = { ...builder.labels, ...fullLabels };
        builder.subjects = builder.normalizeSubjects([{ id: 7, name: 'Biologiya', grade_ids: [9] }]);
        builder.applyInitial(initial);
        builder.$root = { querySelector: () => null, querySelectorAll: () => [] };

        return { builder, serverErrors };
    };
    const keysOf = (builder) => JSON.parse(JSON.stringify(builder.collectErrors().map((entry) => entry.key)));

    it('lists metadata in page order: title, description, grade, language, subject', () => {
        const { builder } = build(validInitial({ title: '', description: 'd'.repeat(301), grade_ids: [], subject_id: '' }));
        builder.form.language = '';

        assert.deepEqual(keysOf(builder).slice(0, 5), ['title', 'description', 'grade', 'language', 'subject']);
    });

    it('reports restored values above the server length limits', () => {
        const { builder } = build(validInitial({
            title: 't'.repeat(151),
            pairs: [{ id: 'p-1', left_type: 'text', left_text: 'x'.repeat(1001), right_type: 'text', right_text: 'Cat' }],
        }));

        assert.deepEqual(JSON.parse(JSON.stringify(builder.collectErrors().map((entry) => [entry.key, entry.message]))), [['title', 'title long'], ['pair.p-1.left_text', 'text long']]);
    });

    it('stops the save while the cover or a pair image is still uploading', () => {
        const { builder } = build(validInitial());
        builder.coverUploading = true;
        builder.pairs[0].right_type = 'image';
        builder.pairs[0].right_imageUploading = true;
        builder.pairs[0].right_temp_image_id = 'temp-1';

        assert.deepEqual(keysOf(builder), ['cover', 'pair.p-1.right_image']);
    });

    it('maps server errors to fields and drops them once the field changes', () => {
        const { builder } = build(validInitial());
        const tools = builder.errorTools();
        const { entries, unmapped } = tools.serverErrorEntries(
            { 'questions.0.left_text': ['server left text'], subject_id: ['server subject'], game_key: ['unmapped'] },
            (key) => builder.serverErrorTarget(key),
        );
        builder.serverErrors = entries;

        assert.equal(unmapped, 1);
        assert.deepEqual(JSON.parse(JSON.stringify(builder.collectErrors().map((entry) => [entry.key, entry.message]))), [['subject', 'server subject'], ['pair.p-1.left_text', 'server left text']]);

        builder.pairs[0].left_text = 'Mushukcha';

        assert.deepEqual(keysOf(builder), ['subject']);
    });
});

describe('match pairs builder after a redirect back with server errors', () => {
    it('reveals the first mapped server error on init with one toast and keeps the summary open', () => {
        const builder = loadBuilder({ serverErrors: { title: ['bad title'], game_key: ['unmapped'] } });
        builder.$root = { querySelector: () => null, querySelectorAll: () => [] };

        builder.init();

        assert.equal(builder.submissionAttempted, true);
        assert.equal(builder.revealedKey, 'title');
        assert.deepEqual(JSON.parse(JSON.stringify(builder.toasts.map((event) => event.detail.message))), ['bad title']);
        assert.equal('serverSummaryCollapsed' in builder, false);
    });

    it('stops the save while the left side image is still uploading', () => {
        const builder = loadBuilder();
        builder.labels.imageUploading = 'uploading';
        builder.init();
        builder.form.title = 'Hayvonlar';
        builder.pairs[0].left_type = 'image';
        builder.pairs[0].left_temp_image_id = 'temp-1';
        builder.pairs[0].left_imageUploading = true;

        assert.ok(builder.collectErrors().some((entry) => entry.key === `pair.${builder.pairs[0].id}.left_image` && entry.message === 'uploading'));
    });
});

describe('match pairs builder warning', () => {
    it('sends the revealed message through the shared builder warning', () => {
        const builder = loadBuilder();
        builder.labels.subjectRequired = 'subject required';
        builder.init();
        const seen = [];
        const original = builder.errorTools;
        builder.errorTools = () => ({ ...original.call(builder), notifyBuilderError: (message) => seen.push(message) });
        builder.form.title = 'Hayvonlar';
        builder.form.grade_ids = ['9'];
        builder.form.subject_id = '';
        builder.labels.titleRequired = 'title required';
        builder.pairs[0].left_text = 'A';
        builder.pairs[0].right_text = 'B';

        builder.prepareForSubmit({ preventDefault() {}, target: null });

        assert.deepEqual(seen, ['subject required']);
    });
});
