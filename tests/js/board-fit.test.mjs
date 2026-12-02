import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { BOARD_FIT_DEFAULTS, resolveBoardFit, resolveZoomState } from '../../resources/js/lib/board-fit.js';

const WIDE = { availWidth: 1224, availHeight: 700, gapX: 17.6, gapY: 17.6, cardRatio: 1 };

describe('resolveBoardFit', () => {
    it('fits a twenty-pair board into both axes of a laptop viewport', () => {
        const fit = resolveBoardFit({ cardCount: 40, ...WIDE });

        assert.equal(fit.fits, true);
        assert.ok(fit.boardWidth <= WIDE.availWidth, `${fit.boardWidth} > ${WIDE.availWidth}`);
        assert.ok(fit.boardHeight <= WIDE.availHeight, `${fit.boardHeight} > ${WIDE.availHeight}`);
        assert.equal(fit.columns * fit.rows >= 40, true);
    });

    it('never lets the zoom ceiling grow a board past the box it was fitted to', () => {
        for (const cardCount of [8, 12, 20, 30, 40, 60]) {
            for (const availHeight of [420, 700, 900]) {
                const fit = resolveBoardFit({ cardCount, ...WIDE, availHeight });
                const scale = fit.maxZoomPercent / 100;

                if (!fit.fits) {
                    // The card floor beat the box: the board overflows and the shell scrolls,
                    // so the one thing the ceiling must not do is make it worse.
                    assert.equal(fit.maxZoomPercent, 100, `${cardCount}@${availHeight} raised the ceiling over an overflowing board`);

                    continue;
                }

                assert.ok(
                    fit.boardWidth * scale <= WIDE.availWidth + 0.5,
                    `width ${cardCount}@${availHeight}: ${fit.boardWidth * scale} > ${WIDE.availWidth}`,
                );
                assert.ok(
                    fit.boardHeight * scale <= availHeight + 0.5,
                    `height ${cardCount}@${availHeight}: ${fit.boardHeight * scale} > ${availHeight}`,
                );
            }
        }
    });

    it('reports a board the card floor pushed past its box rather than claiming a fit', () => {
        const fit = resolveBoardFit({ cardCount: 40, availWidth: 500, availHeight: 300, gapX: 17.6, gapY: 17.6, cardRatio: 1 });

        assert.equal(fit.fits, false);
        assert.equal(fit.cardSize, BOARD_FIT_DEFAULTS.minCardPx);
        assert.equal(fit.maxZoomPercent, 100);
    });

    it('keeps a board the floor pushed past its box inside the width, so only one axis scrolls', () => {
        for (const minCardPx of [BOARD_FIT_DEFAULTS.minCardPx, BOARD_FIT_DEFAULTS.minTextCardPx]) {
            for (const availWidth of [500, 760, 1000, 1225]) {
                const fit = resolveBoardFit({ cardCount: 40, availWidth, availHeight: 300, gapX: 16, gapY: 16, cardRatio: 1, minCardPx });

                assert.ok(
                    fit.boardWidth <= availWidth + 0.5,
                    `${minCardPx}@${availWidth}: board ${fit.boardWidth} is wider than its box`,
                );
            }
        }
    });

    it('shapes the board like the box it is drawn in rather than its transpose', () => {
        const wide = resolveBoardFit({ cardCount: 8, availWidth: 1411, availHeight: 852, gapX: 17.6, gapY: 17.6, cardRatio: 1 });
        const tall = resolveBoardFit({ cardCount: 8, availWidth: 852, availHeight: 1411, gapX: 17.6, gapY: 17.6, cardRatio: 1 });

        assert.ok(wide.columns > wide.rows, `wide box took ${wide.columns}x${wide.rows}`);
        assert.ok(tall.rows > tall.columns, `tall box took ${tall.columns}x${tall.rows}`);
        assert.ok(wide.maxZoomPercent > 100, 'a board that fills a quarter of its box kept no zoom headroom');
    });

    it('answers a box shorter than its own gaps with the shallowest board, not the narrowest', () => {
        const fit = resolveBoardFit({ cardCount: 40, availWidth: 1224, availHeight: 40, gapX: 17.6, gapY: 17.6, cardRatio: 1 });

        assert.ok(fit.columns >= 10, `took ${fit.columns} columns`);
        assert.ok(fit.rows <= 4, `took ${fit.rows} rows`);
    });

    it('carries a larger card floor for a deck whose cards hold words', () => {
        const text = resolveBoardFit({ cardCount: 40, ...WIDE, minCardPx: BOARD_FIT_DEFAULTS.minTextCardPx });

        assert.ok(text.cardSize >= BOARD_FIT_DEFAULTS.minTextCardPx, `card ${text.cardSize}`);
    });
});

