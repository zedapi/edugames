import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';
import * as errorReveal from '../../resources/js/lib/builder-error-reveal.js';

const source = readFileSync(new URL('../../resources/js/grouping-builder.js', import.meta.url), 'utf8');
const plain = (value) => JSON.parse(JSON.stringify(value));
const shown = (group) => plain({ picture: group.picture, url: group.url, tempId: group.tempId, remove: group.remove, uploading: group.uploading });
const settle = () => new Promise((resolve) => setImmediate(resolve));

function build({ groups = [], elements = [], metadata = {}, draft = null, watch } = {}) {
    const uploads = [];
    const context = {
        window: {
            location: { origin: 'https://edugames.test' },
            setTimeout: () => 1,
            clearTimeout: () => {},
            addEventListener: () => {},
            dispatchEvent: () => {},
            crypto: globalThis.crypto,
            builderErrorReveal: errorReveal,
            edugamesWatchTemporaryImage: watch,
            HTMLFormElement: { prototype: { submit() {} } },
        },
        document: { documentElement: { lang: 'uz' }, visibilityState: 'visible', querySelector: () => null },
        localStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
        FormData: class { constructor() { this.fields = {}; } append(name, value) { this.fields[name] = value; } },
        fetch: (url, options) => new Promise((resolve) => uploads.push({
            fields: options.body.fields,
            accept: (uuid, state = 'ready') => {
                resolve({ ok: true, status: 200, json: async () => ({ data: { media_uuid: uuid, preview_url: `/${uuid}.png`, original_name: `${uuid}.png`, state } }) });

                return settle();
            },
            refuse: () => {
                resolve({ ok: false, status: 422, json: async () => ({ message: 'no' }) });

                return settle();
            },
        })),
        URL,
        Date,
        JSON,
        CustomEvent: class {},
    };
    vm.runInNewContext(source, context);

    const builder = context.window.groupingBuilder({
        initial: {
            metadata,
            groups: groups.length ? groups : [{ key: 'a', name: 'A', color: 'amber' }, { key: 'b', name: 'B', color: 'blue' }],
            elements,
        },
        palette: ['emerald', 'blue', 'violet', 'amber'],
        limits: {},
        labels: {},
        pictures: { savanna: { name: 'Savanna', url: '/savanna.webp' }, jungle: { name: 'Jungli', url: '/jungle.webp' }, sky: { name: 'Osmon', url: '' } },
        pictureTabs: { nature: ['savanna', 'jungle'] },
        grounds: ['meadow', 'ocean', 'plain'],
    });
    builder.$refs = {};
    builder.$nextTick = (callback) => callback();
    builder.init();
    if (draft) builder.applyDraftPayload(plain(draft));

    const pick = (target, kind = 'group') => {
        const input = { files: [{ name: 'new.png', size: 10, type: 'image/png' }], value: 'C:\\new.png' };

        return { input, done: builder.upload({ target: input }, target, kind) };
    };

    return { builder, uploads, pick, group: builder.groups[0] };
}

