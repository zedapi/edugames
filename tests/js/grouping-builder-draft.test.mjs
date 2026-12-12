import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';
import * as errorReveal from '../../resources/js/lib/builder-error-reveal.js';

const source = readFileSync(new URL('../../resources/js/grouping-builder.js', import.meta.url), 'utf8');

function loadFactory({ holdDraftWrites = false, draftStatus = 200 } = {}) {
    const storage = new Map();
    const heldDraftWrites = [];
    const nativeSubmits = [];
    const listeners = {};
    const timers = new Map();
    let timerId = 0;
    const draftWrites = [];
    const toasts = [];
    let localWrites = 0;
    const context = {
        window: {
            location: { origin: 'https://edugames.test' },
            setTimeout: (callback) => {
                timerId += 1;
                timers.set(timerId, callback);

                return timerId;
            },
            clearTimeout: (id) => timers.delete(id),
            addEventListener: (type, handler) => (listeners[type] ||= []).push(handler),
            dispatchEvent: (event) => toasts.push(event),
        },
        document: { documentElement: { lang: 'uz' }, visibilityState: 'visible', querySelector: () => null },
        localStorage: {
            getItem: (key) => (storage.has(key) ? storage.get(key) : null),
            setItem: (key, value) => {
                localWrites += 1;
                storage.set(key, String(value));
            },
            removeItem: (key) => storage.delete(key),
        },
        fetch: async (url, options = {}) => {
            if (options.method === 'PUT') {
                draftWrites.push({ url, keepalive: options.keepalive === true });
                if (holdDraftWrites) {
                    return new Promise((resolve, reject) => heldDraftWrites.push({
                        succeed: () => resolve({ ok: true, status: 200, json: async () => ({}) }),
                        fail: () => reject(new Error('offline')),
                    }));
                }

                return { ok: draftStatus < 400, status: draftStatus, json: async () => ({ message: 'server text' }) };
            }

            return { ok: true, status: 200, json: async () => ({}) };
        },
        URL,
        Date,
        JSON,
        CustomEvent: class { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } },
    };
    context.window.crypto = globalThis.crypto;
    context.window.builderErrorReveal = errorReveal;
    context.window.HTMLFormElement = { prototype: { submit() { nativeSubmits.push(this); } } };
    vm.runInNewContext(source, context);

    return {
        factory: context.window.groupingBuilder,
        storage,
        draftWrites,
        toasts,
        heldDraftWrites,
        nativeSubmits,
        localWrites: () => localWrites,
        restoreFromBackForwardCache() {
            (listeners.pageshow || []).forEach((handler) => handler({ persisted: true }));
        },
        hidePage() {
            context.document.visibilityState = 'hidden';
            ['visibilitychange', 'pagehide', 'beforeunload'].forEach((type) => (listeners[type] || []).forEach((handler) => handler({})));
        },
        runTimers() {
            const pending = [...timers.values()];
            timers.clear();
            pending.forEach((callback) => callback());
        },
    };
}

const DRAFT_KEY = 'edugames:builder:grouping:draft:edit:set-uuid';

const SAVED_ELEMENTS = [
    { id: 15, group_key: 'domestic', type: 'image', text: 'Caption', image_url: '/uz/images/el-uuid', existing_media_uuid: 'el-uuid', image_name: 'el.webp' },
    { id: 16, group_key: 'wild', type: 'text', text: 'Lion', image_url: '', existing_media_uuid: null, image_name: '' },
];

const editConfig = (elements = SAVED_ELEMENTS) => ({
    initial: {
        metadata: {
            title: 'Saved set',
            description: 'Saqlangan to\'plam uchun qisqacha izoh.',
            language: 'uz',
            grade_id: '1',
            subject_id: 'other',
            visibility: 'private',
            existing_cover_media_uuid: 'cover-uuid',
            cover_url: '/uz/games/set-uuid/cover-image',
            cover_name: 'cover.webp',
        },
        groups: [
            { id: 13, key: 'domestic', name: 'Domestic', color: 'emerald', background_url: '/uz/images/bg-uuid', existing_background_uuid: 'bg-uuid', background_name: 'bg.webp' },
            { id: 14, key: 'wild', name: 'Wild', color: 'amber', background_url: '', existing_background_uuid: null, background_name: '' },
        ],
        elements,
    },
    subjects: [{ id: 'other', name: 'Other', is_fallback: true }],
    limits: { min_groups: 2, max_groups: 8, min_elements: 2, max_elements: 100 },
    draftKey: DRAFT_KEY,
    allowDraftRestoreOnSeed: true,
});

