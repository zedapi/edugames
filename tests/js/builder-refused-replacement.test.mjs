import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';
import * as errorReveal from '../../resources/js/lib/builder-error-reveal.js';

/**
 * A replacement the CDN refuses must leave the slot as it found it. Two mistakes are possible and
 * both lose a picture: running the operator's own remove action (the save then drops a picture
 * nobody asked to remove), or restoring a temporary upload the server has already purged (its uuid
 * fails `exists:media_assets,uuid` and its url renders broken).
 */

const groupingSource = readFileSync(new URL('../../resources/js/grouping-builder.js', import.meta.url), 'utf8');

const ticketsSource = (() => {
    const source = readFileSync(new URL('../../resources/js/tickets.js', import.meta.url), 'utf8');

    return source.slice(source.indexOf('let uidCounter'), source.indexOf('window.ticketsGame'));
})();

const REFUSAL = { state: 'blocked', previewUrl: '', message: 'Rasm qabul qilinmadi' };

// Two refusals, and which one it is decides whether the replaced upload still exists. The upload
// answers 422 before the server stores anything; the CDN reports the other one afterwards, by
// which time the replaced row has been purged.
const ACCEPTED = {
    ok: true,
    status: 202,
    json: async () => ({ data: { media_uuid: 'uuid-NEW', preview_url: '', original_name: 'new.webp', state: 'processing' } }),
};
const REFUSED_AT_UPLOAD = {
    ok: false,
    status: 422,
    json: async () => ({ message: 'Rasm qabul qilinmadi', errors: { image: ['Rasm qabul qilinmadi'] } }),
};

function baseContext({ watch, reply = ACCEPTED }) {
    const listeners = {};

    return {
        window: {
            location: { origin: 'https://edugames.test' },
            setTimeout: (callback) => {
                callback();

                return 0;
            },
            clearTimeout: () => {},
            addEventListener: (type, handler) => (listeners[type] ||= []).push(handler),
            dispatchEvent: () => {},
            edugamesWatchTemporaryImage: watch,
            crypto: globalThis.crypto,
            builderErrorReveal: errorReveal,
            HTMLFormElement: { prototype: { submit() {} } },
        },
        document: {
            documentElement: { lang: 'uz' },
            visibilityState: 'visible',
            querySelector: () => ({ content: 'csrf' }),
        },
        localStorage: {
            getItem: () => null,
            setItem: () => {},
            removeItem: () => {},
        },
        fetch: async () => reply,
        URL,
        Date,
        JSON,
        FormData: class {
            constructor() { this.entries = []; }
            append(name, value) { this.entries.push([name, value]); }
        },
        File: class {},
        CustomEvent: class { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } },
    };
}

const imageFile = { name: 'new.webp', size: 2048, type: 'image/webp' };
const fileEvent = () => ({ target: { files: [imageFile], value: 'c:/new.webp' } });

function loadGrouping(reply = ACCEPTED, config = {}) {
    const context = baseContext({ watch: async () => REFUSAL, reply });
    vm.runInNewContext(groupingSource, context);

    return context.window.groupingBuilder({
        imageUploadUrl: '/uz/games/questions/image/upload',
        coverUploadUrl: '/uz/games/cover/image/upload',
        mediaStateUrlTemplate: '/uz/games/temp-media/__MEDIA__/state',
        labels: { uploadFailed: 'Yuklash muvaffaqiyatsiz', imageProcessing: 'Tekshirilmoqda' },
        ...config,
    });
}

function loadTickets(reply = ACCEPTED) {
    const context = baseContext({ watch: async () => REFUSAL, reply });
    vm.runInNewContext(ticketsSource, context);

    return context.window.ticketsBuilder({
        imageUploadUrl: '/uz/games/questions/image/upload',
        mediaStateUrlTemplate: '/uz/games/temp-media/__MEDIA__/state',
        labels: { uploadFailed: 'Yuklash muvaffaqiyatsiz', imageProcessing: 'Tekshirilmoqda' },
    });
}

