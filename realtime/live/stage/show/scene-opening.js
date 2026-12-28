import { element, flag, picture } from './show-parts.js';
import { CHARACTERS, formatClock } from './show-state.js';

const PLANNED = 90000;
const MEET_FROM = 12000;
const MEET_EACH = 6000;
const FIRST_FROM = MEET_FROM + MEET_EACH * CHARACTERS.length;
const NOTICE_LAST = 30000;

export function createOpening(root, parts) {
    const { part, text, write, writeFit, who, robot, rise, grow, move } = parts;
    const lineup = part('lineup');
    const faces = part('faces');
    lineup.append(...CHARACTERS.map((key) => element('li', 'lineup-place', picture(key, 'lineup-picture'))));
    faces.append(...CHARACTERS.map((key) => {
        const node = element('li', 'face faces-face');
        node.dataset.key = key;
        return node;
    }));
    let shown = null;

    function drawIntro(words, elapsed, isNew) {
        writeFit('opening.title', words.title, 168, 96);
        writeFit('opening.lead', words.lead, 60, 44);
        writeFit('opening.teachers', words.teachers, 48, 36);
        if (isNew) {
            rise(text('opening.title'), { elapsed });
            rise(text('opening.lead'), { elapsed, delay: 200 });
            rise(text('opening.teachers'), { elapsed, delay: 400 });
            [...lineup.children].forEach((node, index) => rise(node, { elapsed, delay: 600 + index * 160 }));
        }
    }

    function drawMeet(words, index, elapsed, isNew) {
        const key = CHARACTERS[index];
        writeFit('opening.meet', words.meet, 48, 36);
        who('hero', key, words);
        writeFit('opening.temper', words.characters[key].temper, 72, 48);
        const slot = robot('hero', key);
        [...faces.children].forEach((node, place) => flag(node, 'state', place === index ? 'now' : place < index ? 'done' : 'next'));
        if (isNew) {
            move(slot, [{ opacity: 0, transform: 'translateX(-140px)' }, { opacity: 1, transform: 'none' }], { elapsed, duration: 520 });
            rise(root.querySelector('.meet .who'), { elapsed, delay: 120 });
            rise(text('opening.temper'), { elapsed, delay: 260 });
        }
    }

    function drawFirst(state, words, elapsed, isNew) {
        for (const side of ['left', 'right']) {
            const key = state.table.next[side];
            who(side, key, words);
            robot(side, key);
            writeFit(`${side}.temper`, words.characters[key].temper, 44, 34);
        }
        writeFit('opening.firstPair', words.firstPair, 64, 44);
        writeFit('opening.startsIn', words.startsIn, 48, 36);
        writeFit('opening.ruleRight', words.ruleRight, 40, 30);
        writeFit('opening.ruleFaster', words.ruleFaster, 40, 30);
        write('opening.clock', formatClock(state.length - state.moment));
        if (isNew) {
            grow(root.querySelector('.first'), { elapsed });
            for (const side of ['left', 'right']) {
                rise(root.querySelector(`.plate--${side}`), { elapsed, delay: 150 });
            }
        }
    }

    return function draw(state, words, { isFresh }) {
        const { moment, length, table } = state;
        const pace = Math.min(1, length / PLANNED);
        const at = moment / pace;
        const phase = at < MEET_FROM ? 'intro' : at < FIRST_FROM ? 'meet' : table.next ? 'first' : 'intro';
        const index = phase === 'meet' ? Math.floor((at - MEET_FROM) / MEET_EACH) : 0;
        const begins = phase === 'meet' ? MEET_FROM + index * MEET_EACH : phase === 'first' ? FIRST_FROM : at < MEET_FROM ? 0 : FIRST_FROM;
        const elapsed = (at - begins) * pace;
        const isNew = isFresh || shown !== begins;
        shown = begins;
        flag(root, 'phase', phase);
        if (phase === 'intro') {
            drawIntro(words, elapsed, isNew);
        } else if (phase === 'meet') {
            drawMeet(words, index, elapsed, isNew);
        } else {
            drawFirst(state, words, elapsed, isNew);
        }
        const counts = table.next !== null && phase !== 'first';
        root.querySelector('.notice-start').hidden = !counts;
        write('opening.noticeStart', words.startsIn);
        write('opening.noticeClock', formatClock(length - moment));
        writeFit('opening.robots', words.robots, 46, 34);
        root.querySelector('.notice').classList.toggle('notice--strong', length - moment <= NOTICE_LAST);
    };
}
