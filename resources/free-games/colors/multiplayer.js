import * as homeCardRound from '../../js/lib/home-cards-play.js';
import { startMatchSession } from '../shared/match-session.js';
import { PANEL_TILE_GAP_PX } from '../shared/panels.js';
import { PLAYER_BONUS_MS, PLAYER_TIME_MS, buildColors, extendPlayerTime, fitGridSide, nextLevel, rand } from './core.js';

const CORRECT_POINTS = 10;
const WRONG_LOCK_MS = 1500;
const CORRECT_BEAT_MS = 250;

const state = () => ({
    side: 0,
    oddTile: null,
    timeDeadline: 0,
    out: false,
    hold: '',
    holdDue: 0,
    holdTimer: 0,
});

function rules({ i18n, playSound, side, viewOf, showScore }, checkIcon) {
    const sideFor = (panel) => fitGridSide(panel.level, panel.side, side(), { gap: PANEL_TILE_GAP_PX });

    function drawBoard(panel) {
        const { board } = viewOf(panel);
        const total = sideFor(panel) ** 2;
        const oddIndex = rand(0, total - 1);
        const colors = buildColors(panel.level);
        const tiles = Array.from({ length: total }, (_, index) => {
            const tile = document.createElement('div');
            tile.className = 'match-tile';
            tile.style.setProperty('--tile-color', index === oddIndex ? colors.odd : colors.base);

            return tile;
        });

        panel.oddTile = tiles[oddIndex];
        panel.side = Math.sqrt(total);
        board.style.setProperty('--match-tiles', String(panel.side));
        board.replaceChildren(...tiles);
    }

    function refit(panel) {
        if (panel.hold === '' && ! panel.out && sideFor(panel) !== panel.side) drawBoard(panel);
    }

    function release(panel) {
        const held = panel.hold;
        clearTimeout(panel.holdTimer);
        panel.hold = '';
        panel.holdTimer = 0;
        viewOf(panel).section.toggleAttribute('data-locked', false);

        return held;
    }

    function hold(panel, kind, ms) {
        panel.hold = kind;
        panel.holdDue = performance.now() + ms;
        viewOf(panel).section.toggleAttribute('data-locked', kind === 'wrong');
        panel.holdTimer = setTimeout(() => {
            if (release(panel) === 'right') {
                drawBoard(panel);
                return;
            }
            viewOf(panel).showNote();
            refit(panel);
        }, ms);
    }

    function retire(panel) {
        const view = viewOf(panel);
        panel.out = true;
        release(panel);
        view.section.toggleAttribute('data-over', true);
        view.showTime(0, PLAYER_TIME_MS);
        view.showNote('time', i18n.mpTimeUp);
        view.say(i18n.mpTimeUp);
    }

    return {
        start(panel, now) {
            panel.timeDeadline = now + PLAYER_TIME_MS;
            viewOf(panel).showTime(PLAYER_TIME_MS, PLAYER_TIME_MS);
            drawBoard(panel);
        },
        fit: refit,
        press(panel, tile, now) {
            if (panel.out || panel.hold !== '') return;

            if (tile !== panel.oddTile) {
                panel.wrongTaps += 1;
                playSound('wrong');
                viewOf(panel).showNote('lock', i18n.mpWrong);
                hold(panel, 'wrong', WRONG_LOCK_MS);
                return;
            }

            panel.score += CORRECT_POINTS;
            panel.level = nextLevel(panel.level);
            panel.timeDeadline = now + extendPlayerTime(panel.timeDeadline - now, PLAYER_BONUS_MS);
            showScore(panel);
            viewOf(panel).showTime(panel.timeDeadline - now, PLAYER_TIME_MS);
            playSound('correct');
            tile.classList.add('is-right');
            const tick = checkIcon('check');
            if (tick) tile.append(tick);
            hold(panel, 'right', CORRECT_BEAT_MS);
        },
        tick(panel, now) {
            if (panel.out) return;
            const left = panel.timeDeadline - now;
            if (left <= 0) retire(panel);
            else viewOf(panel).showTime(left, PLAYER_TIME_MS);
        },
        freeze(panel) {
            clearTimeout(panel.holdTimer);
        },
        thaw(panel, gap, now) {
            if (panel.out) return;
            panel.timeDeadline += gap;
            if (panel.hold !== '') hold(panel, panel.hold, Math.max(0, panel.holdDue + gap - now));
        },
        close: release,
        isOver: (panels) => panels.every((panel) => panel.out),
        detail: (panel) => `${i18n.mpMistakes}: ${panel.wrongTaps}`,
    };
}

export function startMultiplayerSession(options) {
    const icon = options.icon ?? (() => null);

    return startMatchSession({ ...options, icon }, {
        look: { game: 'colors', boardClass: 'match-board--colors' },
        tile: '.match-tile',
        state,
        rules: (match) => rules(match, icon),
        round: homeCardRound,
    });
}
