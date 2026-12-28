import { flag, put, shrink, element, symbol } from './show-parts.js';
import { ROPE_LIMIT, translate } from './show-state.js';

const SIDES = ['left', 'right'];
const TRAVEL = 560;
const WHEEL = 56;
const CONFETTI = 18;
const COMMON_LEAST = 46;
const FACE_ROOM = 4;
const HALF_INK = 0.36;
const HOP = [{ transform: 'none' }, { transform: 'translateY(-34px)' }, { transform: 'none' }];
const NOD = [{ transform: 'none' }, { transform: 'translateY(10px) rotate(-3deg)' }, { transform: 'none' }];
const NUDGE = [{ transform: 'none' }, { transform: 'translateY(-16px)' }, { transform: 'none' }];
const PULSE = [{ transform: 'none' }, { transform: 'scale(1.16)' }, { transform: 'none' }];

export function createMatch(root, parts) {
    const { part, text, write, writeFit, who, robot, fill, rise, grow, move } = parts;
    const run = part('run');
    const wheels = SIDES.map((side) => part(`wheel-${side}`));
    const desks = Object.fromEntries(SIDES.map((side) => [side, root.querySelector(`[data-desk="${side}"]`)]));

    const answers = Array.from({ length: 4 }, () => {
        const letter = element('b', 'answer-letter');
        const label = element('span', 'answer-text');
        const chosen = SIDES.map((side) => element('i', `face answer-face answer-face--${side}`));
        const node = element('li', 'answer', letter, element('span', 'answer-box', label), element('span', 'answer-faces', ...chosen), symbol('right', 'answer-mark', 56));
        return { node, letter, label, box: label.parentElement, chosen };
    });
    part('answers').append(...answers.map(({ node }) => node));

    const confetti = Array.from({ length: CONFETTI }, (_, index) => {
        const node = element('i', 'confetti-piece');
        node.style.left = `${40 + ((index * 647) % 1840)}px`;
        return node;
    });
    part('confetti').append(...confetti);

    let common = 0;

    const nameOf = (side, words) => words.characters[side.key].name;

    function drawPlayers(state, words) {
        for (const side of SIDES) {
            who(side, state[side].key, words);
            const slot = robot(side, state[side].key);
            if (!['question', 'answer'].includes(state.scene)) {
                flag(slot, 'mood', 'calm');
            }
        }
    }

    function drawPair(state, words, isFresh) {
        const { match, moment, length } = state;
        writeFit('pair.stage', words.stages[match.stage], 64, 40);
        writeFit('pair.match', translate(words.matchOf, { number: match.number, of: match.of }), 40, 30);
        for (const side of SIDES) {
            writeFit(`${side}.temper`, words.characters[state[side].key].temper, 44, 34);
        }
        fill('pair', 1 - moment / length);
        if (isFresh) {
            for (const side of SIDES) {
                const from = side === 'left' ? -120 : 120;
                move(root.querySelector(`[data-robot="${side}"]`).querySelector('img:not([hidden])'), [{ opacity: 0, transform: `translateX(${from}px)` }, { opacity: 1, transform: 'none' }], { elapsed: moment, duration: 600 });
                rise(root.querySelector(`.plate--${side}`), { elapsed: moment, delay: 250 });
            }
            grow(root.querySelector('.card--pair'), { elapsed: moment, delay: 120 });
        }
    }

    function noteOf(state, words) {
        const { scene, left, right } = state;
        if (scene === 'question') {
            const waiting = [left, right].filter((side) => !side.answered);
            if (waiting.length === 2) {
                return words.reading;
            }
            return waiting.length === 1 ? translate(words.stillThinks, { name: nameOf(waiting[0], words) }) : '';
        }
        const best = [left, right].filter((side) => side.right);
        if (best.length === 0) {
            return words.noneRight;
        }
        if (best.length === 1) {
            return translate(words.oneRight, { name: nameOf(best[0], words) });
        }
        const faster = best.find((side) => side.gained === 3);
        return faster ? translate(words.bothRightFaster, { name: nameOf(faster, words) }) : words.bothRight;
    }

    function fitAnswer({ label, box }, largest) {
        label.classList.remove('answer-text--broken');
        const size = shrink(label, box, largest, 28);
        if (box.scrollWidth <= box.clientWidth) {
            return size;
        }
        label.classList.add('answer-text--broken');
        return shrink(label, box, Math.min(40, largest), 28);
    }

    function isUnderFace({ label, chosen }, size) {
        const range = document.createRange();
        range.selectNodeContents(label);
        const faces = chosen.filter((face) => !face.hidden).map((face) => face.getBoundingClientRect());
        return [...range.getClientRects()].some((line) => {
            const middle = (line.top + line.bottom) / 2;
            return faces.some((face) => line.right > face.left - FACE_ROOM && line.left < face.right && middle - size * HALF_INK < face.bottom && middle + size * HALF_INK > face.top);
        });
    }

    function fitBesideFaces(answer) {
        let size = fitAnswer(answer, common);
        while (size > 28 && isUnderFace(answer, size)) {
            size -= 2;
            answer.label.style.fontSize = `${size}px`;
        }
    }

    function fitAnswers(options) {
        const list = part('answers');
        const shown = answers.slice(0, options.length);
        const isNew = flag(list, 'fitted', options.join('\n'));
        if (isNew) {
            const largest = options.every((option) => option.length <= 9) ? 84 : 58;
            common = Math.max(COMMON_LEAST, Math.min(...shown.map((answer) => fitAnswer(answer, largest))));
        }
        shown.forEach((answer) => {
            if (flag(answer.node, 'fitted', answer.node.dataset.faces) || isNew) {
                fitBesideFaces(answer);
            }
        });
    }

    function drawAnswers(state, words) {
        const { question, scene } = state;
        const list = part('answers');
        flag(list, 'count', question.options.length);
        answers.forEach(({ node, letter, label, box, chosen }, index) => {
            const option = question.options[index];
            node.hidden = option === undefined;
            if (node.hidden) {
                return;
            }
            put(letter, words.letters[index]);
            const isShown = scene === 'answer';
            const pickers = SIDES.map((side) => isShown && state[side].pick === index);
            flag(node, 'result', !isShown ? 'open' : question.correct === index ? 'right' : pickers.includes(true) ? 'wrong' : 'other');
            chosen.forEach((face, side) => {
                face.hidden = !pickers[side];
                flag(face, 'key', pickers[side] ? state[SIDES[side]].key : '');
            });
            flag(node, 'faces', pickers.filter(Boolean).length);
            put(label, option);
        });
        fitAnswers(question.options);
    }

    function drawDesk(name, state, words, raised) {
        const side = state[name];
        const isShown = state.scene === 'answer';
        const status = isShown ? (side.right ? 'right' : 'wrong') : side.answered ? 'answered' : side.thinking ? 'thinking' : 'reading';
        const slot = robot(name, side.key);
        flag(desks[name], 'status', status);
        if (flag(slot, 'mood', status) && status === 'answered') {
            move(slot.querySelector('img:not([hidden])'), NUDGE, { duration: 360, easing: 'ease-in-out' });
        }
        desks[name].classList.toggle('desk--faster', side.gained === 3);
        if (write(`${name}.score`, side.score) && raised) {
            move(text(`${name}.score`), PULSE, { duration: 520, easing: 'ease-out' });
        }
        if (isShown) {
            writeFit(`${name}.verdict`, side.right ? words.right : words.wrong, 40, 28);
            write(`${name}.gained`, side.right ? '+2' : '0');
            writeFit(`${name}.faster`, words.faster, 40, 28);
        } else {
            writeFit(`${name}.status`, { reading: words.isReading, thinking: words.thinking, answered: words.answered }[status], 40, 28);
        }
    }

    function drawRope(state, isSameMatch) {
        const share = Math.min(1, Math.max(-1, (state.right.score - state.left.score) / ROPE_LIMIT));
        const distance = share * TRAVEL;
        part('rope').classList.toggle('rope--still', !isSameMatch);
        run.style.transform = `translateX(${distance.toFixed(1)}px)`;
        wheels.forEach((wheel) => { wheel.style.transform = `rotate(${((distance / WHEEL) * 57.3).toFixed(1)}deg)`; });
    }

    function drawRound(state, words, isFresh, previous) {
        const { question, scene, moment, length } = state;
        const isSameMatch = previous?.match?.number === state.match.number && previous.scene !== 'pair';
        const stands = text('question');
        put(stands, question.text);
        const box = stands.parentElement;
        if (flag(box, 'fitted', question.text)) {
            box.classList.add('question-text--line');
            shrink(stands, box, question.text.length <= 16 ? 160 : 108, 84);
            if (box.scrollWidth > box.clientWidth) {
                box.classList.remove('question-text--line');
                shrink(stands, box, 76, 40);
            }
        }
        flag(root, 'step', scene === 'answer' ? 'answer' : question.reading ? 'reading' : 'thinking');
        writeFit('note', noteOf(state, words), 46, 32);
        fill('question', scene === 'question' ? 1 - moment / length : 0);
        drawAnswers(state, words);
        for (const side of SIDES) {
            drawDesk(side, state, words, isSameMatch && state[side].score > previous[side].score);
        }
        drawRope(state, isSameMatch);
        if (isFresh && scene === 'question') {
            rise(box, { elapsed: moment, duration: 320 });
            answers.forEach(({ node }, index) => rise(node, { elapsed: moment, delay: 60 + index * 50, duration: 320 }));
        }
        if (isFresh && scene === 'answer') {
            grow(text('note'), { elapsed: moment, duration: 300 });
            for (const side of SIDES) {
                const frames = state[side].right ? HOP : NOD;
                move(robot(side, state[side].key).querySelector('img:not([hidden])'), frames, { elapsed: moment, duration: 700, easing: 'ease-in-out' });
            }
        }
    }

    function resultNote(match, winner, words) {
        if (winner === 'draw') {
            return words.drawNote;
        }
        return { a: words.groupNote, b: words.groupNote, q: words.halfNote, s: words.finalNote, f: '' }[match.stage];
    }

    function reasonOf({ match, winner, left, right }, words) {
        const lead = Math.abs(left.score - right.score);
        if (lead >= ROPE_LIMIT && match.round < match.rounds) {
            return translate(words.earlyNote, { points: lead });
        }
        return winner !== 'draw' && lead === 0 ? words.tieNote : '';
    }

    function drawResult(state, words, isFresh) {
        const { match, winner, left, right, moment } = state;
        flag(root, 'winner', winner);
        write('result.left', left.score);
        write('result.right', right.score);
        if (winner !== 'draw') {
            who('winner', state[winner].key, words);
        }
        const label = winner === 'draw' ? words.draw : match.stage === 'f' ? words.championNote : words.winner;
        writeFit('result.label', label, winner === 'draw' ? 120 : 60, 40);
        writeFit('result.note', resultNote(match, winner, words), 46, 32);
        write('result.reason', reasonOf(state, words));
        for (const side of SIDES) {
            write(`${side}.total`, state[side].score);
        }
        if (!isFresh) {
            return;
        }
        grow(part('result'), { elapsed: moment });
        if (winner !== 'draw') {
            const picture = robot(winner, state[winner].key).querySelector('img:not([hidden])');
            move(picture, [...HOP, ...HOP, ...HOP], { elapsed: moment, delay: 300, duration: 2100, easing: 'ease-in-out' });
            confetti.forEach((piece, index) => move(piece, [
                { opacity: 1, transform: 'translateY(-60px)' },
                { opacity: 1, transform: `translate(${(index % 3) * 40 - 40}px, 760px) rotate(${index % 2 ? 420 : -420}deg)`, offset: 0.85 },
                { opacity: 0, transform: `translate(${(index % 3) * 46 - 46}px, 900px) rotate(${index % 2 ? 480 : -480}deg)` },
            ], { elapsed: moment, delay: (index * 137) % 900, duration: 2800 + ((index * 211) % 900), easing: 'linear' }));
        }
    }

    return function draw(state, words, { isFresh, previous }) {
        drawPlayers(state, words);
        if (state.scene === 'pair') {
            drawPair(state, words, isFresh);
        } else if (state.scene === 'result') {
            drawResult(state, words, isFresh);
        } else {
            drawRound(state, words, isFresh, previous);
        }
    };
}