describe('resolveZoomState', () => {
    it('keeps a stored preference whole and hands back what the ceiling allows', () => {
        const tight = resolveZoomState({ preference: 130, maxZoomPercent: 100, scalable: true });
        const roomy = resolveZoomState({ preference: 130, maxZoomPercent: 140, scalable: true });

        assert.equal(tight.zoom, 100);
        assert.equal(tight.canZoomIn, false);
        assert.equal(roomy.zoom, 130);
        assert.equal(roomy.canZoomIn, true);
    });

    it('offers no step at all where the board is not scaled', () => {
        const state = resolveZoomState({ preference: 80, maxZoomPercent: 100, scalable: false });

        assert.equal(state.zoom, 100);
        assert.equal(state.canZoomIn, false);
        assert.equal(state.canZoomOut, false);
    });

    it('still lets a reader zoom out of a board that fills its box', () => {
        const state = resolveZoomState({ preference: 100, maxZoomPercent: 100, scalable: true });

        assert.equal(state.canZoomOut, true);
        assert.equal(state.canZoomIn, false);
    });

    it('leaves zoom headroom only where the fit did not use the whole box', () => {
        const tight = resolveBoardFit({ cardCount: 40, ...WIDE });
        const roomy = resolveBoardFit({ cardCount: 12, ...WIDE });

        assert.equal(tight.maxZoomPercent, 100);
        assert.ok(roomy.maxZoomPercent > 100, `${roomy.maxZoomPercent} is not above 100`);
        assert.ok(roomy.maxZoomPercent <= BOARD_FIT_DEFAULTS.maxZoomPercent);
    });

    it('takes more columns on a wide viewport than on a narrow one', () => {
        const wide = resolveBoardFit({ cardCount: 40, ...WIDE });
        const narrow = resolveBoardFit({ cardCount: 40, ...WIDE, availWidth: 600 });

        assert.ok(wide.columns > narrow.columns, `${wide.columns} is not above ${narrow.columns}`);
    });

    it('stops growing a small board at the card ceiling instead of filling the screen', () => {
        const fit = resolveBoardFit({ cardCount: 4, ...WIDE });

        assert.equal(fit.cardSize, BOARD_FIT_DEFAULTS.maxCardPx);
    });

    it('prefers a column count that strands no card when the card size is close', () => {
        const fit = resolveBoardFit({ cardCount: 12, ...WIDE, availHeight: 420 });

        assert.equal(12 % fit.columns, 0);
    });

    it('reads the card ratio rather than assuming a square', () => {
        const square = resolveBoardFit({ cardCount: 12, ...WIDE });
        const landscape = resolveBoardFit({ cardCount: 12, ...WIDE, cardRatio: 1.6 });

        assert.ok(landscape.boardHeight < square.boardHeight, `${landscape.boardHeight} is not below ${square.boardHeight}`);
        assert.ok(Math.abs(landscape.boardHeight - ((landscape.cardSize / 1.6) * landscape.rows + 17.6 * (landscape.rows - 1))) < 0.001);
    });

    it('returns a usable board when the viewport has not been measured yet', () => {
        const fit = resolveBoardFit({ cardCount: 20, availWidth: 0, availHeight: 0, gapX: 0, gapY: 0, cardRatio: 1 });

        assert.ok(Number.isFinite(fit.boardWidth) && fit.boardWidth > 0);
        assert.ok(Number.isFinite(fit.boardHeight) && fit.boardHeight > 0);
        assert.equal(fit.cardSize, BOARD_FIT_DEFAULTS.minCardPx);
        assert.equal(fit.maxZoomPercent, 100);
    });
});
