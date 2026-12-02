import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';
import * as errorReveal from '../../resources/js/lib/builder-error-reveal.js';

const appSource = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const builderSource = appSource.slice(
    appSource.indexOf('const normalizeBuilderType = (type) =>'),
    appSource.indexOf('\nwindow.onlineQuizSubjectForm = '),
);

const DRAFT_URL = 'https://edugames.test/uz/games/drafts';

function loadBuilder({
    draftResponse = async () => ({ response: { ok: true, status: 200 }, payload: {} }),
    initial = { game_key: 'tug_of_war', visibility: 'private', questions: [] },
} = {}) {
    const listeners = { document: {}, window: {} };
    const timers = new Map();
    const timerDelays = [];
    let timerId = 0;
    const draftWrites = [];
    const toasts = [];
    const listen = (bucket) => (type, handler) => {
        (bucket[type] ||= []).push(handler);
    };
    const window = {
        crypto: globalThis.crypto,
        location: { origin: 'https://edugames.test' },
        setTimeout: (callback, delay) => {
            timerId += 1;
            timers.set(timerId, callback);
            timerDelays.push(delay);

            return timerId;
        },
        clearTimeout: (id) => timers.delete(id),
        addEventListener: listen(listeners.window),
        dispatchEvent: (event) => toasts.push(event),
        HTMLFormElement: { prototype: { submit() { this.submits += 1; } } },
    };
    const document = {
        documentElement: { lang: 'uz' },
        visibilityState: 'visible',
        addEventListener: listen(listeners.document),
        querySelector: () => null,
    };
    const storage = new Map();
    const context = {
        window,
        document,
        localStorage: {
            getItem: (key) => (storage.has(key) ? storage.get(key) : null),
            setItem: (key, value) => storage.set(key, String(value)),
            removeItem: (key) => storage.delete(key),
        },
        URL,
        CustomEvent: class { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } },
        FormData: class { append() {} },
        readMigrated: () => null,
        ...errorReveal,
        revokeObjectUrl: () => {},
        replaceObjectUrl: () => {},
        resolveCachedImagePreviewUrl: async (url) => url,
        mediaReference: (uuid, legacy = '') => String(uuid ?? '').trim() || String(legacy ?? '').trim(),
        mediaFieldName: (base) => `${base}_uuid`,
        requestJsonWithSessionRecovery: async (url, options = {}, config = {}) => {
            if (options.method === 'PUT') {
                draftWrites.push({ url, keepalive: options.keepalive === true, config });

                return draftResponse();
            }

            return { response: { ok: true, status: 200 }, payload: {} };
        },
    };

    vm.runInNewContext(builderSource, context);

    const builder = context.window.gameContentBuilder({
        min: 1,
        max: 10,
        draftKey: 'edugames:builder:tug_of_war:draft',
        draftSyncUrl: DRAFT_URL,
        initial,
        labels: { titleRequired: 'title required', titleMin: 'title too short', draftSuperseded: 'draft superseded' },
    });
    builder.$nextTick = (callback) => callback?.();
    builder.$refs = {};
    builder.$root = { querySelector: () => null, querySelectorAll: () => [] };
    builder.init();

    const fire = (target, type) => (listeners[target][type] || []).forEach((handler) => handler({ preventDefault() {}, returnValue: '' }));

    return {
        window: context.window,
        restoreFromBackForwardCache() {
            (listeners.window.pageshow || []).forEach((handler) => handler({ persisted: true }));
        },
        builder,
        draftWrites,
        timerDelays,
        toasts,
        storage,
        hidePage() {
            document.visibilityState = 'hidden';
            fire('document', 'visibilitychange');
            fire('window', 'pagehide');
            fire('window', 'beforeunload');
        },
        runTimers() {
            const pending = [...timers.values()];
            timers.clear();
            pending.forEach((callback) => callback());
        },
    };
}