describe('a refused replacement in the grouping builder', () => {
    it('keeps the saved picture and never sets the remove flag', async () => {
        const builder = loadGrouping();
        const target = { url: '/uz/images/saved', nameOfFile: 'saved.webp', remove: false, tempId: '', mediaId: '', temporary: false };

        await builder.upload(fileEvent(), target, 'element');

        assert.equal(target.remove, false, 'the remove flag must not be set by a refusal');
        assert.equal(target.url, '/uz/images/saved');
        assert.equal(target.nameOfFile, 'saved.webp');
        assert.equal(target.tempId, '');
        assert.ok(String(target.error || '') !== '');
        assert.equal(target.processing, false);
    });

    it('leaves no purged temporary id or url behind when the replaced upload was temporary', async () => {
        const builder = loadGrouping();
        const target = { url: '/uz/temp/A.webp', nameOfFile: 'a.webp', remove: false, tempId: 'uuid-A', mediaId: '', temporary: false };

        await builder.upload(fileEvent(), target, 'element');

        assert.equal(target.tempId, '', 'the purged uuid must not be restored');
        assert.equal(target.url, '', 'the purged url must not be restored');
        assert.equal(target.remove, false);
    });
});

describe('a refused replacement in the tickets builder', () => {
    it('keeps the saved picture and never sets the remove flag', async () => {
        const builder = loadTickets();
        const question = { imageUrl: '/uz/images/saved', imageName: 'saved.webp', tempMediaUuid: '', removeImage: false };

        await builder.uploadQuestionImage(fileEvent(), question);

        assert.equal(question.removeImage, false, 'the remove flag must not be set by a refusal');
        assert.equal(question.imageUrl, '/uz/images/saved');
        assert.equal(question.imageName, 'saved.webp');
        assert.equal(question.tempMediaUuid, '');
        assert.ok(String(question.imageError || '') !== '');
        assert.equal(question.imageProcessing, false);
    });

    it('leaves no purged temporary uuid or url behind when the replaced upload was temporary', async () => {
        const builder = loadTickets();
        const question = { imageUrl: '/uz/temp/A.webp', imageName: 'a.webp', tempMediaUuid: 'uuid-A', removeImage: false };

        await builder.uploadQuestionImage(fileEvent(), question);

        assert.equal(question.tempMediaUuid, '', 'the purged uuid must not be restored');
        assert.equal(question.imageUrl, '', 'the purged url must not be restored');
        assert.equal(question.removeImage, false);
    });
});

describe('a refusal the upload itself answers (422)', () => {
    it('keeps the temporary upload the grouping slot already had, because the server stored nothing', async () => {
        const builder = loadGrouping(REFUSED_AT_UPLOAD);
        const target = { url: '/uz/temp/A.webp', nameOfFile: 'a.webp', remove: false, tempId: 'uuid-A', mediaId: '', temporary: false, existingUrl: '', existingName: '' };

        await builder.upload(fileEvent(), target, 'element');

        assert.equal(target.tempId, 'uuid-A', 'a 422 means the replaced upload is still alive');
        assert.equal(target.url, '/uz/temp/A.webp');
        assert.equal(target.remove, false);
    });

    it('keeps the temporary upload the tickets slot already had', async () => {
        const builder = loadTickets(REFUSED_AT_UPLOAD);
        const question = { imageUrl: '/uz/temp/A.webp', imageName: 'a.webp', tempMediaUuid: 'uuid-A', removeImage: false, existingImageUrl: '' };

        await builder.uploadQuestionImage(fileEvent(), question);

        assert.equal(question.tempMediaUuid, 'uuid-A', 'a 422 means the replaced upload is still alive');
        assert.equal(question.imageUrl, '/uz/temp/A.webp');
        assert.equal(question.removeImage, false);
    });
});