const legacyDraft = ({ wildName = 'Wild', imageText = 'Caption', elements = null } = {}) => ({
    version: 1,
    updatedAt: Date.now(),
    metadata: { title: 'Saved set', description: 'Saqlangan to\'plam uchun qisqacha izoh.', language: 'uz', grade_id: '1', grade_ids: ['1'], subject_id: 'other', visibility: 'private' },
    groups: [
        { key: 'domestic', name: 'Domestic', color: 'emerald' },
        { key: 'wild', name: wildName, color: 'amber' },
    ],
    elements: elements ?? [
        { group_key: 'domestic', type: 'image', text: imageText },
        { group_key: 'wild', type: 'text', text: 'Lion' },
    ],
});

const savedImage = (id, groupKey, uuid) => ({ id, group_key: groupKey, type: 'image', text: 'Caption', image_url: `/uz/images/${uuid}`, existing_media_uuid: uuid, image_name: `${uuid}.webp` });

function boot(factory, elements = SAVED_ELEMENTS) {
    const builder = factory(editConfig(elements));
    builder.$nextTick = () => {};
    builder.$refs = {};
    builder.initServerDraft = async () => {};
    builder.init();

    return builder;
}

describe('grouping builder edit draft', () => {
    it('restores a saved set from its edit draft without dropping item ids or existing media', () => {
        const { factory, storage } = loadFactory();
        const first = boot(factory);
        first.groups[1].name = 'Wild animals';
        storage.set(DRAFT_KEY, JSON.stringify(first.buildDraftPayload()));

        const restored = boot(factory);

        assert.equal(restored.groups[1].name, 'Wild animals');
        assert.deepEqual(
            restored.groups.map((group) => [group.id, group.existingId, group.url, group.remove]),
            [['13', 'bg-uuid', '/uz/images/bg-uuid', false], ['14', '', '', false]],
        );
        assert.deepEqual(
            restored.elements.map((element) => [element.id, element.type, element.existingId, element.url, element.remove]),
            [['15', 'image', 'el-uuid', '/uz/images/el-uuid', false], ['16', 'text', '', '', false]],
        );
        assert.equal(restored.valid(), true);
    });

    it('keeps a removal made before the reload and never restores a temporary upload', () => {
        const { factory, storage } = loadFactory();
        const first = boot(factory);
        first.clearMedia(first.groups[0], 'group');
        first.elements[0].tempId = 'temp-uuid';
        first.elements[0].url = '/stub/temp.png';
        storage.set(DRAFT_KEY, JSON.stringify(first.buildDraftPayload()));

        const restored = boot(factory);

        assert.deepEqual(
            [restored.groups[0].existingId, restored.groups[0].url, restored.groups[0].remove],
            ['bg-uuid', '', true],
        );
        assert.deepEqual(
            [restored.elements[0].tempId, restored.elements[0].existingId, restored.elements[0].url],
            ['', 'el-uuid', '/uz/images/el-uuid'],
        );
    });

    it('names the saved cover file instead of reporting no cover', () => {
        const { factory } = loadFactory();
        const builder = boot(factory);

        assert.equal(builder.cover.nameOfFile, 'cover.webp');
    });

    it('restores ids and saved media for an edit draft written before drafts carried them', () => {
        const { factory, storage } = loadFactory();
        storage.set(DRAFT_KEY, JSON.stringify(legacyDraft({ wildName: 'Wild animals' })));

        const restored = boot(factory);

        assert.equal(restored.groups[1].name, 'Wild animals');
        assert.deepEqual(
            restored.groups.map((group) => [group.id, group.existingId, group.url]),
            [['13', 'bg-uuid', '/uz/images/bg-uuid'], ['14', '', '']],
        );
        assert.deepEqual(
            restored.elements.map((element) => [element.id, element.type, element.existingId, element.url]),
            [['15', 'image', 'el-uuid', '/uz/images/el-uuid'], ['16', 'text', '', '']],
        );
        assert.equal(restored.valid(), true);
    });

    it('discards an old edit draft whose image element cannot be matched to a saved one', () => {
        const { factory, storage } = loadFactory();
        storage.set(DRAFT_KEY, JSON.stringify(legacyDraft({ wildName: 'Wild animals', imageText: 'Renamed caption' })));

        const restored = boot(factory);

        assert.equal(storage.has(DRAFT_KEY), false);
        assert.equal(restored.groups[1].name, 'Wild');
        assert.deepEqual(
            restored.elements.map((element) => [element.id, element.text, element.existingId]),
            [['15', 'Caption', 'el-uuid'], ['16', 'Lion', '']],
        );
    });
});

