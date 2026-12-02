import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';
import { refusedCoverState, savedImageFallback } from '../../resources/js/lib/saved-image-fallback.js';

/**
 * The board builder is a DOM-bound IIFE, so its cover handler is run here as a source slice with
 * the document it touches stubbed. What is under test is the handler itself: a refusal the CDN
 * reports after the server's 202 must not write the replaced upload's uuid back into
 * `cover_media_uuid`, because that row is already force-deleted and `exists:media_assets,uuid`
 * then refuses the operator's whole board on a field they cannot see.
 */

const source = readFileSync(new URL('../../resources/jeopardy/builder.js', import.meta.url), 'utf8');
// The two module constants come with the handler: which key the saved cover is read from is the
// decision a replay turns on, and reading `boot.coverPreviewUrl` there would restore a purged row.
const savedCoverSlice = source.slice(
    source.indexOf('  const savedCoverPreviewUrl = String('),
    source.indexOf('\n', source.indexOf('  const savedCoverName = String(')),
);
const coverSlice = savedCoverSlice + '\n' + source.slice(
    source.indexOf('  async function uploadSelectedCover() {'),
    source.indexOf('  function clearCoverPreview() {'),
);

const ACCEPTED = {
    ok: true,
    status: 202,
    json: async () => ({ data: { media_uuid: 'uuid-NEW', preview_url: '', original_name: 'new.webp', state: 'processing' } }),
};
const REFUSED_AT_UPLOAD = {
    ok: false,
    status: 422,
    json: async () => ({ message: 'Rasm qabul qilinmadi' }),
};

function input(value = '') {
    return { value: String(value) };
}

function loadCoverHandler({ reply = ACCEPTED, watched = { state: 'blocked', previewUrl: '', message: 'Rasm qabul qilinmadi' }, cover = {} } = {}) {
    const refs = {
        coverInput: { files: [{ name: 'new.webp', size: 2048, type: 'image/webp' }], value: 'c:/new.webp' },
        coverPreview: { hidden: false },
        coverPreviewImage: {
            src: String(cover.previewUrl || ''),
            getAttribute() {
                return this.src;
            },
            setAttribute(name, value) {
                this.src = value;
            },
        },
        coverPreviewName: { textContent: String(cover.name || '') },
        coverMediaInput: input(cover.mediaId),
        existingCoverInput: input(cover.existingMediaId),
        removeCoverInput: input(cover.remove ?? '0'),
    };
    const info = [];
    const context = {
        refs,
        state: { coverUploading: false, coverObjectUrl: '' },
        urls: { coverUpload: '/uz/games/cover/image/upload' },
        boot: {
            // What a replay puts here is the temporary upload's url, never the saved cover's.
            coverPreviewUrl: '/uz/temp/replayed.webp',
            coverName: '',
            existingCoverPreviewUrl: '/uz/images/saved-cover',
            existingCoverName: 'saved-cover.webp',
        },
        csrfToken: () => 'csrf',
        coverMaxKb: 10240,
        refusedCoverState,
        label: (key, fallback) => fallback,
        showInfo: (message) => info.push(String(message)),
        syncCoverControls: () => {},
        syncCoverPreviewFromExisting: () => {},
        validateImageUpload: () => '',
        mediaFieldName: (base) => `${base}_uuid`,
        firstErrorMessage: (data) => String(data?.message || ''),
        followTemporaryImageState: async () => watched,
        scheduleDraftPersist: () => {},
        fetch: async () => reply,
        URL: { createObjectURL: () => 'blob:board/1', revokeObjectURL: () => {} },
        FormData: class {
            constructor() { this.entries = []; }
            append(name, value) { this.entries.push([name, value]); }
        },
    };

    vm.runInNewContext(coverSlice, context);

    return { context, refs, info };
}

