import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';
import * as errorReveal from '../../resources/js/lib/builder-error-reveal.js';

const read = (file) => readFileSync(new URL(`../../resources/js/${file}`, import.meta.url), 'utf8');
const appSource = read('app.js');
const DRAFT_KEY = 'edugames:builder:draft:edit:set-uuid';
const DRAFT_URL = 'https://edugames.test/uz/games/drafts';
const METADATA = { title: 'Saqlangan', description: 'Saqlangan to\'plam izohi yetarli.', language: 'uz', grade_id: '1', grade_ids: ['1'], subject_id: 'other', visibility: 'private' };

const BUILDERS = {
    'question set': {
        source: appSource.slice(appSource.indexOf('const normalizeBuilderType = (type) =>'), appSource.indexOf('\nwindow.onlineQuizSubjectForm = ')),
        factory: 'gameContentBuilder',
        config: { min: 1, max: 10, initial: { ...METADATA, game_key: 'tug_of_war', questions: [{ type: 'test', prompt: 'Bir', correct_option: 0, options: [{ text: 'A' }, { text: 'B' }] }] } },
        write: (builder) => builder.persistDraft(),
    },
    'match pairs': {
        source: read('match-pairs-builder.js'),
        factory: 'matchPairsBuilder',
        config: { min: 1, max: 10, initial: { ...METADATA, game_key: 'match_pairs', pairs: [{ left_type: 'text', left_text: 'A', right_type: 'text', right_text: 'B' }] } },
        write: (builder) => builder.persistDraft(),
    },
    grouping: {
        source: read('grouping-builder.js'),
        factory: 'groupingBuilder',
        config: {
            limits: { min_groups: 2, max_groups: 8, min_elements: 2, max_elements: 100 },
            initial: {
                metadata: METADATA,
                groups: [{ id: 1, key: 'a', name: 'A', color: 'emerald' }, { id: 2, key: 'b', name: 'B', color: 'amber' }],
                elements: [{ id: 3, group_key: 'a', type: 'text', text: 'Bir' }, { id: 4, group_key: 'b', type: 'text', text: 'Ikki' }],
            },
        },
        write: (builder) => builder.draftEffect(),
    },
};

const settle = () => new Promise((resolve) => setImmediate(resolve));

async function open(kind, { config = {}, storage = new Map(), serverDraft = null } = {}) {
    const timers = new Map();
    const writes = [];
    const replaced = [];
    const cleared = [];
    let timerId = 0;
    const answer = (options = {}) => {
        if (options.method === 'PUT') {
            writes.push(JSON.parse(options.body));
        }

        if (options.method === 'DELETE') {
            cleared.push(JSON.parse(options.body).content_set_uuid);
        }

        return (options.method || 'GET') === 'GET' && serverDraft ? { data: { payload: serverDraft, saved_at: new Date().toISOString() } } : { data: null };
    };
    const window = {
        crypto: globalThis.crypto,
        location: { origin: 'https://edugames.test', pathname: '/uz/games/set-uuid/edit' },
        history: { state: { kept: true }, replaceState: (...args) => replaced.push(args) },
        setTimeout: (callback) => timers.set(timerId += 1, callback) && timerId,
        clearTimeout: (id) => timers.delete(id),
        addEventListener: () => {},
        dispatchEvent: () => {},
        builderErrorReveal: errorReveal,
        HTMLFormElement: { prototype: { submit() {} } },
    };
    const context = {
        window,
        document: { documentElement: { lang: 'uz' }, visibilityState: 'visible', addEventListener: () => {}, querySelector: () => null },
        localStorage: { getItem: (key) => storage.get(key) ?? null, setItem: (key, value) => storage.set(key, String(value)), removeItem: (key) => storage.delete(key) },
        URL, URLSearchParams, Date, JSON,
        CustomEvent: class {},
        FormData: class { append() {} },
        readMigrated: (key) => storage.get(key) ?? null,
        ...errorReveal,
        revokeObjectUrl: () => {},
        replaceObjectUrl: () => {},
        resolveCachedImagePreviewUrl: async (url) => url,
        mediaReference: (uuid, legacy = '') => String(uuid ?? '').trim() || String(legacy ?? '').trim(),
        mediaFieldName: (base) => `${base}_uuid`,
        requestJsonWithSessionRecovery: async (url, options) => ({ response: { ok: true, status: 200 }, payload: answer(options) }),
        fetch: async (url, options) => ({ ok: true, status: 200, json: async () => answer(options) }),
    };
    vm.runInNewContext(BUILDERS[kind].source, context);

    const builder = window[BUILDERS[kind].factory]({
        ...BUILDERS[kind].config,
        draftKey: DRAFT_KEY,
        draftSyncUrl: DRAFT_URL,
        draftLoadUrl: DRAFT_URL,
        draftClearUrl: DRAFT_URL,
        contentSetUuid: 'set-uuid',
        restoreDraft: true,
        allowDraftRestoreOnSeed: true,
        subjects: [{ id: 'other', name: 'Other', is_fallback: true }],
        labels: {},
        revision: 'stored-now',
        draftRevision: 'stored-now',
        ...config,
    });
    builder.$nextTick = (callback) => callback?.();
    builder.$refs = {};
    builder.$root = { querySelector: () => null, querySelectorAll: () => [] };
    builder.init();
    await settle();

    const run = async () => {
        const pending = [...timers.values()];
        timers.clear();
        pending.forEach((callback) => callback());
        await settle();
    };

    return {
        builder,
        storage,
        writes,
        replaced,
        cleared,
        run,
        draft: () => JSON.parse(storage.get(DRAFT_KEY) ?? 'null'),
        async type(title) {
            builder.form.title = title;
            builder.userInteractedSinceInit = true;
            BUILDERS[kind].write(builder);
            await run();
            await run();
        },
    };
}