describe('grouping builder pre-id edit draft matching', () => {
    const elementState = (builder) => builder.elements.map((element) => [element.id, element.groupKey, element.type, element.text, element.existingId]);

    function assertDiscarded(storage, restored, savedElements) {
        assert.equal(storage.has(DRAFT_KEY), false);
        assert.equal(restored.groups[1].name, 'Wild');
        assert.deepEqual(
            elementState(restored),
            savedElements.map((element) => [String(element.id), element.group_key, element.type, element.text, element.existing_media_uuid ?? '']),
        );
    }

    function storeDraft(storage, elements) {
        storage.set(DRAFT_KEY, JSON.stringify(legacyDraft({ wildName: 'Wild animals', elements })));
    }

    it('keeps the ids of text rows whose text is saved in more than one group', () => {
        const saved = [
            SAVED_ELEMENTS[0],
            { id: 47, group_key: 'domestic', type: 'text', text: 'Cat', image_url: '', existing_media_uuid: null, image_name: '' },
            { id: 52, group_key: 'wild', type: 'text', text: 'Cat', image_url: '', existing_media_uuid: null, image_name: '' },
        ];
        const { factory, storage } = loadFactory();
        storeDraft(storage, [
            { group_key: 'domestic', type: 'image', text: 'Caption' },
            { group_key: 'domestic', type: 'text', text: 'Cat' },
            { group_key: 'wild', type: 'text', text: 'Cat' },
        ]);

        const restored = boot(factory, saved);

        assert.equal(restored.groups[1].name, 'Wild animals');
        assert.deepEqual(
            restored.elements.map((element) => [element.id, element.groupKey, element.text]),
            [['15', 'domestic', 'Caption'], ['47', 'domestic', 'Cat'], ['52', 'wild', 'Cat']],
        );
    });

    it('discards a draft whose same-caption images were swapped between groups instead of reverting the swap', () => {
        const saved = [savedImage(15, 'domestic', 'cat-uuid'), savedImage(17, 'wild', 'lion-uuid'), SAVED_ELEMENTS[1]];
        const { factory, storage } = loadFactory();
        storeDraft(storage, [
            { group_key: 'wild', type: 'image', text: 'Caption' },
            { group_key: 'domestic', type: 'image', text: 'Caption' },
            { group_key: 'wild', type: 'text', text: 'Lion' },
        ]);

        assertDiscarded(storage, boot(factory, saved), saved);
    });

    it('discards a draft whose image moved into a group that has no saved image', () => {
        const { factory, storage } = loadFactory();
        storeDraft(storage, [
            { group_key: 'wild', type: 'image', text: 'Caption' },
            { group_key: 'wild', type: 'text', text: 'Lion' },
        ]);

        assertDiscarded(storage, boot(factory), SAVED_ELEMENTS);
    });

    it('discards a draft when two saved images in one group share a caption', () => {
        const saved = [savedImage(15, 'domestic', 'cat-uuid'), savedImage(17, 'domestic', 'dog-uuid'), SAVED_ELEMENTS[1]];
        const { factory, storage } = loadFactory();
        storeDraft(storage, [
            { group_key: 'domestic', type: 'image', text: 'Caption' },
            { group_key: 'domestic', type: 'image', text: 'Caption' },
            { group_key: 'wild', type: 'text', text: 'Lion' },
        ]);

        assertDiscarded(storage, boot(factory, saved), saved);
    });

    it('discards a draft whose two image rows compete for one saved image', () => {
        const { factory, storage } = loadFactory();
        storeDraft(storage, [
            { group_key: 'domestic', type: 'image', text: 'Caption' },
            { group_key: 'domestic', type: 'image', text: 'Caption' },
            { group_key: 'wild', type: 'text', text: 'Lion' },
        ]);

        assertDiscarded(storage, boot(factory), SAVED_ELEMENTS);
    });

    it('restores a text row that matches an image caption as a new text item without the image id or media', () => {
        const { factory, storage } = loadFactory();
        storeDraft(storage, [
            { group_key: 'domestic', type: 'text', text: 'Caption' },
            { group_key: 'wild', type: 'text', text: 'Lion' },
        ]);

        const restored = boot(factory);

        assert.equal(storage.has(DRAFT_KEY), true);
        assert.equal(restored.groups[1].name, 'Wild animals');
        assert.deepEqual(elementState(restored), [['', 'domestic', 'text', 'Caption', ''], ['16', 'wild', 'text', 'Lion', '']]);
    });
});

