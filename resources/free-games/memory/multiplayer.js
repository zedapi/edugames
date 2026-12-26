import { startMatchSession } from '../shared/match-session.js';
import { GAME_TIME_SECONDS, MP_CORRECT_POINTS, PREP_TIME_SECONDS, buildSequence, nextPanelLevel } from './core.js';

const CARDS = 16;
const MISS_BEAT_MS = 1500;
const ADVANCE_BEAT_MS = 600;
const PHASE_MS = { preview: PREP_TIME_SECONDS * 1000, play: GAME_TIME_SECONDS * 1000 };

const state = () => ({
    sequence: [],
    step: 1,
    phase: 'idle',
    phaseDeadline: 0,
    beatDue: 0,
    beatTimer: 0,
});

function rules({ i18n, playSound, viewOf, showScore }, icon) {
    const cardsOf = (panel) => Array.from(viewOf(panel).board.children);
    const valueOf = (card) => Number(card.dataset.val);

    function setPhase(panel, phase, now) {
        const { section, ready, showTime } = viewOf(panel);
        const focused = ready.contains(document.activeElement ?? null);
        panel.phase = phase;
        section.dataset.phase = phase;
        ready.hidden = phase !== 'preview';
        if (focused && ready.hidden) section.focus({ preventScroll: true });

        if (PHASE_MS[phase]) {
            panel.phaseDeadline = now + PHASE_MS[phase];
            showTime(PHASE_MS[phase], PHASE_MS[phase]);
        }
    }

    function showNumber(card, look) {
        card.dataset.look = look;
        card.textContent = String(valueOf(card));
    }

    function startLevel(panel, now) {
        const view = viewOf(panel);
        clearTimeout(panel.beatTimer);
        panel.sequence = buildSequence(panel.level);
        panel.step = 1;
        view.section.toggleAttribute('data-locked', false);
        view.showNote();
        view.board.replaceChildren(...Array.from({ length: CARDS }, (_, index) => {
            const card = document.createElement('div');
            const value = panel.sequence.indexOf(index) + 1;
            card.className = 'match-card';
            card.dataset.val = String(value);
            if (value > 0) showNumber(card, 'shown');

            return card;
        }));
        showScore(panel);
        setPhase(panel, 'preview', now);
    }

    function startTaps(panel, now) {
        cardsOf(panel).forEach((card) => {
            card.textContent = '';
            card.dataset.look = '';
        });
        setPhase(panel, 'play', now);
    }

    function beat(panel, ms) {
        panel.beatDue = performance.now() + ms;
        panel.beatTimer = setTimeout(() => startLevel(panel, performance.now()), ms);
    }

    function miss(panel, kind, text, now) {
        cardsOf(panel).forEach((card) => {
            if (valueOf(card) > 0 && card.dataset.look === '') showNumber(card, 'shown');
            if (valueOf(card) === panel.step) card.dataset.due = '';
        });
        const view = viewOf(panel);
        view.section.toggleAttribute('data-locked', true);
        view.showNote(kind, text);
        setPhase(panel, 'beat', now);
        beat(panel, MISS_BEAT_MS);
    }

    return {
        start: startLevel,
        press(panel, card, now) {
            if (panel.phase !== 'play' || card.dataset.look !== '') return;

            if (valueOf(card) !== panel.step) {
                panel.wrongTaps += 1;
                playSound('wrong');
                card.dataset.look = 'wrong';
                const cross = icon('wrong');
                if (valueOf(card) > 0) card.textContent = String(valueOf(card));
                else if (cross) card.append(cross);
                miss(panel, 'wrong', i18n.mpWrong, now);
                return;
            }

            showNumber(card, 'found');
            panel.score += MP_CORRECT_POINTS;
            panel.step += 1;
            playSound('correct');

            if (panel.step > panel.sequence.length) {
                panel.level = nextPanelLevel(panel.level);
                setPhase(panel, 'beat', now);
                beat(panel, ADVANCE_BEAT_MS);
            }
            showScore(panel);
        },
        ready(panel) {
            if (panel.phase === 'preview') startTaps(panel, performance.now());
        },
        tick(panel, now) {
            if (! PHASE_MS[panel.phase]) return;
            const left = panel.phaseDeadline - now;
            viewOf(panel).showTime(left, PHASE_MS[panel.phase]);
            if (left > 0) return;
            if (panel.phase === 'preview') startTaps(panel, now);
            else miss(panel, 'time', i18n.mpTimeUp, now);
        },
        freeze(panel) {
            clearTimeout(panel.beatTimer);
        },
        thaw(panel, gap, now) {
            panel.phaseDeadline += gap;
            if (panel.phase === 'beat') beat(panel, Math.max(0, panel.beatDue + gap - now));
        },
        close(panel) {
            clearTimeout(panel.beatTimer);
            panel.phase = 'over';
            viewOf(panel).ready.hidden = true;
        },
        detail: (panel) => `${i18n.mpLevel}: ${panel.level}`,
    };
}

export function startMultiplayerSession(options) {
    const icon = options.icon ?? (() => null);

    return startMatchSession({ ...options, icon }, {
        look: { game: 'memory', boardClass: 'match-board--memory', noteInHead: true, ready: options.i18n.readyLabel },
        tile: '.match-card',
        state,
        rules: (match) => rules(match, icon),
    });
}
