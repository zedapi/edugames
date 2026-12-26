import assert from 'node:assert/strict';
import { afterEach, beforeEach, describe, it } from 'node:test';

import { MAX_LEVEL, PLAYER_BONUS_MS, PLAYER_TIME_MS, extendPlayerTime, fitGridSide, nextLevel } from '../../resources/free-games/colors/core.js';
import { startMultiplayerSession } from '../../resources/free-games/colors/multiplayer.js';
import { rankPanels } from '../../resources/free-games/shared/game-core.js';
import { FakeElement, clock, installPage, press, release, resizeTo, resized, restorePage, tickTo } from './support/match-page.mjs';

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

describe('colors multiplayer session', () => {
    beforeEach(installPage);
    afterEach(restorePage);

    function boot({ count = 2, minutes = 2, size = [1366, 641], names = ['', '', '', ''], isNameBlocked = () => false } = {}) {
        const stage = new FakeElement('div');
        resizeTo(stage, size);
        const clockPill = new FakeElement('span');
        clockPill.append(new FakeElement('strong'));
        const opened = [];
        const session = startMultiplayerSession({
            stage,
            clockPill,
            topScores: new FakeElement('ul'),
            resultUi: { open: ({ tone, title }) => opened.push([tone, title]) },
            stopUi: { closeModal: () => {} },
            resultList: new FakeElement('ol'),
            selection: { count, minutes, names },
            i18n: { mpWinner: ':name wins', mpDraw: 'Draw', mpWrong: 'Wrong', mpTimeUp: 'Time up' },
            title: '',
            defaultNames: ['P1', 'P2', 'P3', 'P4'],
            isNameBlocked,
        });
        const panels = session.getPanels();
        const board = (item) => stage.querySelectorAll('.match-board')[item.id];
        const tap = (item, right) => {
            press(board(item), right ? item.oddTile : board(item).children.find((tile) => tile !== item.oddTile), item.id);
            release(item.id);
        };

        return {
            stage, session, opened, panels, board, tap,
            note: (item) => stage.querySelectorAll('.match-panel__note')[item.id],
            leftOf: (item) => item.timeDeadline - clock,
            climb(item, levels) {
                for (let level = 0; level < levels; level += 1) {
                    tap(item, true);
                    tickTo(clock + 250);
                }
            },
        };
    }

    it('scores the odd tile once and deals the next level after a beat', () => {
        const { panels: [one, two], board, tap } = boot();
        const first = board(one).children[0];
        tap(one, true);
        tap(one, true);

        assert.deepEqual([one.score, one.level, two.score, two.level], [10, 2, 0, 1]);
        tickTo(249);
        assert.equal(board(one).children[0], first);
        tickTo(250);
        assert.notEqual(board(one).children[0], first);
    });

    it('holds a wrong press for a second and a half and nobody else', () => {
        const { panels: [one, two], tap, note } = boot();
        tap(one, false);
        assert.equal(one.wrongTaps, 1);
        assert.equal(note(one).children[0].textContent, 'Wrong');

        tickTo(1499);
        tap(one, true);
        tap(two, true);
        assert.deepEqual([one.score, two.score], [0, 10]);
        tickTo(1500);
        assert.equal(note(one).hidden, true);
        tap(one, true);
        assert.equal(one.score, 10);
    });

    it('gives two seconds for a right tile and never more than twenty in all', () => {
        const { panels: [one], tap, leftOf } = boot();
        tickTo(1000);
        tap(one, true);
        assert.equal(leftOf(one), PLAYER_TIME_MS);
        tickTo(10_000);
        const left = leftOf(one);
        tap(one, true);
        assert.equal(leftOf(one), left + PLAYER_BONUS_MS);
    });

    it('retires a player whose time is spent while the others play on', () => {
        const { panels: [one, two], tap, note, opened } = boot();
        tickTo(10_000);
        tap(two, true);
        tickTo(20_200);

        assert.deepEqual([one.out, two.out], [true, false]);
        assert.equal(note(one).children[0].textContent, 'Time up');
        tap(one, true);
        tap(two, true);
        assert.deepEqual([one.score, two.score], [0, 20]);
        assert.deepEqual(opened, []);
    });

    it('ends when nobody has time left, long before the clock of the match', () => {
        const { panels: [one], tap, opened } = boot();
        tap(one, true);
        tickTo(20_400);

        assert.deepEqual(opened, [['won', 'P1 wins']]);
        assert.ok(clock < 120_000);
    });

    it('names the second player when the second player wins', () => {
        const { panels: [, two], tap, opened } = boot({ names: ['Ada', 'Bek', '', ''] });
        tap(two, true);
        tickTo(20_400);

        assert.deepEqual(opened, [['won', 'Bek wins']]);
    });

    it('puts the usual name in the place of a blocked one, on the boards and in the end window', () => {
        const { panels, stage, tap, opened } = boot({ names: ['bad', ' Bek ', '', ''], isNameBlocked: (name) => name === 'bad' });
        assert.deepEqual(panels.map(({ name }) => name), ['P1', 'Bek']);
        assert.deepEqual(stage.querySelectorAll('.match-panel__name').map((node) => node.textContent), ['P1', 'Bek']);
        tap(panels[0], true);
        tickTo(20_400);

        assert.deepEqual(opened, [['won', 'P1 wins']]);
    });

    it('hears a pointer released or cancelled anywhere, until the match ends or is left', () => {
        const heard = () => ['pointerup', 'pointercancel'].map((type) => window.listeners[type]?.length ?? 0);

        for (const leave of [({ session }) => session.destroy(), () => tickTo(clock + 20_400)]) {
            const match = boot();
            const [one] = match.panels;

            for (const [index, type] of ['pointerup', 'pointercancel'].entries()) {
                press(match.board(one), one.oddTile);
                assert.equal(one.score, (index + 1) * 10);
                release(1, type);
                tickTo(clock + 250);
            }

            assert.deepEqual(heard(), [1, 1]);
            leave(match);
            assert.deepEqual(heard(), [0, 0]);
        }
    });

    it('takes no press and spends no time while it waits', () => {
        const { panels: [one], tap, session, leftOf } = boot();
        tickTo(5000);
        const left = leftOf(one);
        session.pause();
        tap(one, true);
        tickTo(65_000);
        tap(one, true);
        assert.equal(one.score, 0);

        session.resume();
        assert.equal(leftOf(one), left);
        tap(one, true);
        assert.equal(one.score, 10);
    });

    it('keeps the rest of a hold through a pause', () => {
        const { panels: [one], tap, session } = boot();
        tap(one, false);
        tickTo(1000);
        session.pause();
        tickTo(30_000);
        session.resume();
        tickTo(30_400);
        tap(one, true);
        assert.equal(one.score, 0);
        tickTo(30_600);
        tap(one, true);
        assert.equal(one.score, 10);
    });

    it('draws fewer tiles on a turned phone at once, and after a hold when one runs', () => {
        for (const held of [false, true]) {
            const { panels: [one], stage, board, tap, climb } = boot();
            climb(one, 14);
            const before = board(one).children.length;
            if (held) tap(one, false);
            resizeTo(stage, [568, 320]);
            resized();
            if (held) tickTo(clock + 1500);

            assert.equal(before, 81);
            assert.equal(board(one).children.length, 16);
            assert.equal(Number(board(one).style.values['--match-tiles']), 4);
        }
    });
});