describe('content set builder server draft after submit', () => {
    it('sends no draft write once the form submit has started, neither from a pending timer nor from hiding the page', async () => {
        const harness = loadBuilder();
        const { builder } = harness;
        builder.form.title = 'Yangi to\'plam';
        builder.persistDraft();
        builder.collectErrors = () => [];

        assert.equal(builder.prepareForSubmit(submitEvent()), false);
        assert.equal(builder.isSaving(), true);
        harness.runTimers();
        harness.hidePage();
        harness.runTimers();
        await Promise.resolve();

        assert.deepEqual(harness.draftWrites, []);
    });

    // A reload here raises the unsaved-changes prompt the builder registers, so a
    // recycled session has to be recovered by refreshing the token in place.
    it('asks the autosave for a token refresh rather than a page reload', async () => {
        const harness = loadBuilder();
        harness.builder.form.title = 'Yangi to\'plam';
        harness.builder.persistDraft();
        harness.runTimers();
        await settle();

        assert.equal(harness.draftWrites.length, 1);
        assert.equal(harness.draftWrites[0].config.onCsrfMismatch, 'refresh');
    });

    it('keeps writing the server draft when client validation blocks the submit', async () => {
        const harness = loadBuilder();
        const { builder } = harness;
        builder.form.title = 'ab';
        builder.persistDraft();
        let prevented = false;

        assert.equal(builder.prepareForSubmit({ preventDefault() { prevented = true; } }), false);
        assert.equal(prevented, true);
        harness.hidePage();
        await Promise.resolve();

        assert.equal(harness.draftWrites.length, 1);
        assert.equal(harness.draftWrites[0].keepalive, true);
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

describe('content set builder submit while a server draft write is in flight', () => {
    async function startDraftWrite(harness) {
        harness.builder.form.title = 'Yangi to\'plam';
        harness.builder.persistDraft();
        harness.runTimers();
        await settle();
        assert.equal(harness.draftWrites.length, 1);
        harness.builder.collectErrors = () => [];
        harness.builder.validateRequiredMetadata = () => '';
        harness.builder.effectiveQuestions = () => [{}];
        harness.builder.questionIsValid = () => true;
        assert.equal(harness.builder.canSubmit(), true);
    }

    it('holds the native submit until the in-flight draft write answers, then submits once', async () => {
        const write = deferred();
        const harness = loadBuilder({ draftResponse: () => write.promise });
        const { builder } = harness;
        await startDraftWrite(harness);
        const event = submitEvent();

        assert.equal(builder.prepareForSubmit(event), false);
        assert.equal(event.prevented, 1);
        assert.equal(builder.canSubmit(), false);
        const again = submitEvent();
        assert.equal(builder.prepareForSubmit(again), false);
        assert.equal(again.prevented, 1);
        harness.hidePage();
        await settle();
        assert.equal(event.form.submits, 0);

        write.resolve({ response: { ok: true, status: 200 }, payload: {} });
        await settle();

        assert.equal(event.form.submits, 1);
        assert.equal(again.form.submits, 0);
        assert.equal(builder.canSubmit(), false);
        const late = submitEvent();
        assert.equal(builder.prepareForSubmit(late), false);
        assert.equal(late.prevented, 1);
        await settle();
        assert.equal(late.form.submits, 0);
        assert.equal(harness.draftWrites.length, 1);
    });

    it('shows the save as busy and keeps it disabled while it is held behind the draft write', async () => {
        const write = deferred();
        const harness = loadBuilder({ draftResponse: () => write.promise });
        const { builder } = harness;
        await startDraftWrite(harness);

        assert.equal(builder.isSaving(), false);
        builder.prepareForSubmit(submitEvent());

        assert.equal(builder.submitHeldForServerDraft, true);
        assert.equal(builder.isSaving(), true);
        assert.equal(builder.canSubmit(), false);
    });

    it('disables the save and refuses a second submit once an unheld save has gone out', async () => {
        const { builder } = loadBuilder();
        builder.form.title = 'Yangi to\'plam';
        builder.collectErrors = () => [];

        const first = submitEvent();
        assert.equal(builder.prepareForSubmit(first), false);
        assert.equal(first.prevented, 1);
        assert.equal(builder.isSaving(), true);

        const second = submitEvent();
        assert.equal(builder.prepareForSubmit(second), false);
        assert.equal(second.prevented, 1);
        await settle();
        assert.equal(first.form.submits, 1);
        assert.equal(second.form.submits, 0);
    });

    it('clears a held save when the page comes back from the back-forward cache', async () => {
        const write = deferred();
        const harness = loadBuilder({ draftResponse: () => write.promise });
        await startDraftWrite(harness);
        harness.builder.prepareForSubmit(submitEvent());
        assert.equal(harness.builder.isSaving(), true);

        harness.restoreFromBackForwardCache();

        assert.equal(harness.builder.isSaving(), false);
        assert.equal(harness.builder.canSubmit(), true);
    });

    it('does not show a save that client validation blocks as busy', async () => {
        const write = deferred();
        const harness = loadBuilder({ draftResponse: () => write.promise });
        await startDraftWrite(harness);
        harness.builder.collectErrors = () => [{ key: 'title', message: 'title required', order: [0] }];

        harness.builder.prepareForSubmit(submitEvent());

        assert.equal(harness.builder.isSaving(), false);
        assert.equal(harness.builder.canSubmit(), true);
    });

    it('submits once the in-flight draft write fails', async () => {
        const write = deferred();
        const harness = loadBuilder({ draftResponse: () => write.promise });
        await startDraftWrite(harness);
        const event = submitEvent();

        harness.builder.prepareForSubmit(event);
        await settle();
        assert.equal(event.form.submits, 0);
        write.reject(new TypeError('Failed to fetch'));
        await settle();

        assert.equal(event.form.submits, 1);
    });

    it('submits after a bounded wait when the in-flight draft write never answers', async () => {
        const harness = loadBuilder({ draftResponse: () => new Promise(() => {}) });
        await startDraftWrite(harness);
        const event = submitEvent();
        const delaysBefore = harness.timerDelays.length;

        harness.builder.prepareForSubmit(event);
        await settle();
        assert.equal(event.form.submits, 0);
        harness.runTimers();
        await settle();

        assert.equal(event.form.submits, 1);
        assert.deepEqual(harness.timerDelays.slice(delaysBefore), [3000]);
        assert.equal(harness.draftWrites.length, 1);
    });

    it('does not hold a submit that client validation blocks, and keeps drafting', async () => {
        const write = deferred();
        const harness = loadBuilder({ draftResponse: () => write.promise });
        await startDraftWrite(harness);
        harness.builder.collectErrors = () => [{ key: 'title', message: 'title required', order: [0] }];
        const event = submitEvent();

        assert.equal(harness.builder.prepareForSubmit(event), false);
        assert.equal(event.prevented, 1);
        assert.equal(harness.builder.submitHeldForServerDraft, false);
        write.resolve({ response: { ok: true, status: 200 }, payload: {} });
        await settle();
        assert.equal(event.form.submits, 0);
        harness.builder.form.title = 'Boshqa nom';
        harness.hidePage();
        await settle();

        assert.equal(harness.draftWrites.length, 2);
    });

    it('posts through the native submit without a hold when no draft write is in flight', async () => {
        const harness = loadBuilder();
        await startDraftWrite(harness);
        const event = submitEvent();

        assert.equal(harness.builder.prepareForSubmit(event), false);
        assert.equal(event.prevented, 1);
        assert.equal(harness.builder.submitHeldForServerDraft, false);
        await settle();
        assert.equal(event.form.submits, 1);
    });

    it('re-checks after the hold and reveals instead of posting when a field became invalid during the wait', async () => {
        const write = deferred();
        const harness = loadBuilder({ draftResponse: () => write.promise });
        await startDraftWrite(harness);
        let blocked = false;
        harness.builder.collectErrors = () => (blocked ? [{ key: 'title', message: 'title required', order: [0] }] : []);
        const event = submitEvent();

        harness.builder.prepareForSubmit(event);
        assert.equal(harness.builder.isSaving(), true);
        blocked = true;
        write.resolve({ response: { ok: true, status: 200 }, payload: {} });
        await settle();

        assert.equal(event.form.submits, 0);
        assert.equal(harness.builder.isSaving(), false);
        assert.equal(harness.builder.revealedKey, 'title');
        assert.equal(harness.toasts.at(-1).detail.message, 'title required');
    });

    it('removes empty cards and waits for a render before the native submit after a hold', async () => {
        const write = deferred();
        const harness = loadBuilder({
            draftResponse: () => write.promise,
            initial: {
                game_key: 'tug_of_war',
                visibility: 'private',
                questions: [{ type: 'test', prompt: 'Savol', correct_option: 0, options: [{ text: 'A' }, { text: 'B' }] }, { type: 'yes_no', prompt: '' }],
            },
        });
        const { builder } = harness;
        await startDraftWrite(harness);
        const order = [];
        builder.$nextTick = (callback) => { order.push(`tick:${builder.questions.length}`); callback?.(); };
        const event = submitEvent();
        event.form = { get submits() { return this.count || 0; } };
        event.target = event.form;
        harness.builder.collectErrors = () => [];
        const realSubmit = harness.window.HTMLFormElement.prototype.submit;
        harness.window.HTMLFormElement.prototype.submit = function () { order.push(`submit:${builder.questions.length}`); this.count = (this.count || 0) + 1; };

        builder.prepareForSubmit(event);
        assert.equal(builder.questions.length, 2);
        write.resolve({ response: { ok: true, status: 200 }, payload: {} });
        await settle();
        harness.window.HTMLFormElement.prototype.submit = realSubmit;

        assert.deepEqual(order, ['tick:1', 'submit:1']);
        assert.equal(event.form.submits, 1);
    });
});

describe('content set builder server draft refused as superseded', () => {
    const refused = async () => ({ response: { ok: false, status: 409 }, payload: { message: 'server text' } });

    it('stops writing the server draft after a 409, tells the teacher once, and keeps the local draft', async () => {
        const harness = loadBuilder({ draftResponse: refused });
        const { builder } = harness;
        builder.form.title = 'Yangi to\'plam';
        builder.persistDraft();
        harness.runTimers();
        harness.hidePage();
        await settle();
        const writesAfterRefusal = harness.draftWrites.length;

        builder.form.title = 'Boshqa nom';
        builder.persistDraft();
        harness.runTimers();
        harness.hidePage();
        await settle();

        assert.equal(writesAfterRefusal, 2);
        assert.equal(harness.draftWrites.length, writesAfterRefusal);
        assert.deepEqual(JSON.parse(JSON.stringify(harness.toasts.map((event) => [event.type, event.detail]))), [['toast', { type: 'warning', message: 'draft superseded' }]]);
        assert.match(harness.storage.get('edugames:builder:tug_of_war:draft'), /Boshqa nom/);
    });

    it('keeps writing the server draft after a refusal that is not a 409', async () => {
        const harness = loadBuilder({ draftResponse: async () => ({ response: { ok: false, status: 500 }, payload: {} }) });
        const { builder } = harness;
        builder.form.title = 'Yangi to\'plam';
        builder.persistDraft();
        harness.runTimers();
        await settle();
        builder.form.title = 'Boshqa nom';
        builder.persistDraft();
        harness.runTimers();
        await settle();

        assert.equal(harness.draftWrites.length, 2);
        assert.deepEqual(harness.toasts, []);
    });
});

describe('content set builder legacy test item in a true/false set', () => {
    it('converts it to a true/false item that keeps the four option slots the builder template binds', () => {
        const { builder } = loadBuilder({
            initial: {
                game_key: 'true_false',
                visibility: 'private',
                questions: [
                    { type: 'test', prompt: 'Legacy', correct_option: 0, options: [{ text: 'A' }, { text: 'B' }, { text: 'C' }, { text: 'D' }] },
                    { type: 'yes_no', prompt: 'Statement', correct_bool: true },
                ],
            },
        });
        const [legacy] = builder.legacyTestQuestions();

        builder.convertLegacyTestQuestion(legacy);

        assert.equal(builder.legacyTestQuestions().length, 0);
        assert.equal(legacy.type, 'yes_no');
        assert.equal(legacy.correct_bool, null);
        assert.equal(legacy.correct_option, null);
        assert.deepEqual([0, 1, 2, 3].map((index) => legacy.options[index].text), ['', '', '', '']);
    });
});

describe('content set builder correct answer picks reach the draft', () => {
    const storedQuestion = (harness, prompt) => JSON.parse(harness.storage.get('edugames:builder:tug_of_war:draft'))
        .questions.find((question) => question.prompt === prompt);

    it('saves a true/false answer to the local and server draft', async () => {
        const harness = loadBuilder({
            initial: { game_key: 'true_false', visibility: 'private', questions: [{ type: 'yes_no', prompt: 'Statement' }] },
        });
        const [question] = harness.builder.questions;

        harness.builder.setCorrectBool(question, true);

        assert.equal(storedQuestion(harness, 'Statement').correct_bool, true);
        harness.runTimers();
        await settle();
        assert.equal(harness.draftWrites.length, 1);
    });

    it('saves a test answer to the local and server draft', async () => {
        const harness = loadBuilder({
            initial: { game_key: 'tug_of_war', visibility: 'private', questions: [{ type: 'test', prompt: 'Question', options: [{ text: 'A' }, { text: 'B' }] }] },
        });
        const [question] = harness.builder.questions;

        harness.builder.setCorrectOption(question, 1);

        assert.equal(storedQuestion(harness, 'Question').correct_option, 1);
        harness.runTimers();
        await settle();
        assert.equal(harness.draftWrites.length, 1);
    });

    it('writes no draft for an answer picked after the submit has started', async () => {
        const harness = loadBuilder({
            initial: { game_key: 'true_false', visibility: 'private', questions: [{ type: 'yes_no', prompt: 'Statement', correct_bool: false }] },
        });
        const { builder } = harness;
        builder.collectErrors = () => [];
        builder.persistDraft();
        harness.runTimers();
        await settle();
        const writesBefore = harness.draftWrites.length;
        const storedBefore = harness.storage.get('edugames:builder:tug_of_war:draft');

        builder.prepareForSubmit({ preventDefault() {}, target: null });
        assert.equal(builder.isSaving(), true);
        builder.setCorrectBool(builder.questions[0], true);
        harness.runTimers();
        harness.hidePage();
        await settle();

        assert.equal(harness.storage.get('edugames:builder:tug_of_war:draft'), storedBefore);
        assert.equal(harness.draftWrites.length, writesBefore);
    });

    it('writes no draft for a test answer picked after the submit has started', async () => {
        const harness = loadBuilder({
            initial: { game_key: 'tug_of_war', visibility: 'private', questions: [{ type: 'test', prompt: 'Question', correct_option: 0, options: [{ text: 'A' }, { text: 'B' }] }] },
        });
        const { builder } = harness;
        builder.collectErrors = () => [];
        builder.persistDraft();
        harness.runTimers();
        await settle();
        const writesBefore = harness.draftWrites.length;
        const storedBefore = harness.storage.get('edugames:builder:tug_of_war:draft');

        builder.prepareForSubmit({ preventDefault() {}, target: null });
        assert.equal(builder.isSaving(), true);
        builder.setCorrectOption(builder.questions[0], 1);
        harness.runTimers();
        harness.hidePage();
        await settle();

        assert.equal(builder.questions[0].correct_option, 1);
        assert.equal(harness.storage.get('edugames:builder:tug_of_war:draft'), storedBefore);
        assert.equal(harness.draftWrites.length, writesBefore);
    });
});
