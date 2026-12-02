import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { refusedCoverState, savedImageFallback } from '../../resources/js/lib/saved-image-fallback.js';

/**
 * The board builder runs as an IIFE against a live document, so the two decisions a refusal turns
 * on live here instead: which url is the saved picture, and what the cover slot keeps once the
 * replaced upload has been purged.
 */

describe('savedImageFallback', () => {
    it('does not let a slot holding a temporary upload lend its own url as the saved one', () => {
        const saved = savedImageFallback(
            { temporaryId: 'uuid-TEMP', url: '/uz/temp/a.webp', name: 'a.webp' },
            { url: '', name: '' },
        );

        assert.deepEqual(saved, { url: '', name: '' });
    });

    it('lets a slot with no temporary upload lend its own url and name', () => {
        const saved = savedImageFallback(
            { temporaryId: '', url: '/uz/images/saved.webp', name: 'saved.webp' },
            { url: '', name: '' },
        );

        assert.deepEqual(saved, { url: '/uz/images/saved.webp', name: 'saved.webp' });
    });

    it('prefers the saved url the server named, whatever sits in the slot', () => {
        const saved = savedImageFallback(
            { temporaryId: 'uuid-TEMP', url: '/uz/temp/a.webp', name: 'a.webp' },
            { url: '/uz/images/saved.webp', name: 'saved.webp' },
        );

        assert.deepEqual(saved, { url: '/uz/images/saved.webp', name: 'saved.webp' });
    });

    it('answers empty strings for a slot it is told nothing about', () => {
        assert.deepEqual(savedImageFallback(), { url: '', name: '' });
        assert.deepEqual(savedImageFallback({}, {}), { url: '', name: '' });
    });
});

describe('refusedCoverState', () => {
    const saved = { previewUrl: '/uz/images/cover.webp', name: 'cover.webp' };

    it('drops the purged temporary id and shows the saved cover the save will keep', () => {
        const state = refusedCoverState(
            { mediaId: 'uuid-A', existingMediaId: 'uuid-SAVED', remove: '0', previewUrl: '/uz/temp/a.webp', name: 'a.webp', hidden: false },
            saved,
        );

        assert.equal(state.mediaId, '', 'the purged uuid must not be restored');
        assert.equal(state.previewUrl, '/uz/images/cover.webp');
        assert.equal(state.name, 'cover.webp');
        assert.equal(state.existingMediaId, 'uuid-SAVED', 'the saved cover is still the one being replaced');
        assert.equal(state.remove, '0', 'a refusal must not set the remove flag');
    });

    it('restores a slot that held no temporary upload exactly as it found it', () => {
        const previous = { mediaId: '', existingMediaId: 'uuid-SAVED', remove: '0', previewUrl: '/uz/images/cover.webp', name: 'cover.webp', hidden: false };

        assert.deepEqual(refusedCoverState(previous, { previewUrl: '/uz/images/other.webp', name: 'other.webp' }), previous);
    });

    it('keeps the slot empty when the operator had already asked for the cover to go', () => {
        const state = refusedCoverState(
            { mediaId: 'uuid-A', existingMediaId: 'uuid-SAVED', remove: '1', previewUrl: '/uz/temp/a.webp', name: 'a.webp', hidden: false },
            saved,
        );

        assert.equal(state.mediaId, '');
        assert.equal(state.previewUrl, '', 'the save is removing the cover, so nothing stands in for it');
        assert.equal(state.name, '');
        assert.equal(state.remove, '1', 'the remove flag is the operators, not the refusals');
    });

    it('answers an empty slot when the page can name no saved cover', () => {
        const state = refusedCoverState({ mediaId: 'uuid-A', remove: '0', previewUrl: '/uz/temp/a.webp', name: 'a.webp' }, {});

        assert.equal(state.mediaId, '');
        assert.equal(state.previewUrl, '');
        assert.equal(state.name, '');
    });

    it('survives being handed nothing at all', () => {
        assert.deepEqual(refusedCoverState(null), {});
        assert.deepEqual(refusedCoverState(undefined, undefined), {});
    });
});
