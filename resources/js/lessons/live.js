import { isUpright } from './layout.js';
import { writeIn } from './scenes/fraction.js';
import { calm, createStage, picture } from './scenes/stage.js';
import { phrase, walkThrough } from './scenes/support.js';

const APART_MS = 250;
const PAPER_AT_START = ['build', 'think'];

function stopsOf(kind, { stepped, steps }, scene, last) {
    if (kind === 'steps') {
        let stop = 0;

        return Array.from({ length: steps + 1 }, (_, opened) => {
            const own = stepped.find((node) => Number(node.dataset.step) === opened)?.dataset.at;
            stop = own === undefined ? stop : Number(own);

            return stop;
        });
    }

    return kind === 'mistake' ? [last, last] : [0, scene.at ?? last];
}

function split(host) {
    const paper = host.cloneNode(false);
    paper.classList.add('ls-paper-only');
    paper.removeAttribute('data-live');
    host.before(paper);
    host.classList.add('ls-screen-only');

    return paper;
}

function follower(slide, host, tool, scene, words) {
    const states = walkThrough(tool, scene);
    const stops = stopsOf(slide.kind, slide, scene, states.length - 1);
    const stage = slide.stage = createStage(host, tool, scene, { words });
    let at = null;
    let timer = 0;
    stops.forEach((stop) => {
        if (stop >= states.length) {
            throw new Error(`${scene.type}: has only ${states.length - 1} actions, not ${stop}`);
        }
    });
    picture(split(host), tool, scene, states[PAPER_AT_START.includes(slide.kind) ? 0 : stops.at(-1)], words);

    const play = (stop) => {
        const pause = stage.paint(states[at += 1]);

        if (at < stop) {
            timer = window.setTimeout(() => play(stop), APART_MS + pause);
        } else {
            timer = window.setTimeout(() => slide.frame.classList.remove('ls-playing'), slide.kind === 'explain' ? APART_MS + pause : 0);
        }
    };

    return (opened, { instant = false } = {}) => {
        const stop = stops[Math.min(opened, stops.length - 1)];
        window.clearTimeout(timer);
        slide.frame.classList.remove('ls-playing');

        if (instant || calm() || at === null || stop <= at) {
            if (stop !== at) {
                at = stop;
                stage.paint(states[at], { instant: instant || at === null });
            }

            return;
        }

        slide.frame.classList.toggle('ls-playing', slide.kind === 'explain' && opened === 1);
        play(stop);
    };
}

function sayingsOf(tool, scene, words) {
    return [...new Set(walkThrough(tool, scene).flatMap((state) => {
        const { parts, choices, buttons } = tool.view(scene, state, true, words);
        const actions = [...choices, ...buttons].map(({ action }) => action).concat(parts.map(({ press }) => press).filter(Boolean));
        const reasons = actions.map((action) => tool.act(scene, state, action)).filter(({ result }) => result === 'wrong').map(({ reason }) => phrase(words, ...reason));

        return [tool.told(scene, state, words), ...reasons];
    }))];
}

function builder(slide, host, tool, scene, { words, say, changed, ended }) {
    const line = slide.frame.querySelector('.ls-say');
    const again = slide.frame.querySelector('.ls-again');
    const past = [tool.start(scene)];
    const named = host.getAttribute('aria-label');
    const now = () => past.at(-1);
    const isDone = () => tool.done(scene, now());

    const tell = (text, wrong = false) => {
        writeIn(line, text);
        line.classList.toggle('ls-oops', wrong);
    };
    const show = (options) => {
        const over = isDone();
        stage.paint(now(), options);
        tell(tool.told(scene, now(), words));
        host.setAttribute('aria-label', past.length > 1 ? line.textContent : named);
        line.classList.toggle('ls-later', over);
        slide.why.classList.toggle('ls-later', !over);
        again.disabled = past.length === 1;
    };
    const reveal = () => {
        if (isUpright()) {
            host.querySelector('.sc-choices')?.lastElementChild?.scrollIntoView({ block: 'nearest', behavior: calm() ? 'auto' : 'smooth' });
        }
    };
    const go = (action, spot = null) => {
        const { state, result, reason } = tool.act(scene, now(), action);

        if (result === 'wrong') {
            tell(phrase(words, ...reason), true);
            say(line.textContent);

            return result;
        }

        if (state === now()) {
            return result;
        }

        past.push(state);
        show();
        changed({});
        reveal();

        if (isDone()) {
            ended(spot ?? host.getBoundingClientRect());
        } else {
            say(line.textContent);
        }

        return result;
    };

    const stage = slide.stage = createStage(host, tool, scene, { words, act: go, choose: true });
    host.setAttribute('role', 'group');
    host.classList.toggle('ls-asks', walkThrough(tool, scene).map((state) => tool.view(scene, state, false, words)).some(({ choices, buttons }) => choices.length + buttons.length > 0));
    picture(split(host), tool, scene, now(), words);
    line.hidden = again.hidden = slide.why.hidden = false;
    show();
    again.addEventListener('click', () => {
        past.length = 1;
        show();
        changed({ restarted: true });
        say(line.textContent);
    });

    const foot = again.parentElement;
    let sayings = null;
    const reserve = () => {
        sayings ??= sayingsOf(tool, scene, words);
        foot.style.minHeight = '';
        const trials = [line, slide.why].flatMap((node, index) => (index === 0 ? sayings : [null]).map((text) => {
            const trial = node.cloneNode(true);
            trial.classList.remove('ls-later');

            if (text !== null) {
                writeIn(trial, text);
            }

            return trial;
        }));
        foot.append(...trials);
        const height = foot.offsetHeight;
        trials.forEach((trial) => trial.remove());
        foot.style.minHeight = `${height}px`;
    };

    return {
        isDone,
        reserve,
        advance: () => go(tool.next(scene, now())),
        undo: () => {
            if (past.length > 1) {
                past.pop();
                show();
            }

            say(line.textContent);
        },
        finish: () => {
            past.push(...walkThrough(tool, scene, now()).slice(1));
            show({ instant: true });
        },
    };
}

export const startLive = (tools) => (slide, { words, say, changed, ended }) => {
    const host = slide.frame.querySelector('[data-live]');

    if (!host) {
        return;
    }

    const kept = [...host.childNodes];
    const said = host.textContent.trim();

    try {
        const scene = JSON.parse(host.dataset.live);
        const tool = tools[scene.type];

        if (tool === undefined) {
            throw new Error(`${scene.type}: there is no such tool`);
        }

        host.replaceChildren();
        host.setAttribute('role', 'img');
        host.setAttribute('aria-label', said);

        if (slide.kind === 'build') {
            slide.work = builder(slide, host, tool, scene, { words, say, changed, ended });
        } else {
            slide.follow = follower(slide, host, tool, scene, words);
        }

        host.classList.add('ls-drawn');
    } catch (error) {
        host.replaceChildren(...kept);
        host.removeAttribute('role');
        host.classList.remove('ls-screen-only');
        host.parentElement.querySelectorAll('.ls-paper-only').forEach((paper) => paper.remove());

        if (slide.kind === 'build') {
            slide.why.hidden = false;
        }

        window.reportError?.(error);
    }
};