describe('a refusal after the server accepted the upload', () => {
    it('falls back to the saved picture the grouping save will keep', async () => {
        const builder = loadGrouping();
        const target = { url: '/uz/temp/A.webp', nameOfFile: 'a.webp', remove: false, tempId: 'uuid-A', mediaId: '', temporary: false, existingUrl: '/uz/images/saved', existingName: 'saved.webp' };

        await builder.upload(fileEvent(), target, 'element');

        assert.equal(target.tempId, '', 'the purged uuid must not be restored');
        assert.equal(target.url, '/uz/images/saved', 'the slot shows what the save keeps');
        assert.equal(target.nameOfFile, 'saved.webp');
        assert.equal(target.remove, false);
    });

    it('falls back to the saved picture the tickets save will keep', async () => {
        const builder = loadTickets();
        const question = { imageUrl: '/uz/temp/A.webp', imageName: 'a.webp', tempMediaUuid: 'uuid-A', removeImage: false, existingImageUrl: '/uz/images/saved' };

        await builder.uploadQuestionImage(fileEvent(), question);

        assert.equal(question.tempMediaUuid, '', 'the purged uuid must not be restored');
        assert.equal(question.imageUrl, '/uz/images/saved', 'the slot shows what the save keeps');
        assert.equal(question.removeImage, false);
    });
});

describe('a refused cover replacement in the grouping builder', () => {
    it('falls back to the saved cover the save will keep', async () => {
        const builder = loadGrouping();
        const cover = {
            mediaId: 'uuid-A',
            existingId: 'uuid-SAVED',
            existingUrl: '/uz/images/saved-cover',
            existingName: 'cover.webp',
            url: '/uz/temp/a.webp',
            nameOfFile: 'a.webp',
            temporary: true,
            remove: false,
        };

        await builder.upload(fileEvent(), cover, 'cover');

        assert.equal(cover.mediaId, '', 'the purged uuid must not be restored');
        assert.equal(cover.url, '/uz/images/saved-cover', 'the slot shows what the save keeps');
        assert.equal(cover.nameOfFile, 'cover.webp');
        assert.equal(cover.remove, false);
    });

    it('can name the saved cover the page was opened with', () => {
        const builder = loadGrouping(ACCEPTED, {
            initial: {
                metadata: {
                    existing_cover_media_uuid: '99999999-9999-4999-8999-999999999999',
                    cover_url: '/uz/images/saved-cover',
                    cover_name: 'cover.webp',
                },
            },
        });

        builder.$nextTick = (callback) => callback?.();
        builder.$refs = {};
        builder.init();

        assert.equal(builder.cover.existingUrl, '/uz/images/saved-cover');
        assert.equal(builder.cover.existingName, 'cover.webp');
    });

    it('reads the saved cover url the page named, even with a temporary cover in the slot', () => {
        const builder = loadGrouping(ACCEPTED, {
            initial: {
                metadata: {
                    cover_media_uuid: '88888888-8888-4888-8888-888888888888',
                    existing_cover_media_uuid: '99999999-9999-4999-8999-999999999999',
                    cover_url: '/uz/temp/a.webp',
                    cover_name: 'a.webp',
                    existing_cover_url: '/uz/images/saved-cover',
                    existing_cover_name: 'saved-cover.webp',
                },
            },
        });

        builder.$nextTick = (callback) => callback?.();
        builder.$refs = {};
        builder.init();

        assert.equal(builder.cover.existingUrl, '/uz/images/saved-cover');
        assert.equal(builder.cover.existingName, 'saved-cover.webp');
    });

    it('does not call a temporary cover url the saved one', () => {
        const builder = loadGrouping(ACCEPTED, {
            initial: {
                metadata: {
                    cover_media_uuid: '88888888-8888-4888-8888-888888888888',
                    cover_url: '/uz/temp/a.webp',
                    cover_name: 'a.webp',
                },
            },
        });

        builder.$nextTick = (callback) => callback?.();
        builder.$refs = {};
        builder.init();

        assert.equal(builder.cover.existingUrl, '');
        assert.equal(builder.cover.existingName, '');
    });
});