describe('grouping builder server draft after submit', () => {
    const submitEvent = (form) => ({ target: form, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } });
    const settle = async () => {
        for (let turn = 0; turn < 10; turn += 1) await Promise.resolve();
    };

    async function bootWithDraftSync(loaded) {
        const builder = loaded.factory({ ...editConfig(), draftSyncUrl: 'https://edugames.test/uz/games/drafts' });
        builder.$nextTick = (callback) => callback?.();
        builder.$refs = {};
        builder.init();
        await Promise.resolve();
        await Promise.resolve();
        builder.groups[1].name = 'Wild animals';
        builder.draftEffect();
        loaded.runTimers();

        return builder;
    }

    it('writes no draft once the form submit has started, neither from the pending timer nor from hiding the page', async () => {
        const loaded = loadFactory();
        const builder = await bootWithDraftSync(loaded);

        builder.prepareForSubmit();
        const localWritesAtSubmit = loaded.localWrites();
        loaded.runTimers();
        loaded.hidePage();
        loaded.runTimers();
        await Promise.resolve();

        assert.deepEqual(loaded.draftWrites, []);
        assert.equal(loaded.localWrites(), localWritesAtSubmit);
        assert.match(loaded.storage.get(DRAFT_KEY), /Wild animals/);
    });

    it('still writes the draft when the page is hidden before any submit', async () => {
        const loaded = loadFactory();
        await bootWithDraftSync(loaded);

        loaded.hidePage();
        await Promise.resolve();

        assert.equal(loaded.draftWrites.length > 0, true);
        assert.equal(loaded.draftWrites.every((write) => write.keepalive), true);
    });

    it('holds the save while a draft write is in flight and submits once when it settles', async () => {
        const loaded = loadFactory({ holdDraftWrites: true });
        const builder = await bootWithDraftSync(loaded);
        loaded.runTimers();
        assert.equal(loaded.heldDraftWrites.length, 1);

        const form = { id: 'grouping-form' };
        const first = submitEvent(form);
        builder.prepareForSubmit(first);
        const second = submitEvent(form);
        builder.prepareForSubmit(second);
        loaded.hidePage();
        await settle();

        assert.equal(first.defaultPrevented, true);
        assert.equal(second.defaultPrevented, true);
        assert.deepEqual(loaded.nativeSubmits, []);

        loaded.heldDraftWrites[0].succeed();
        await settle();

        assert.deepEqual(loaded.nativeSubmits, [form]);
        assert.equal(loaded.draftWrites.length, 1);
    });

    it('disables the save and shows it busy while it is held behind a draft write', async () => {
        const loaded = loadFactory({ holdDraftWrites: true });
        const builder = await bootWithDraftSync(loaded);
        loaded.runTimers();
        assert.equal(loaded.heldDraftWrites.length, 1);
        assert.equal(builder.valid(), true);
        assert.equal(builder.canSubmit(), true);
        assert.equal(builder.isSaving(), false);

        builder.prepareForSubmit(submitEvent({ id: 'grouping-form' }));

        assert.equal(builder.submitHeld, true);
        assert.equal(builder.valid(), true);
        assert.equal(builder.isSaving(), true);
        assert.equal(builder.canSubmit(), false);
    });

    it('clears a held save when the page comes back from the back-forward cache', async () => {
        const loaded = loadFactory({ holdDraftWrites: true });
        const builder = await bootWithDraftSync(loaded);
        loaded.runTimers();
        builder.prepareForSubmit(submitEvent({ id: 'grouping-form' }));
        assert.equal(builder.canSubmit(), false);

        loaded.restoreFromBackForwardCache();

        assert.equal(builder.isSaving(), false);
        assert.equal(builder.canSubmit(), true);
    });

    it('submits once when the in-flight draft write fails', async () => {
        const loaded = loadFactory({ holdDraftWrites: true });
        const builder = await bootWithDraftSync(loaded);
        loaded.runTimers();

        const form = { id: 'grouping-form' };
        builder.prepareForSubmit(submitEvent(form));
        loaded.heldDraftWrites[0].fail();
        await settle();

        assert.deepEqual(loaded.nativeSubmits, [form]);
    });

    it('submits anyway once the wait for a stuck draft write runs out', async () => {
        const loaded = loadFactory({ holdDraftWrites: true });
        const builder = await bootWithDraftSync(loaded);
        loaded.runTimers();

        const form = { id: 'grouping-form' };
        builder.prepareForSubmit(submitEvent(form));
        await settle();
        assert.deepEqual(loaded.nativeSubmits, []);

        loaded.runTimers();
        await settle();

        assert.deepEqual(loaded.nativeSubmits, [form]);
        assert.equal(loaded.draftWrites.length, 1);
    });

    it('posts through the native submit without a hold when no draft write is in flight', async () => {
        const loaded = loadFactory();
        const builder = await bootWithDraftSync(loaded);
        loaded.runTimers();
        await settle();

        const form = { id: 'grouping-form' };
        const event = submitEvent(form);
        builder.prepareForSubmit(event);
        await settle();

        assert.equal(event.defaultPrevented, true);
        assert.equal(builder.submitHeld, false);
        assert.deepEqual(loaded.nativeSubmits, [form]);
    });
});

