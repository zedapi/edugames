import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { MAX_LEVEL, PLAYER_BONUS_MS, PLAYER_TIME_MS, extendPlayerTime, fitGridSide, nextLevel } from '../../resources/free-games/colors/core.js';
import { rankPanels } from '../../resources/free-games/shared/game-core.js';
import { isSmallScreen, normalizeSelection } from '../../resources/free-games/colors/multiplayer-settings.js';

const panel = (name, score, level, wrongTaps) => ({ name, score, level, wrongTaps });

describe('colors multiplayer ranking', () => {
    it('puts the highest score first and names one winner', () => {
        const result = rankPanels([panel('A', 30, 4, 0), panel('B', 60, 7, 2), panel('C', 10, 2, 0)]);

        assert.deepEqual(result.ranked.map((entry) => [entry.panel.name, entry.place]), [['B', 1], ['A', 2], ['C', 3]]);
        assert.equal(result.draw, false);
        assert.deepEqual(result.winners.map((item) => item.name), ['B']);
    });

    it('breaks a score tie by the higher level', () => {
        const result = rankPanels([panel('A', 50, 5, 0), panel('B', 50, 6, 3)]);

        assert.deepEqual(result.ranked.map((entry) => entry.panel.name), ['B', 'A']);
        assert.equal(result.draw, false);
    });

    it('breaks a level tie by fewer wrong taps', () => {
        const result = rankPanels([panel('A', 50, 6, 4), panel('B', 50, 6, 1)]);

        assert.deepEqual(result.ranked.map((entry) => entry.panel.name), ['B', 'A']);
        assert.equal(result.draw, false);
    });

    it('reports a true draw and gives the tied panels one place', () => {
        const result = rankPanels([panel('A', 50, 6, 2), panel('B', 50, 6, 2), panel('C', 20, 3, 0)]);

        assert.equal(result.draw, true);
        assert.deepEqual(result.winners.map((item) => item.name), ['A', 'B']);
        assert.deepEqual(result.ranked.map((entry) => entry.place), [1, 1, 3]);
    });

    it('does not reorder or mutate the input', () => {
        const input = [panel('A', 10, 1, 0), panel('B', 20, 2, 0)];

        rankPanels(input);

        assert.deepEqual(input.map((item) => item.name), ['A', 'B']);
    });
});

const FLOOR = 40;
const tileOf = (box, inset, gap, side) => (box - inset - (side - 1) * gap) / side;

describe('colors multiplayer tile floor', () => {
    it('takes the level side while a rendered tile stays at 40px or more', () => {
        assert.equal(fitGridSide(1, 0, 300, { inset: 12, gap: 4 }), 2);
        assert.equal(fitGridSide(14, 8, 460, { inset: 12, gap: 4 }), 9);
    });

    it('chooses a side whose rendered tile is at least 40px for a 200px board with 6px padding and 4px gap', () => {
        const side = fitGridSide(6, 4, 200, { inset: 12, gap: 4 });

        assert.equal(side, 4);
        assert.ok(tileOf(200, 12, 4, side) >= FLOOR);
        assert.ok(tileOf(200, 12, 4, 5) < FLOOR);
    });

    it('keeps the previous side when the next one would push a rendered tile under 40px', () => {
        assert.equal(fitGridSide(14, 4, 200, { inset: 12, gap: 4 }), 4);
        assert.equal(fitGridSide(10, 5, 232, { inset: 12, gap: 4 }), 5);
        assert.equal(fitGridSide(10, 5, 276, { inset: 12, gap: 4 }), 5);
        assert.equal(fitGridSide(10, 6, 276, { inset: 12, gap: 4 }), 6);
    });

    it('never grows past what the box allows after it shrinks', () => {
        assert.equal(fitGridSide(14, 9, 200, { inset: 12, gap: 4 }), 4);
        assert.equal(fitGridSide(14, 9, 60, { inset: 12, gap: 4 }), 2);
    });

    it('draws the level side when the box is not measurable yet', () => {
        assert.equal(fitGridSide(6, 0, 0, { inset: 12, gap: 4 }), 5);
    });
});

describe('colors multiplayer settings', () => {
    it('treats a screen under 640 wide or 480 high as small', () => {
        assert.equal(isSmallScreen(639, 900), true);
        assert.equal(isSmallScreen(1200, 479), true);
        assert.equal(isSmallScreen(640, 480), false);
    });

    it('falls back to single player, 2 minutes and empty names for bad stored data', () => {
        assert.deepEqual(normalizeSelection({ count: 9, minutes: 4, names: [1, 'x'.repeat(30)] }), {
            count: 1,
            minutes: 2,
            names: ['', 'x'.repeat(20), '', ''],
        });
        assert.deepEqual(normalizeSelection({ count: '3', minutes: 5, names: ['A', 'B'] }), {
            count: 3,
            minutes: 5,
            names: ['A', 'B', '', ''],
        });
    });
});

describe('colors multiplayer level cap', () => {
    it('raises the level by one below the cap', () => {
        assert.equal(nextLevel(1), 2);
        assert.equal(nextLevel(28), 29);
    });

    it('stops at level 30 and never shows a higher one', () => {
        assert.equal(MAX_LEVEL, 30);
        assert.equal(nextLevel(29), 30);
        assert.equal(nextLevel(30), 30);
        assert.equal(nextLevel(47), 30);
    });
});

describe('colors multiplayer player clock', () => {
    it('adds the bonus to what is left of the player clock', () => {
        assert.equal(extendPlayerTime(9000, PLAYER_BONUS_MS), 11000);
    });

    it('never carries a player past the round ceiling', () => {
        assert.equal(extendPlayerTime(PLAYER_TIME_MS - 500, PLAYER_BONUS_MS), PLAYER_TIME_MS);
        assert.equal(extendPlayerTime(PLAYER_TIME_MS, PLAYER_BONUS_MS), PLAYER_TIME_MS);
    });

    it('keeps a spent clock at zero instead of reviving it with a bonus', () => {
        assert.equal(extendPlayerTime(-4000, PLAYER_BONUS_MS), 0);
    });
});