describe('what a refused tickets replacement shows beside the picture', () => {
    it('names the saved picture it fell back to', async () => {
        const builder = loadTickets();
        const question = {
            imageUrl: '/uz/temp/A.webp',
            imageName: 'a.webp',
            tempMediaUuid: 'uuid-A',
            removeImage: false,
            existingImageUrl: '/uz/images/saved',
            existingImageName: 'saved.webp',
        };

        await builder.uploadQuestionImage(fileEvent(), question);

        assert.equal(question.imageUrl, '/uz/images/saved');
        assert.equal(question.imageName, 'saved.webp', 'a picture with no name reads as a broken slot');
    });
});

describe('what a replayed grouping slot calls its saved picture', () => {
    const builderWith = (initial) => {
        const builder = loadGrouping(ACCEPTED, { initial });
        builder.$nextTick = (callback) => callback?.();
        builder.$refs = {};
        builder.init();

        return builder;
    };

    it('reads the saved url the server named for a group and an element', () => {
        const builder = builderWith({
            groups: [{
                key: 'a',
                name: 'A',
                temp_background_uuid: '77777777-7777-4777-8777-777777777777',
                background_url: '/uz/temp/group.webp',
                background_name: 'group.webp',
                existing_background_url: '/uz/images/saved-group',
                existing_background_name: 'saved-group.webp',
            }],
            elements: [{
                group_key: 'a',
                type: 'image',
                temp_image_uuid: '66666666-6666-4666-8666-666666666666',
                image_url: '/uz/temp/element.webp',
                image_name: 'element.webp',
                existing_image_url: '/uz/images/saved-element',
                existing_image_name: 'saved-element.webp',
            }],
        });

        assert.equal(builder.groups[0].existingUrl, '/uz/images/saved-group');
        assert.equal(builder.groups[0].existingName, 'saved-group.webp');
        assert.equal(builder.elements[0].existingUrl, '/uz/images/saved-element');
        assert.equal(builder.elements[0].existingName, 'saved-element.webp');
    });

    it('does not take a temporary upload url as the saved one', () => {
        const builder = builderWith({
            groups: [{
                key: 'a',
                name: 'A',
                temp_background_uuid: '77777777-7777-4777-8777-777777777777',
                background_url: '/uz/temp/group.webp',
                background_name: 'group.webp',
            }],
            elements: [{
                group_key: 'a',
                type: 'image',
                temp_image_uuid: '66666666-6666-4666-8666-666666666666',
                image_url: '/uz/temp/element.webp',
                image_name: 'element.webp',
            }],
        });

        assert.equal(builder.groups[0].existingUrl, '');
        assert.equal(builder.elements[0].existingUrl, '');
    });
});

describe('what a replayed tickets question calls its saved picture', () => {
    it('reads the saved url and name the server named', () => {
        const builder = loadTickets();
        const question = builder.makeQuestion({
            temp_image_uuid: 'uuid-A',
            imagePreviewUrl: '/uz/temp/a.webp',
            imageName: 'a.webp',
            existingImagePreviewUrl: '/uz/images/saved',
            existingImageName: 'saved.webp',
        });

        assert.equal(question.existingImageUrl, '/uz/images/saved');
        assert.equal(question.existingImageName, 'saved.webp');
        assert.equal(question.imageUrl, '/uz/temp/a.webp');
    });

    it('does not take a temporary upload url or name as the saved one', () => {
        const builder = loadTickets();
        const question = builder.makeQuestion({
            temp_image_uuid: 'uuid-A',
            imagePreviewUrl: '/uz/temp/a.webp',
            imageName: 'a.webp',
        });

        assert.equal(question.existingImageUrl, '');
        assert.equal(question.existingImageName, '');
    });

    it('lends its own url and name when no temporary upload sits over them', () => {
        const builder = loadTickets();
        const question = builder.makeQuestion({
            existing_media_uuid: 'uuid-SAVED',
            imagePreviewUrl: '/uz/images/saved',
            imageName: 'saved.webp',
        });

        assert.equal(question.existingImageUrl, '/uz/images/saved');
        assert.equal(question.existingImageName, 'saved.webp');
    });
});