describe('the board cover upload', () => {
    it('does not hand back a replaced upload the server has already purged', async () => {
        const { context, refs } = loadCoverHandler({ cover: { mediaId: 'uuid-A', existingMediaId: 'uuid-SAVED', previewUrl: '/uz/temp/a.webp', name: 'a.webp' } });

        await context.uploadSelectedCover();

        assert.equal(refs.coverMediaInput.value, '', 'the purged uuid would make the whole board save fail validation');
        assert.equal(refs.coverPreviewImage.src, '/uz/images/saved-cover', 'the slot shows what the save keeps');
        assert.equal(refs.coverPreviewName.textContent, 'saved-cover.webp');
        assert.equal(refs.existingCoverInput.value, 'uuid-SAVED');
        assert.equal(refs.removeCoverInput.value, '0', 'a refusal must not set the remove flag');
    });

    it('keeps the temporary cover the slot already had when the upload itself is refused', async () => {
        const { context, refs } = loadCoverHandler({
            reply: REFUSED_AT_UPLOAD,
            cover: { mediaId: 'uuid-A', existingMediaId: 'uuid-SAVED', previewUrl: '/uz/temp/a.webp', name: 'a.webp' },
        });

        await context.uploadSelectedCover();

        assert.equal(refs.coverMediaInput.value, 'uuid-A', 'a 422 is answered before the server stores anything');
        assert.equal(refs.coverPreviewImage.src, '/uz/temp/a.webp');
    });

    it('restores a slot that held no temporary cover exactly as it found it', async () => {
        const { context, refs } = loadCoverHandler({
            cover: { mediaId: '', existingMediaId: 'uuid-SAVED', previewUrl: '/uz/images/cover.webp', name: 'cover.webp' },
        });

        await context.uploadSelectedCover();

        assert.equal(refs.coverMediaInput.value, '');
        assert.equal(refs.coverPreviewImage.src, '/uz/images/cover.webp');
        assert.equal(refs.coverPreviewName.textContent, 'cover.webp');
    });

    it('tells the operator why the cover was refused', async () => {
        const { context, info } = loadCoverHandler({ cover: { mediaId: 'uuid-A', previewUrl: '/uz/temp/a.webp', name: 'a.webp' } });

        await context.uploadSelectedCover();

        assert.deepEqual(info, ['Rasm qabul qilinmadi']);
    });

    it('keeps a cover the CDN has not finished and says so', async () => {
        const { context, refs, info } = loadCoverHandler({
            watched: { state: 'processing', previewUrl: '', message: '' },
            cover: { mediaId: 'uuid-A', previewUrl: '/uz/temp/a.webp', name: 'a.webp' },
        });

        await context.uploadSelectedCover();

        assert.equal(refs.coverMediaInput.value, 'uuid-NEW', 'an unfinished upload is the slot the save decides on');
        assert.deepEqual(info, ['Checking the image...']);
    });
});

const releaseSlice = source.slice(
    source.indexOf('  function heldCellPreviewUrl() {'),
    source.indexOf('  function renderImagePreview(url) {'),
);
const closeModalSlice = source.slice(
    source.indexOf('  function closeModal() {'),
    source.indexOf('  function toggleModalContentType() {'),
);
const modalSlice = releaseSlice + '\n' + closeModalSlice + '\n' + source.slice(
    source.indexOf('  async function uploadImageFromModal() {'),
    source.indexOf('  async function followTemporaryImageState(mediaUuid) {'),
);

function loadModalHandler({ reply = ACCEPTED, watched = { state: 'blocked', previewUrl: '', message: 'Rasm qabul qilinmadi' }, cell = {} } = {}) {
    const rendered = [];
    const refs = {
        modal: { hidden: false },
        modalQuestionId: { value: '' },
        categoryModal: { hidden: true },
        contentType: { value: 'image' },
        fileInput: { files: [{ name: 'new.webp', size: 2048, type: 'image/webp' }], value: 'c:/new.webp' },
        imageUrl: {
            value: String(cell.url || ''),
            dataset: {
                mediaId: String(cell.mediaId || ''),
                persistedMediaId: String(cell.persistedMediaId || ''),
                existingPreviewUrl: String(cell.existingPreviewUrl || ''),
                existingName: String(cell.existingName || ''),
                originalName: String(cell.name || ''),
            },
        },
    };
    const info = [];
    const status = [];
    const released = [];
    const vmState = { cellPreview: null, modalOpen: true, questionsById: new Map() };
    const destroyed = [];
    const context = {
        refs,
        document: { body: { style: {} } },
        window: { requestAnimationFrame: (fn) => fn() },
        closeMathDialog: () => {},
        destroyTemporaryMedia: async (mediaId) => destroyed.push(String(mediaId)),
        restoreModalFocus: () => {},
        urls: { upload: '/uz/games/questions/image/upload' },
        csrfToken: () => 'csrf',
        imageMaxKb: 10240,
        state: vmState,
        label: (key, fallback) => fallback,
        showInfo: (message) => info.push(String(message)),
        setImageStatus: (message) => status.push(String(message || '')),
        renderImagePreview: (url) => rendered.push(String(url)),
        validateImageUpload: () => '',
        mediaFieldName: (base) => `${base}_uuid`,
        followTemporaryImageState: async () => watched,
        pendingPreview: () => ({ url: 'blob:board/cell', release: () => released.push('blob:board/cell') }),
        fetch: async () => reply,
        FormData: class {
            constructor() { this.entries = []; }
            append(name, value) { this.entries.push([name, value]); }
        },
    };

    vm.runInNewContext(modalSlice, context);

    return { context, refs, rendered, info, status, released, vmState, destroyed };
}