describe('grouping builder: the last act of the teacher decides', () => {
    it('lets our picture stand when an older upload finishes late', async () => {
        const { builder, uploads, pick, group } = build();
        const { done, input } = pick(group);

        assert.equal(group.uploading, true);
        assert.equal(input.value, '');
        builder.setGroupPicture(group, 'savanna');
        assert.equal(group.uploading, false);
        await uploads[0].accept('late');
        await done;

        assert.deepEqual(shown(group), { picture: 'savanna', url: '', tempId: '', remove: true, uploading: false });
        assert.equal(builder.groupPictureUrl(group), '/savanna.webp');
    });

    it('lets our picture stand when an older upload fails late', async () => {
        const { builder, uploads, pick, group } = build();
        const { done } = pick(group);

        builder.setGroupPicture(group, 'savanna');
        await uploads[0].refuse();
        await done;

        assert.equal(group.error, '');
        assert.equal(group.picture, 'savanna');
    });

    it('lets the newer of two uploads stand whatever the order they finish in', async () => {
        const { uploads, pick, group } = build();
        const first = pick(group);
        const second = pick(group);

        await uploads[1].accept('second');
        await uploads[0].accept('first');
        await Promise.all([first.done, second.done]);

        assert.deepEqual(shown(group), { picture: '', url: '/second.png', tempId: 'second', remove: false, uploading: false });
    });

    it('clears the key once the upload is accepted and drops the upload once ours is chosen', async () => {
        const { builder, uploads, pick, group } = build({ groups: [{ key: 'a', name: 'A', picture: 'savanna' }, { key: 'b', name: 'B' }] });
        const { done } = pick(group);

        assert.equal(group.picture, 'savanna');
        await uploads[0].accept('mine');
        await done;
        assert.deepEqual(shown(group), { picture: '', url: '/mine.png', tempId: 'mine', remove: false, uploading: false });

        builder.setGroupPicture(group, '');
        assert.deepEqual(shown(group), { picture: '', url: '', tempId: '', remove: true, uploading: false });
    });

    it('brings back what was shown and what will be saved when an upload fails', async () => {
        for (const before of [
            { key: 'a', name: 'A', picture: 'savanna' },
            { key: 'a', name: 'A', existing_background_uuid: 'old', background_url: '/old.png', background_name: 'old.png' },
            { key: 'a', name: 'A', temp_background_uuid: 'earlier', background_url: '/earlier.png', background_name: 'earlier.png' },
            { key: 'a', name: 'A' },
        ]) {
            const { uploads, pick, group } = build({ groups: [before, { key: 'b', name: 'B' }] });
            const earlier = shown(group);
            const { done } = pick(group);
            await uploads[0].refuse();
            await done;

            assert.deepEqual(shown(group), earlier);
            assert.equal(group.error, 'no');
        }
    });

    it('goes back past an upload that is still being checked, never to its half state', async () => {
        const waits = [];
        const { uploads, pick, group } = build({
            groups: [{ key: 'a', name: 'A', picture: 'savanna' }, { key: 'b', name: 'B' }],
            watch: () => new Promise((resolve) => waits.push(resolve)),
        });
        const first = pick(group);
        await uploads[0].accept('checked', 'processing');
        assert.equal(group.processing, true);

        const second = pick(group);
        assert.equal('replace_media_uuid' in uploads[1].fields, false);
        await uploads[1].refuse();
        waits[0]({ state: 'ready', previewUrl: '/checked.png' });
        await Promise.all([first.done, second.done]);

        assert.deepEqual(shown(group), { picture: 'savanna', url: '', tempId: '', remove: false, uploading: false });
        assert.equal(group.processing, false);
    });

    it('does not let a late upload bring back a removed card picture or cover', async () => {
        const { builder, uploads, pick } = build({ elements: [{ group_key: 'a', type: 'image' }, { group_key: 'b', text: 'x' }] });
        const card = builder.elements[0];
        const onCard = pick(card, 'element');
        const onCover = pick(builder.cover, 'cover');

        builder.clearMedia(card);
        builder.clearMedia(builder.cover, 'cover');
        await uploads[0].accept('card');
        await uploads[1].accept('cover');
        await Promise.all([onCard.done, onCover.done]);

        assert.equal(card.tempId, '');
        assert.equal(builder.cover.mediaId, '');
    });
});