async function draftOf(kind, revision) {
    const page = await open(kind, { config: { revision, draftRevision: revision } });
    await page.type('Eski oynada yozilgan');

    return page;
}

for (const kind of Object.keys(BUILDERS)) {
    describe(`${kind} draft and the version it was made from`, () => {
        it('carries the fingerprint the page was opened with, locally and to the server', async () => {
            const page = await draftOf(kind, 'opened');

            assert.equal(page.draft().revision, 'opened');
            assert.deepEqual(page.writes.map((write) => write.payload.revision), ['opened']);
        });

        it('puts its own fingerprint into the form of a page with a newer set', async () => {
            const { storage } = await draftOf(kind, 'opened');
            const { builder } = await open(kind, { storage });

            assert.equal(builder.form.title, 'Eski oynada yozilgan');
            assert.deepEqual([builder.revision, builder.draftRevision], ['opened', 'opened']);
        });

        it('counts as unknown when it was written without one', async () => {
            const { storage, draft } = await draftOf(kind, 'opened');
            const { revision, ...unversioned } = draft();
            storage.set(DRAFT_KEY, JSON.stringify(unversioned));
            const { builder } = await open(kind, { storage });

            assert.equal(revision, 'opened');
            assert.equal(builder.form.title, 'Eski oynada yozilgan');
            assert.deepEqual([builder.revision, builder.draftRevision], ['', '']);
        });

        it('takes the fingerprint of the server draft when that one is laid over the page', async () => {
            const { writes } = await draftOf(kind, 'opened');
            const { builder } = await open(kind, { serverDraft: writes[0].payload });

            assert.equal(builder.form.title, 'Eski oynada yozilgan');
            assert.deepEqual([builder.revision, builder.draftRevision], ['opened', 'opened']);
        });

        it('keeps the old fingerprint in the draft of a refused page while the form has the new one', async () => {
            const page = await open(kind, { config: { draftRevision: 'opened', restoreDraft: false, serverErrors: { revision: ['changed'] } } });
            await page.type('Rad etilgandan keyin');

            assert.equal(page.builder.revision, 'stored-now');
            assert.equal(page.draft().revision, 'opened');

            const { builder } = await open(kind, { storage: page.storage });
            assert.equal(builder.revision, 'opened');
        });

        it('is left alone by opening the saved version, until something is typed there', async () => {
            const { storage } = await draftOf(kind, 'opened');
            const before = storage.get(DRAFT_KEY);
            const page = await open(kind, { storage, config: { restoreDraft: false, savedVersion: true } });
            await page.run();
            page.builder.flushServerDraft();
            await settle();

            assert.equal(page.builder.form.title, 'Saqlangan');
            assert.equal(storage.get(DRAFT_KEY), before);
            assert.deepEqual([page.writes, page.replaced], [[], []]);

            await page.type('Saqlangan nusxada yozilgan');

            assert.equal(page.draft().revision, 'stored-now');
            assert.equal(page.replaced[0][2], '/uz/games/set-uuid/edit');
        });

        if (kind !== 'grouping') {
            it('is not overwritten when the saved version differs from its snapshot without anything typed', async () => {
                const { storage } = await draftOf(kind, 'opened');
                const before = storage.get(DRAFT_KEY);
                const page = await open(kind, { storage, config: { restoreDraft: false, savedVersion: true } });
                page.builder.form.visibility = 'public';
                page.builder.flushServerDraft();
                await settle();

                assert.equal(page.builder.hasPendingChanges(), true);
                assert.deepEqual([page.writes, storage.get(DRAFT_KEY)], [[], before]);
            });
        }

        it('stays as it was on a create page', async () => {
            const page = await open(kind, { config: { contentSetUuid: null, revision: undefined, draftRevision: undefined } });
            await page.type('Yangi to\'plam');

            assert.equal('revision' in page.draft(), false);
        });
    });
}

describe('grouping draft written by a page where nothing was typed', () => {
    const idle = async (change = {}) => {
        const { revision, ...draft } = (await open('grouping')).builder.buildDraftPayload();

        return JSON.parse(JSON.stringify({ ...draft, ...change }));
    };

    it('is dropped from the browser and leaves the page with its own fingerprint', async () => {
        const storage = new Map([[DRAFT_KEY, JSON.stringify(await idle())]]);
        const page = await open('grouping', { storage });
        await page.run();

        assert.deepEqual([page.builder.revision, page.builder.draftRevision], ['stored-now', 'stored-now']);
        assert.deepEqual([page.draft(), page.writes, page.cleared], [null, [], []]);
    });

    it('is dropped from the server as well', async () => {
        const page = await open('grouping', { serverDraft: await idle() });
        await page.run();

        assert.deepEqual([page.builder.revision, page.builder.draftRevision], ['stored-now', 'stored-now']);
        assert.deepEqual([page.draft(), page.writes, page.cleared], [null, [], ['set-uuid']]);
    });

    it('still counts as unknown when the set moved after it', async () => {
        const draft = await idle();
        draft.elements[1].text = 'Avvalgi matn';
        const page = await open('grouping', { storage: new Map([[DRAFT_KEY, JSON.stringify(draft)]]), serverDraft: draft });

        assert.equal(page.builder.elements[1].text, 'Avvalgi matn');
        assert.deepEqual([page.builder.revision, page.cleared], ['', []]);
    });
});