describe('grouping builder server draft refused as superseded', () => {
    const settle = async () => {
        for (let turn = 0; turn < 10; turn += 1) await Promise.resolve();
    };

    async function bootRefused(loaded) {
        const builder = loaded.factory({ ...editConfig(), draftSyncUrl: 'https://edugames.test/uz/games/drafts', labels: { draftSuperseded: 'draft superseded' } });
        builder.$nextTick = (callback) => callback?.();
        builder.$refs = {};
        builder.init();
        await settle();

        return builder;
    }

    it('stops writing the server draft after a 409, tells the teacher once, and keeps the local draft', async () => {
        const loaded = loadFactory({ draftStatus: 409 });
        const builder = await bootRefused(loaded);
        builder.groups[1].name = 'Wild animals';
        builder.draftEffect();
        loaded.runTimers();
        loaded.runTimers();
        builder.groups[1].name = 'Wild cats';
        builder.flushServerDraft();
        await settle();
        const writesAfterRefusal = loaded.draftWrites.length;

        builder.groups[1].name = 'Wild birds';
        builder.draftEffect();
        loaded.runTimers();
        loaded.runTimers();
        loaded.hidePage();
        await settle();

        assert.equal(writesAfterRefusal, 2);
        assert.equal(loaded.draftWrites.length, writesAfterRefusal);
        assert.deepEqual(JSON.parse(JSON.stringify(loaded.toasts.map((event) => [event.type, event.detail]))), [['toast', { type: 'warning', message: 'draft superseded' }]]);
        assert.match(loaded.storage.get(DRAFT_KEY), /Wild birds/);
    });

    it('keeps writing the server draft after a refusal that is not a 409', async () => {
        const loaded = loadFactory({ draftStatus: 500 });
        const builder = await bootRefused(loaded);
        builder.groups[1].name = 'Wild animals';
        builder.draftEffect();
        loaded.runTimers();
        loaded.runTimers();
        await settle();
        builder.groups[1].name = 'Wild birds';
        builder.draftEffect();
        loaded.runTimers();
        loaded.runTimers();
        await settle();

        assert.equal(loaded.draftWrites.length, 2);
        assert.deepEqual(loaded.toasts, []);
    });
});