describe('the board cell image upload', () => {
    it('falls back to the saved picture when the CDN refuses an upload the server accepted', async () => {
        const { context, refs, rendered } = loadModalHandler({
            cell: {
                url: '/uz/temp/a.webp',
                mediaId: 'uuid-A',
                persistedMediaId: 'uuid-SAVED',
                existingPreviewUrl: '/uz/images/saved',
                existingName: 'saved.webp',
            },
        });

        await context.uploadImageFromModal();

        assert.equal(refs.imageUrl.dataset.mediaId, '', 'the purged uuid must not stay in the cell');
        assert.equal(refs.imageUrl.value, '/uz/images/saved', 'a blank slot is one the modal save then refuses');
        assert.equal(refs.imageUrl.dataset.originalName, 'saved.webp');
        assert.equal(rendered.at(-1), '/uz/images/saved');
    });

    it('leaves the cell empty when there is no saved picture behind the refused upload', async () => {
        const { context, refs } = loadModalHandler({
            cell: { url: '/uz/temp/a.webp', mediaId: 'uuid-A', persistedMediaId: '', existingPreviewUrl: '/uz/images/stale' },
        });

        await context.uploadImageFromModal();

        assert.equal(refs.imageUrl.value, '', 'with nothing saved there is nothing to fall back to');
        assert.equal(refs.imageUrl.dataset.originalName, '');
    });

    it('keeps the cell as it was when the upload itself is refused', async () => {
        const { context, refs } = loadModalHandler({
            reply: REFUSED_AT_UPLOAD,
            cell: { url: '/uz/temp/a.webp', mediaId: 'uuid-A', persistedMediaId: 'uuid-SAVED', existingPreviewUrl: '/uz/images/saved' },
        });

        await context.uploadImageFromModal();

        assert.equal(refs.imageUrl.dataset.mediaId, 'uuid-A');
        assert.equal(refs.imageUrl.value, '/uz/temp/a.webp');
    });
});

const normalizeSlice = source.slice(
    source.indexOf('  function normalizeQuestion(item) {'),
    source.indexOf('  function slotKey(category, points) {'),
);

function loadNormalizeQuestion() {
    const context = {
        state: { nextTempId: -1, pointStep: 100, maxRows: 5 },
        label: (key, fallback) => fallback,
        normalizeCategory: (value) => String(value || '').trim(),
        mediaReference: (uuid, legacy = '') => String(uuid ?? '').trim() || String(legacy ?? '').trim(),
        savedImageFallback,
    };

    vm.runInNewContext(normalizeSlice, context);

    return context.normalizeQuestion;
}

describe('what a replayed board cell calls its saved picture', () => {
    it('does not take a temporary upload url as the saved one', () => {
        const question = loadNormalizeQuestion()({
            category: 'Tarix',
            points: 100,
            content_type: 'image',
            temp_image_uuid: 'uuid-A',
            preview_url: '/uz/temp/a.webp',
            image_name: 'a.webp',
        });

        assert.equal(question.existing_preview_url, '');
        assert.equal(question.existing_image_name, '');
        assert.equal(question.preview_url, '/uz/temp/a.webp');
    });

    it('takes the cell url as the saved one when no temporary upload sits over it', () => {
        const question = loadNormalizeQuestion()({
            category: 'Tarix',
            points: 100,
            content_type: 'image',
            existing_media_uuid: 'uuid-SAVED',
            preview_url: '/uz/images/saved',
            image_name: 'saved.webp',
        });

        assert.equal(question.existing_preview_url, '/uz/images/saved');
        assert.equal(question.existing_image_name, 'saved.webp');
    });

    it('prefers the saved url the server named', () => {
        const question = loadNormalizeQuestion()({
            category: 'Tarix',
            points: 100,
            content_type: 'image',
            existing_media_uuid: 'uuid-SAVED',
            temp_image_uuid: 'uuid-A',
            existing_preview_url: '/uz/images/saved',
            existing_image_name: 'saved.webp',
            preview_url: '/uz/temp/a.webp',
        });

        assert.equal(question.existing_preview_url, '/uz/images/saved');
        assert.equal(question.existing_image_name, 'saved.webp');
    });
});

