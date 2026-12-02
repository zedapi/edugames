import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { TRUE_FALSE_HEIGHT_CAPS, heightCappedSizes } from '../../resources/js/lib/image-sizes.js';

describe('heightCappedSizes', () => {
    it('sizes a landscape image by its height cap at every breakpoint', () => {
        assert.equal(
            heightCappedSizes(1600, 1200, TRUE_FALSE_HEIGHT_CAPS),
            '(max-width: 480px) min(92vw, 267px), (max-width: 640px) min(92vw, 293px), min(92vw, 373px)',
        );
    });

    it('never declares a slot wider than the image itself', () => {
        assert.equal(
            heightCappedSizes(300, 200, TRUE_FALSE_HEIGHT_CAPS),
            '(max-width: 480px) min(92vw, 300px), (max-width: 640px) min(92vw, 300px), min(92vw, 300px)',
        );
    });

    it('gives no sizes without both dimensions', () => {
        assert.equal(heightCappedSizes(0, 600, TRUE_FALSE_HEIGHT_CAPS), '');
        assert.equal(heightCappedSizes(800, undefined, TRUE_FALSE_HEIGHT_CAPS), '');
    });
});
