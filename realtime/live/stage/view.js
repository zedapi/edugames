import { formatClock, formatQuestion, translate } from './state.js';

const TRAVEL = 340;
const TRAIL_STEPS = 10;
const SIDES = ['left', 'right'];
const SIGNS = { '+': '+', '-': '−', '*': '×', '/': '÷', compare: '< = >' };

export function createView(root) {
    const texts = new Map([...root.querySelectorAll('[data-text]')].map((node) => [node.dataset.text, node]));
    const part = (name) => root.querySelector(`[data-part="${name}"]`);
    const tug = part('tug');
    const clockFill = part('clock-fill');
    const topic = texts.get('topic');
    const calm = window.matchMedia('(prefers-reduced-motion: reduce)');
    let previous = null;

    function write(name, value) {
        const node = texts.get(name);
        const text = String(value);
        if (node.textContent === text) {
            return false;
        }
        node.textContent = text;
        return true;
    }

    function sized(name, value, box, largest) {
        if (!write(name, value)) {
            return false;
        }
        const node = texts.get(name);
        let size = largest;
        node.style.fontSize = `${size}px`;
        while (size > 48 && node.offsetWidth > box) {
            size -= 4;
            node.style.fontSize = `${size}px`;
        }
        return true;
    }

    function shrink(node, largest, smallest) {
        let size = largest;
        node.style.fontSize = `${size}px`;
        while (size > smallest && node.scrollWidth > node.clientWidth) {
            size -= 2;
            node.style.fontSize = `${size}px`;
        }
    }

    function writeName(name, value, largest, smallest) {
        if (write(name, value)) {
            shrink(texts.get(name), largest, smallest);
        }
    }

    function flag(node, name, value) {
        const text = String(value);
        if (node.dataset[name] !== text) {
            node.dataset[name] = text;
        }
    }

    function pulse(node) {
        if (!calm.matches) {
            node.animate([{ transform: 'scale(1)' }, { transform: 'scale(1.14)' }, { transform: 'scale(1)' }], { duration: 420, easing: 'ease-out' });
        }
    }

    function drawTopic(match, words) {
        const level = words.levels[match.difficulty];
        const named = [...match.operations.map((operation) => words.operations[operation]), level].join(' · ');
        const signed = [...match.operations.map((operation) => SIGNS[operation]), level].join('   ');
        if (topic.dataset.topic === named) {
            return;
        }
        topic.dataset.topic = named;
        topic.classList.remove('topic--signs');
        topic.textContent = named;
        if (topic.scrollWidth > topic.clientWidth) {
            topic.classList.add('topic--signs');
            topic.textContent = signed;
        }
    }

    function drawBots(match, words) {
        for (const side of SIDES) {
            for (const node of root.querySelectorAll(`[data-bot="${side}"]`)) {
                node.hidden = !match.sides[side].bot;
            }
        }
        for (const name of ['left.bot', 'right.bot', 'result.leftBot', 'result.rightBot']) {
            write(name, words.bot);
        }
    }

    function drawPanel(side, question, words) {
        const panel = root.querySelector(`[data-panel="${side}"]`);
        const answer = question?.answered ? (question.isCorrect ? 'right' : 'wrong') : 'open';
        flag(panel, 'answer', question ? answer : 'none');
        write(`${side}.correct`, words.correct);
        write(`${side}.incorrect`, words.incorrect);
        write(`${side}.waiting`, words.nextQuestion);
        write(`${side}.question`, question ? formatQuestion(question.text) : '');
        const options = question ? question.options : [];
        flag(panel, 'count', options.length);
        const list = root.querySelector(`[data-options="${side}"]`);
        flag(list, 'length', Math.min(5, Math.max(0, ...options.map((option) => option.length))));
        [...list.children].forEach((node, index) => {
            const text = options[index] === undefined ? '' : options[index].replace('-', '−');
            const label = node.firstElementChild;
            node.hidden = text === '';
            flag(node, 'pick', question?.picked === index ? answer : 'none');
            if (label.textContent !== text) {
                label.textContent = text;
            }
        });
    }

    function drawRope(rope, sameMatch) {
        const share = rope.position / rope.limit;
        flag(tug, 'lead', share < 0 ? 'left' : share > 0 ? 'right' : 'none');
        tug.classList.toggle('tug--still', !sameMatch);
        tug.style.transform = `translateX(${(share * TRAVEL).toFixed(1)}px)`;
        for (const side of SIDES) {
            const reach = Math.ceil(Math.max(0, side === 'left' ? -share : share) * TRAIL_STEPS) / TRAIL_STEPS;
            root.querySelector(`[data-trail="${side}"]`).style.setProperty('--reach', String(1 - reach));
        }
    }

    function drawMatch(match, words, names) {
        const sameMatch = previous?.scene === 'match' && previous.match.id === match.id;
        for (const side of SIDES) {
            writeName(`${side}.name`, names[side], 56, 40);
            const raised = sameMatch && match.sides[side].score > previous.match.sides[side].score;
            if (sized(`${side}.score`, match.sides[side].score, 176, 112) && raised) {
                pulse(texts.get(`${side}.score`));
            }
            drawPanel(side, match.sides[side].question, words);
        }
        if (sized('clock', formatClock(match.remainingMs), 264, 100) && sameMatch && match.remainingMs <= 10000) {
            pulse(texts.get('clock'));
        }
        clockFill.style.transform = `scaleX(${Math.min(1, match.remainingMs / (match.limitSec * 1000)).toFixed(4)})`;
        drawRope(match.rope, sameMatch);
    }

    function drawResult(state, words, names) {
        const { winner, sides } = state.match;
        flag(root, 'winner', winner);
        for (const side of SIDES) {
            root.querySelector(`[data-pose="${side}-cheer"]`).hidden = winner !== side;
            root.querySelector(`[data-pose="${side}-clap"]`).hidden = winner === side;
            writeName(`result.${side}Name`, names[side], 48, 40);
            sized(`result.${side}`, sides[side].score, 256, 140);
        }
        write('result.label', winner === 'draw' ? '' : words.winner);
        writeName('result.name', winner === 'draw' ? words.draw : names[winner], 104, 56);
        write('result.next', words.nextMatch);
        write('result.countdown', formatClock(state.nextInMs));
    }

    function drawCards(state, words) {
        writeName('idle.title', words.idleTitle, 96, 64);
        write('idle.text', words.idleText);
        writeName('end.title', words.endTitle, 96, 64);
        write('break.label', words.nextMatch);
        if (state.scene === 'break') {
            write('break.countdown', formatClock(state.nextInMs));
        }
    }

    return function draw(state, words) {
        const { match } = state;
        if (document.documentElement.lang !== state.locale) {
            document.documentElement.lang = state.locale;
        }
        flag(root, 'scene', state.scene);
        if (match) {
            const names = Object.fromEntries(SIDES.map((side) => [side, translate(words.nickname, {
                animal: words.animals[match.sides[side].alias.key],
                number: match.sides[side].alias.n,
            })]));
            drawTopic(match, words);
            drawBots(match, words);
            if (state.scene === 'match') {
                drawMatch(match, words, names);
            } else {
                drawResult(state, words, names);
            }
        } else {
            tug.style.transform = '';
            drawCards(state, words);
        }
        previous = state;
    };
}