describe('a board cell upload the CDN has not finished', () => {
    const STILL_WORKING = { state: 'processing', previewUrl: '', message: '' };

    /**
     * The window is 15 s; a slower CDN leaves the slot to the save. The chosen file has to keep the
     * slot and its view and remove controls until the modal closes, and it must never be written
     * into the field the save reads, or a `blob:` url would reach a saved draft.
     */
    it('keeps the chosen file in the slot and out of the saved field', async () => {
        const { context, refs, rendered, released, vmState } = loadModalHandler({
            watched: STILL_WORKING,
            cell: { url: '', mediaId: '', persistedMediaId: '' },
        });

        await context.uploadImageFromModal();

        assert.equal(rendered.at(-1), 'blob:board/cell', 'the slot keeps a picture and its controls');
        assert.equal(refs.imageUrl.value, '', 'a blob url must not reach the field the save reads');
        assert.equal(refs.imageUrl.dataset.mediaId, 'uuid-NEW', 'the save decides on the id alone');
        assert.deepEqual(released, [], 'the preview outlives the poll');
        assert.ok(vmState.cellPreview, 'and is held for the modal to release');
    });

    it('releases the chosen file once the CDN answers ready', async () => {
        const { context, refs, released, vmState } = loadModalHandler({
            watched: { state: 'ready', previewUrl: 'https://cdn.test/f/new.webp', message: '' },
            cell: { url: '', mediaId: '', persistedMediaId: '' },
        });

        await context.uploadImageFromModal();

        assert.equal(refs.imageUrl.value, 'https://cdn.test/f/new.webp');
        assert.deepEqual(released, ['blob:board/cell']);
        assert.equal(vmState.cellPreview, null);
    });

    it('releases the chosen file when the CDN refuses it', async () => {
        const { context, released, vmState } = loadModalHandler({
            cell: { url: '/uz/temp/a.webp', mediaId: 'uuid-A', persistedMediaId: 'uuid-SAVED', existingPreviewUrl: '/uz/images/saved' },
        });

        await context.uploadImageFromModal();

        assert.deepEqual(released, ['blob:board/cell']);
        assert.equal(vmState.cellPreview, null);
    });
});

describe('closing the cell modal', () => {
    it('releases the chosen file the slot was holding', async () => {
        const { context, released, vmState } = loadModalHandler({
            watched: { state: 'processing', previewUrl: '', message: '' },
            cell: { url: '', mediaId: '', persistedMediaId: '' },
        });

        await context.uploadImageFromModal();
        assert.deepEqual(released, [], 'the preview outlives the poll');

        context.closeModal();

        assert.deepEqual(released, ['blob:board/cell'], 'and the modal is what releases it');
        assert.equal(vmState.cellPreview, null);
    });

    it('releases nothing when the slot was holding nothing', () => {
        const { context, released } = loadModalHandler();

        context.closeModal();

        assert.deepEqual(released, []);
    });

    it('takes the held upload with it when the cell was never saved', async () => {
        const { context, destroyed } = loadModalHandler({
            watched: { state: 'processing', previewUrl: '', message: '' },
            cell: { url: '', mediaId: '', persistedMediaId: '' },
        });

        await context.uploadImageFromModal();
        context.closeModal();

        assert.deepEqual(destroyed, ['uuid-NEW'], 'an upload no question references is not left behind');
    });
});

describe('the cell controls while the CDN is still working', () => {
    const STILL_WORKING = { state: 'processing', previewUrl: '', message: '' };

    it('opens what the slot is showing, not the field the save reads', async () => {
        const { context, refs } = loadModalHandler({ watched: STILL_WORKING, cell: { url: '', mediaId: '', persistedMediaId: '' } });

        await context.uploadImageFromModal();

        assert.equal(refs.imageUrl.value, '');
        assert.equal(context.heldCellPreviewUrl(), 'blob:board/cell', 'reading the saved field alone would open nothing');
    });

    it('opens the file it is showing, never the picture it replaced', async () => {
        const { context, refs, rendered } = loadModalHandler({
            watched: STILL_WORKING,
            cell: { url: '/uz/images/replaced', mediaId: 'uuid-A', persistedMediaId: 'uuid-SAVED', existingPreviewUrl: '/uz/images/replaced' },
        });

        await context.uploadImageFromModal();

        assert.equal(rendered.at(-1), 'blob:board/cell', 'the thumbnail shows the new file');
        assert.equal(refs.imageUrl.value, '', 'the replaced url must not stay in the saved field');
        assert.equal(context.heldCellPreviewUrl(), 'blob:board/cell', 'so the control cannot open the replaced picture');
    });

    it('says a saved cell with a held upload is still being checked', () => {
        const { context } = loadModalHandler({ cell: { url: '', mediaId: 'uuid-A' } });

        assert.equal(context.cellIsStillChecking(), true);
    });

    it('says nothing of the kind about a cell with a url or no upload', () => {
        assert.equal(loadModalHandler({ cell: { url: '/uz/images/x', mediaId: 'uuid-A' } }).context.cellIsStillChecking(), false);
        assert.equal(loadModalHandler({ cell: { url: '', mediaId: '' } }).context.cellIsStillChecking(), false);
    });

    it('releases the held file when the operator removes the picture', async () => {
        const { context, refs, released } = loadModalHandler({ watched: STILL_WORKING, cell: { url: '', mediaId: '', persistedMediaId: '' } });

        await context.uploadImageFromModal();
        context.clearCellImage();

        assert.deepEqual(released, ['blob:board/cell']);
        assert.equal(refs.imageUrl.dataset.mediaId, '');
    });
});