describe('grouping builder: draft and old input', () => {
    it('carries the picture and the ground through the draft', () => {
        const { builder, group } = build();
        builder.setGroupPicture(group, 'jungle');
        builder.form.ground = 'ocean';
        const draft = plain(builder.buildDraftPayload());

        assert.equal(draft.groups[0].picture, 'jungle');
        assert.equal(draft.metadata.ground, 'ocean');

        const restored = build({ draft }).builder;
        assert.equal(restored.groups[0].picture, 'jungle');
        assert.equal(restored.form.ground, 'ocean');
    });

    it('keeps the last lasting picture in the draft while a temporary upload is shown', async () => {
        const { builder, uploads, pick, group } = build({ groups: [{ key: 'a', name: 'A', picture: 'savanna' }, { key: 'b', name: 'B' }] });
        const { done } = pick(group);
        await uploads[0].accept('mine');
        await done;

        assert.equal(plain(builder.buildDraftPayload()).groups[0].picture, 'savanna');
    });

    it('does not read a draft from before the release as a wish for no picture', () => {
        const saved = { groups: [{ key: 'a', name: 'A', picture: 'savanna' }, { key: 'b', name: 'B' }], metadata: { ground: 'ocean' } };
        const draft = plain(build(saved).builder.buildDraftPayload());
        delete draft.metadata.ground;
        draft.groups.forEach((group) => delete group.picture);

        const { builder } = build({ ...saved, draft });
        assert.equal(builder.groups[0].picture, 'savanna');
        assert.equal(builder.form.ground, 'ocean');
    });

    it('drops keys that are not in the lists', () => {
        const { builder } = build({ groups: [{ key: 'a', picture: 'volcano' }, { key: 'b', picture: 'constructor' }], metadata: { ground: 'sunrise' } });

        assert.deepEqual(plain(builder.groups.map(({ picture }) => picture)), ['', '']);
        assert.equal(builder.form.ground, '');
    });

    it('reads the "0" of a replayed form as no', () => {
        const row = { key: 'a', name: 'A', existing_background_uuid: 'old', background_url: '/old.png' };
        const { builder } = build({
            groups: [{ ...row, remove_background: '0' }, { ...row, key: 'b', remove_background: '1', picture: 'jungle' }],
            elements: [{ group_key: 'a', type: 'image', existing_media_uuid: 'pic', image_url: '/pic.png', remove_image: '0' }],
            metadata: { remove_cover_image: '0' },
        });

        assert.equal(builder.groups[0].remove, false);
        assert.equal(builder.groups[0].url, '/old.png');
        assert.equal(builder.groups[1].remove, true);
        assert.equal(builder.groupPictureUrl(builder.groups[1]), '/jungle.webp');
        assert.equal(builder.elements[0].remove, false);
        assert.equal(builder.cover.remove, false);
    });

    it('keeps a known key whose file is missing and shows the colour', () => {
        const { builder, group } = build({ groups: [{ key: 'a', picture: 'sky' }, { key: 'b' }] });

        assert.equal(group.picture, 'sky');
        assert.equal(builder.groupPictureUrl(group), '');
    });
});

describe('grouping builder: the same card in two groups', () => {
    const marked = (elements) => {
        const { builder } = build({ elements });
        builder.markSameCards();

        return { builder, marks: builder.elements.map(({ clientId }) => builder.sameCards[clientId] || '') };
    };

    it('marks both rows and stops nothing', () => {
        const { builder, marks } = marked([
            { group_key: 'a', text: 'Olma' }, { group_key: 'b', text: ' Olma ' }, { group_key: 'b', text: 'Nok' },
        ]);

        assert.deepEqual(marks, ['1, 2', '1, 2', '']);
        const apart = marked([{ group_key: 'a', text: 'Olma' }, { group_key: 'b', text: 'Anor' }, { group_key: 'b', text: 'Nok' }]).builder;
        assert.deepEqual(plain(builder.collectErrors()).map(({ message }) => message), plain(apart.collectErrors()).map(({ message }) => message));
    });

    it('leaves the same card within one group, empty cards and cards that look different', () => {
        assert.deepEqual(marked([
            { group_key: 'a', text: 'Olma' }, { group_key: 'a', text: 'Olma' }, { group_key: 'b', text: 'olma' },
            { group_key: 'a', text: '' }, { group_key: 'b', text: '' },
            { group_key: 'a', type: 'image', text: 'Nok', existing_media_uuid: 'p1' }, { group_key: 'b', text: 'Nok' },
            { group_key: 'b', type: 'image', text: 'Nok', existing_media_uuid: 'p2' },
        ]).marks.filter(Boolean), []);
    });

    it('marks the same picture in two groups', () => {
        assert.deepEqual(marked([
            { group_key: 'a', type: 'image', existing_media_uuid: 'p1' }, { group_key: 'b', type: 'image', existing_media_uuid: 'p1' },
        ]).marks, ['1, 2', '1, 2']);
    });
});