describe('grouping builder error list', () => {
    const LABELS = {
        titleRequired: 'title required', titleMin: 'title short', titleMax: 'title long', descriptionMax: 'description long',
        descriptionRequired: 'description required', descriptionMin: 'description min :min',
        languageRequired: 'language required', gradeRequired: 'grade required', subjectRequired: 'subject required', subjectGrade: 'subject grade',
        imageUploading: 'uploading', groupsMin: 'groups min :min', groupsMax: 'groups max :max', groupNameRequired: 'group name required',
        groupNameMax: 'group name long', groupUnique: 'group unique', elementsMin: 'elements min :min', limitReached: 'limit reached',
        textRequired: 'text required', textMax: 'text long', imageRequired: 'image required', groupInvalid: 'group invalid',
    };
    const boot = (overrides = {}) => {
        const loaded = loadFactory();
        const config = editConfig();
        const builder = loaded.factory({ ...config, draftKey: '', ...overrides, labels: LABELS });
        builder.$nextTick = (callback) => callback?.();
        builder.$refs = {};
        builder.$root = { querySelector: () => null, querySelectorAll: () => [] };
        builder.init();

        return { builder, loaded };
    };
    const plain = (value) => JSON.parse(JSON.stringify(value));
    const keysOf = (builder) => plain(builder.collectErrors().map((entry) => entry.key));

    it('starts with an empty list for a complete set', () => {
        const { builder } = boot();

        assert.deepEqual(keysOf(builder), []);
    });

    it('lists metadata in page order before groups and elements', () => {
        const { builder } = boot();
        builder.form.title = '';
        builder.form.language = '';
        builder.form.grade_ids = [];
        builder.form.grade_id = '';
        builder.form.subject_id = '';
        builder.groups[0].name = '';

        assert.deepEqual(keysOf(builder).slice(0, 5), ['title', 'grade', 'language', 'subject', `${builder.groups[0].clientId}.name`]);
    });

    it('flags the second of two group names that match after trimming, collapsing spaces and case', () => {
        const { builder } = boot();
        builder.groups[0].name = 'Uy hayvonlari';
        builder.groups[1].name = '  UY   hayvonlari ';

        assert.deepEqual(plain(builder.collectErrors().map((entry) => [entry.key, entry.message])), [[`${builder.groups[1].clientId}.name`, 'group unique']]);
    });

    it('reports restored values above the server limits and an element without a group', () => {
        const { builder } = boot();
        const textElement = builder.elements.find((element) => element.type === 'text');
        const imageElement = builder.elements.find((element) => element.type === 'image');
        builder.form.title = 't'.repeat(151);
        textElement.text = 'x'.repeat(501);
        imageElement.text = 'y'.repeat(501);
        imageElement.groupKey = 'missing';
        const expected = [['title', -1], [`${textElement.clientId}.content`, builder.elements.indexOf(textElement)], [`${imageElement.clientId}.caption`, builder.elements.indexOf(imageElement)], [`${imageElement.clientId}.group`, builder.elements.indexOf(imageElement)]]
            .sort((left, right) => left[1] - right[1])
            .map(([key]) => key);

        assert.deepEqual(keysOf(builder), expected);
    });

    it('stops the save while the cover or a group background is uploading and asks for a missing element image', () => {
        const { builder } = boot();
        builder.cover.uploading = true;
        builder.groups[1].uploading = true;
        builder.elements[0].type = 'image';
        builder.elements[0].tempId = '';
        builder.elements[0].existingId = '';

        assert.deepEqual(keysOf(builder), ['cover', `${builder.groups[1].clientId}.background`, `${builder.elements[0].clientId}.content`]);
    });

    it('blocks the click with an error before the submit starts: no local submit write, nothing posted', () => {
        const { builder, loaded } = boot({ draftKey: DRAFT_KEY });
        builder.form.title = '';
        const form = { id: 'grouping-form' };
        let prevented = false;
        const localWritesBefore = loaded.localWrites();

        builder.prepareForSubmit({ preventDefault: () => { prevented = true; }, target: form });

        assert.equal(loaded.localWrites(), localWritesBefore);

        assert.equal(prevented, true);
        assert.equal(builder.isSaving(), false);
        assert.equal(builder.revealedKey, 'title');
        assert.deepEqual(loaded.nativeSubmits, []);
        assert.equal(loaded.toasts.at(-1).detail.message, 'title required');
    });

    it('maps server errors to groups and elements, reveals the first on init, and drops one once its field changes', () => {
        const { builder, loaded } = boot({ serverErrors: { 'groups.1.name': ['server group'], 'questions.0.group_key': ['server group key'], game_key: ['unmapped'] } });

        assert.equal(builder.submissionAttempted, true);
        assert.equal(builder.revealedKey, `${builder.groups[1].clientId}.name`);
        assert.equal(loaded.toasts.at(-1).detail.message, 'server group');
        assert.deepEqual(keysOf(builder), [`${builder.groups[1].clientId}.name`, `${builder.elements[0].clientId}.group`]);

        builder.groups[1].name = 'Yovvoyi';

        assert.deepEqual(keysOf(builder), [`${builder.elements[0].clientId}.group`]);
    });

    it('reports each grouping rule with its own message', () => {
        const cases = [
            ['title min', (b) => { b.form.title = 'ab'; }, 'title', 'title short'],
            ['description max', (b) => { b.form.description = 'd'.repeat(301); }, 'description', 'description long'],
            ['description required', (b) => { b.form.description = ''; }, 'description', 'description required'],
            ['description min', (b) => { b.form.description = 'd'.repeat(19); }, 'description', 'description min 20'],
            ['subject not in grade', (b) => { b.subjects = [{ id: 7, name: 'Kimyo', grade_ids: ['5'] }]; b.form.subject_id = '7'; }, 'subject', 'subject grade'],
            ['groups min', (b) => { b.minGroups = 3; }, 'groups', 'groups min 3'],
            ['groups max', (b) => { b.maxGroups = 1; }, 'groups', 'groups max 1'],
            ['group name max', (b) => { b.groups[0].name = 'g'.repeat(121); }, `${'GROUP0'}.name`, 'group name long'],
            ['elements min', (b) => { b.minElements = 10; }, 'elements', 'elements min 10'],
            ['elements max', (b) => { b.maxElements = 1; }, 'elements', 'limit reached'],
            ['text required', (b) => { const element = b.elements.find((item) => item.type === 'text'); element.text = '  '; }, 'TEXT.content', 'text required'],
            ['element uploading', (b) => { b.elements[0].uploading = true; }, `${'ELEMENT0'}.content`, 'uploading'],
        ];

        for (const [name, mutate, key, message] of cases) {
            const { builder } = boot();
            mutate(builder);
            const expectedKey = key
                .replace('GROUP0', builder.groups[0].clientId)
                .replace('ELEMENT0', builder.elements[0].clientId)
                .replace('TEXT', builder.elements.find((item) => item.type === 'text').clientId);
            const entry = builder.collectErrors().find((item) => item.key === expectedKey);

            assert.equal(entry?.message, message, name);
        }
    });

    it('marks the grade as touched when a grade chip is toggled', () => {
        const { builder } = boot();
        builder.toggleGrade('9');

        assert.equal(builder.touchedFields.grade, true);
    });

    it('blocks implicit submission from a single-line input', () => {
        const { builder } = boot();
        let prevented = false;
        builder.guardImplicitSubmit({ key: 'Enter', target: { tagName: 'INPUT', type: 'text' }, preventDefault: () => { prevented = true; } });

        assert.equal(prevented, true);
    });

    it('re-checks after the draft-write hold and reveals instead of posting when a field became invalid', async () => {
        const loaded = loadFactory({ holdDraftWrites: true });
        const builder = loaded.factory({ ...editConfig(), labels: LABELS, draftSyncUrl: 'https://edugames.test/uz/games/drafts' });
        builder.$nextTick = (callback) => callback?.();
        builder.$refs = {};
        builder.$root = { querySelector: () => null, querySelectorAll: () => [] };
        builder.init();
        await Promise.resolve();
        await Promise.resolve();
        builder.groups[1].name = 'Wild animals';
        builder.draftEffect();
        loaded.runTimers();
        loaded.runTimers();
        assert.equal(loaded.heldDraftWrites.length, 1);

        const form = { id: 'grouping-form' };
        builder.prepareForSubmit({ preventDefault() {}, target: form });
        assert.equal(builder.submitHeld, true);
        builder.form.title = '';
        loaded.heldDraftWrites[0].succeed();
        await new Promise((resolve) => setImmediate(resolve));

        assert.deepEqual(loaded.nativeSubmits, []);
        assert.equal(builder.isSaving(), false);
        assert.equal(builder.revealedKey, 'title');
    });


    it('sends the revealed message through the shared builder warning', () => {
        const { builder } = boot();
        const seen = [];
        const original = builder.errorTools;
        builder.errorTools = () => ({ ...original.call(builder), notifyBuilderError: (message) => seen.push(message) });
        builder.form.title = '';

        builder.prepareForSubmit({ preventDefault() {}, target: { id: 'grouping-form' } });

        assert.deepEqual(seen, ['title required']);
    });

});
