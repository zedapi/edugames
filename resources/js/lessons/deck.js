import { burst } from './burst.js';
import { startCards } from './cards.js';
import { lessonClock, taskClock } from './clock.js';
import { count as tally } from './counters.js';
import { startFit } from './fit.js';
import { startInk } from './ink/tray.js';
import { startJumps } from './jumps.js';
import { isSmall } from './layout.js';
import { startOverview } from './overview.js';
import { offerRating } from './rating.js';
import { fullScreen, hideWhenIdle, keepAwake } from './screen.js';
import { startSort } from './sort.js';
import { lessonSounds } from './sounds.js';

const SWIPE_PX = 60;
const WEIGHTS = [500, 700, 800];
const PICTURE_WAIT_MS = 5000;
const TAKE_BACK_MS = 5000;
const HASH = /^#s=(\d{1,3})$/;
const PRESSED = 'button, a';
const BUSY = 'input, textarea, select, [contenteditable], [role="dialog"]';

const wordsOf = (node) => {
    const copy = node.cloneNode(true);
    copy.querySelectorAll('i').forEach((number) => number.remove());

    return copy.textContent.replace(/\s+/g, ' ').trim();
};
const textOf = (nodes) => [...nodes].map(wordsOf).filter(Boolean).join('. ');

function showWhy({ kind, why }) {
    if (kind === 'build') {
        why.hidden = false;
    }
}

function readSlide(frame) {
    const stepped = [...frame.querySelectorAll('[data-step]')];
    const kind = frame.dataset.kind;

    return {
        frame,
        kind,
        stepped,
        title: frame.dataset.title,
        steps: kind === 'quiz' || kind === 'sort' ? 1 : Math.max(0, ...stepped.map((node) => Number(node.dataset.step))),
        picture: frame.querySelector('.ls-pic > img'),
        table: frame.querySelector('.ls-table[data-moves]'),
        options: [...frame.querySelectorAll('[data-option]')],
        whys: [...frame.querySelectorAll('[data-why]')],
        why: frame.querySelector('.ls-why'),
        proof: frame.querySelector('[data-proof]'),
        panel: frame.querySelector('.ls-panel'),
        hint: frame.querySelector('.ls-hint'),
        opened: 0,
        picked: [],
        sort: null,
        work: null,
        stage: null,
        follow: null,
        clock: null,
    };
}

export function startDeck(deck, startLive = showWhy) {
    const page = document.documentElement;
    const words = JSON.parse(deck.dataset.words);
    const part = (name) => deck.querySelector(`[data-part="${name}"]`);
    const frames = [...deck.querySelectorAll('[data-slide]')];
    const slides = frames.map(readSlide);
    const total = Number(deck.dataset.total);
    const tick = deck.querySelector('[data-tick]');
    const [stage, over, back, forward, grid, count, said, exit, sound, full] = ['stage', 'over', 'back', 'forward', 'grid', 'count', 'said', 'exit', 'sound', 'full'].map(part);
    const sounds = lessonSounds(JSON.parse(deck.dataset.sounds), sound, words);
    const time = lessonClock(part('time'));
    const fit = startFit(deck, ['top', 'bar', 'tray'].map(part));
    let at = -1;
    let fresh = null;
    let wake = () => {};

    const now = () => slides[at];
    const say = (text) => {
        said.textContent = text;
    };
    const rightOption = (slide) => slide.options.findIndex((option) => option.dataset.right !== undefined);
    const ink = startInk(deck, { say, back, forward, wake: () => wake() });
    const answered = (slide) => slide.opened > 0 || slide.picked.includes(rightOption(slide));
    const complete = (slide) => (slide.work ? slide.work.isDone() : slide.opened >= slide.steps)
        || (slide.kind === 'quiz' && answered(slide))
        || (slide.kind === 'sort' && slide.sort.isDone());
    const holdFocus = () => deck.focus({ preventScroll: true });
    const reveal = (node) => {
        if (isSmall()) {
            node?.scrollIntoView({ block: 'nearest' });
        }
    };

    const drawQuiz = (slide) => {
        const right = rightOption(slide);
        const done = answered(slide);
        const last = done && !slide.picked.includes(right) ? right : slide.picked.at(-1);

        slide.options.forEach((option, index) => {
            option.classList.toggle('ls-yes', index === right && done);
            option.classList.toggle('ls-no', index !== right && slide.picked.includes(index));
        });
        slide.whys.forEach((why, index) => {
            why.hidden = index !== (last ?? right);
        });
        slide.why.classList.toggle('ls-later', last === undefined);
        slide.why.classList.toggle('ls-bad', last !== undefined && last !== right);
        slide.proof?.classList.toggle('ls-later', last !== right);
    };

    const celebrate = (slide, spot) => {
        if (!slide.praised) {
            slide.praised = true;
            burst(slide.frame.querySelector('.ls-slide'), spot);
        }
    };

    const draw = (options) => {
        const slide = now();
        slide.stepped.forEach((node) => {
            const step = Number(node.dataset.step);
            node.classList.toggle('ls-later', step > slide.opened);
            node.classList.toggle('ls-now', step === slide.opened && !options?.instant);
            node.classList.toggle('ls-new', step === slide.opened && options?.fresh === true);
        });
        slide.table?.classList.toggle('ls-wait', slide.opened === 0);
        slide.follow?.(slide.opened, options);

        if (slide.kind === 'quiz') {
            drawQuiz(slide);
        }

        back.disabled = at === 0;
        forward.disabled = slide.kind === 'lock';
        forward.textContent = atEnd() ? words.end : words.forward;
    };

    const load = (slide) => slide.frame.querySelectorAll('img[loading="lazy"]').forEach((picture) => {
        picture.loading = 'eager';
    });

    const loadAhead = () => {
        const slide = now();
        const ahead = () => {
            if (slide === now()) {
                slides.slice(at + 1, at + 3).forEach(load);
            }
        };

        load(slide);
        slide.picture.decode().then(ahead, () => {
            slide.picture.classList.add('ls-missing');
            ahead();
        });
    };

    const show = (index, opened = false) => {
        const target = Math.max(0, Math.min(slides.length - 1, index));
        const first = at < 0;

        if (target === at) {
            return;
        }

        const held = !first && now().frame.contains(document.activeElement);
        slides.slice(0, target).forEach((slide) => slide.clock?.pause());
        at = target;
        fresh = null;
        const slide = now();

        if (opened) {
            slide.opened = slide.steps;
            slide.sort?.finish();
            slide.work?.finish();
        }

        draw({ instant: true });
        frames.forEach((frame, order) => frame.classList.toggle('ls-on', order === at));
        slide.frame.classList.toggle('ls-fresh', !first);
        fit(slide);
        ink.show(slide);
        count.textContent = `${at + 1} / ${total}`;
        History.prototype.replaceState.call(window.history, window.history.state, '', at === 0 ? location.pathname : `#s=${at + 1}`);
        loadAhead();

        if (slide.kind === 'quiz' || slide.work) {
            sounds.prepare();
        } else if (slide.kind === 'lock') {
            tally('lock');
        }

        if (at === slides.length - 1 && slide.kind !== 'lock') {
            tally('finish');
        }

        if (!first) {
            window.scrollTo(0, 0);
            slide.panel.scrollTop = 0;
            say(words.slide.replace(':number', at + 1).replace(':title', () => slide.title));
        }

        if (held || document.activeElement === document.body || document.activeElement?.disabled) {
            holdFocus();
        }

        wake();
    };

    const open = (slide) => {
        fresh = { until: performance.now() + TAKE_BACK_MS, said: said.textContent };

        if (slide.work) {
            slide.work.advance();

            return;
        }

        slide.opened += 1;

        if (slide.kind === 'sort') {
            slide.sort.finish();
            say(textOf([slide.why]));
            reveal(slide.why);
            celebrate(slide, slide.why.getBoundingClientRect());
        }

        draw({ fresh: true });
        const steps = slide.stepped.filter((node) => Number(node.dataset.step) === slide.opened);

        if (slide.kind === 'quiz') {
            say(`${words.right}. ${textOf([...slide.whys, slide.proof].filter((node) => node && !node.hidden))}`);
            reveal(slide.why);
        } else if (steps.length > 0) {
            say(textOf(steps));
            reveal(steps.at(-1));
        }
    };

    const takeBack = () => {
        if (fresh === null || performance.now() > fresh.until) {
            return false;
        }

        const slide = now();

        if (slide.work) {
            slide.work.undo();
        } else {
            slide.opened -= 1;
            slide.sort?.reopen();
            say(fresh.said);
        }

        fresh = null;
        draw();

        return true;
    };

    const overview = startOverview(over, {
        frames,
        words,
        current: () => at,
        choose: (index) => {
            overview.close();
            show(index);
        },
        closed: () => {
            ink.rest(false);
            holdFocus();
            wake();
        },
    });

    const toggleOverview = () => {
        overview.toggle();
        ink.rest(overview.isOpen());
    };

    const atEnd = () => at === slides.length - 1 && now().kind !== 'lock' && complete(now());
    const leave = () => offerRating(deck).then(() => location.assign(exit.href));

    const next = (event) => {
        if (overview.isOpen()) {
            overview.close();

            return;
        }

        if (ink.closeBoard()) {
            return;
        }

        const slide = now();
        time.start();

        if (!complete(slide)) {
            open(slide);
        } else if (at < slides.length - 1) {
            show(at + 1);
        } else if (event && atEnd()) {
            leave();
        }
    };

    const previous = () => {
        if (overview.isOpen()) {
            overview.close();
        } else if (!ink.closeBoard() && !takeBack() && at > 0) {
            show(at - 1, true);
        }
    };

    const jump = (index) => {
        overview.close();
        show(index);
    };

    const pick = (slide, option) => {
        const index = slide.options.indexOf(option);
        const right = index === rightOption(slide);

        if (!slide.picked.includes(index)) {
            slide.picked.push(index);
        }

        fresh = null;
        draw();
        reveal(slide.why);
        sounds.play(right ? 'right' : 'wrong');

        if (right) {
            celebrate(slide, option.getBoundingClientRect());
        }

        say(`${right ? words.right : words.wrong}. ${textOf([slide.whys[index], right ? slide.proof : null].filter(Boolean))}`);
    };

    const sorted = (slide, { result, text, spot, dragged }) => {
        const { asks, wrong } = slide.hint.dataset;
        slide.hint.textContent = result === 'wrong' ? wrong : asks;
        slide.hint.classList.toggle('ls-now', result === 'nothing');
        slide.hint.classList.toggle('ls-bad', result === 'wrong');

        if (result === 'nothing' || result === 'wrong') {
            reveal(slide.hint);
        }

        if (result === 'nothing') {
            say(asks);
        } else if (result === 'picked') {
            reveal(slide.frame.querySelector('.ls-screen-only .ls-sel') && slide.frame.querySelector('.ls-screen-only .ls-baskets'));
        } else if (slide.sort.isDone()) {
            reveal(slide.why);
            celebrate(slide, spot);
        }

        if (dragged) {
            holdFocus();
        }

        if (result === 'right') {
            say(slide.sort.isDone() ? textOf([slide.why]) : `${words.right}: ${text}`);
        } else if (result === 'wrong') {
            say(`${words.wrong}: ${text}. ${slide.hint.textContent}`);
        }
    };

    const toggleFull = fullScreen(deck, full);
    const loadAll = () => {
        slides.forEach(load);

        return Promise.race([
            Promise.allSettled(slides.map((slide) => slide.picture.decode())),
            new Promise((resolve) => {
                window.setTimeout(resolve, PICTURE_WAIT_MS);
            }),
        ]);
    };
    const print = async (what) => {
        tally('print');
        overview.close();

        if (what === 'slides') {
            await loadAll();
        }

        page.dataset.print = what;
        window.addEventListener('afterprint', () => delete page.dataset.print, { once: true });
        window.print();
    };

    slides.forEach((slide) => {
        const sort = slide.frame.querySelector('[data-sort]');
        const task = slide.frame.querySelector('[data-minutes]');

        if (sort) {
            slide.why.hidden = false;
            slide.sort = startSort(sort, tick, () => {
                const done = slide.sort?.isDone() === true;
                slide.why.classList.toggle('ls-later', !done);
                slide.hint.hidden = done;

                if (slide === now()) {
                    draw();
                }
            }, (answer) => sorted(slide, answer));
        }

        const hooks = {
            words: { ...words.scene, signs: words.signs },
            say: (text) => slide === now() && say(text),
            reveal,
            changed: ({ restarted = false }) => {
                fresh = restarted ? null : { until: performance.now() + TAKE_BACK_MS };
                draw();
            },
            ended: (spot) => {
                sounds.play('right');
                celebrate(slide, spot);

                if (slide.why) {
                    say(`${words.right}. ${textOf([slide.why])}`);
                    reveal(slide.why);
                }
            },
        };

        if (slide.kind === 'cards') {
            slide.work = startCards(slide, hooks);
        }

        slide.follow = startJumps(slide);
        startLive(slide, hooks);

        if (task) {
            slide.clock = taskClock(task, { words, ring: sounds.ring, say });
        }

        slide.options.forEach((option) => {
            option.disabled = false;
        });
    });

    deck.addEventListener('click', (event) => {
        if (event.target.closest('.ls-go')) {
            tally(now().kind === 'lock' ? 'unlock' : 'game');
        }

        const button = event.target.closest('button') ?? event.target.closest('.ls-basket')?.querySelector('[data-place]');

        if (!button || button.disabled) {
            return;
        }

        const slide = now();

        if (button.dataset.option !== undefined) {
            pick(slide, button);
        } else if (button.dataset.card !== undefined) {
            slide.work.press(button);
        } else if (button.closest('.ls-screen-only[data-sort]')) {
            slide.sort.press(button);
        } else if (button.dataset.print) {
            print(button.dataset.print);
        }

        if ((event.detail > 0 && !document.activeElement?.closest('[role="dialog"]')) || document.activeElement === document.body) {
            holdFocus();
        }
    });
    forward.addEventListener('click', next);
    back.addEventListener('click', previous);
    grid.addEventListener('click', toggleOverview);
    sound.addEventListener('click', sounds.toggle);
    full.addEventListener('click', toggleFull);
    exit.addEventListener('click', (event) => {
        if (atEnd() && !event.ctrlKey && !event.metaKey && !event.shiftKey) {
            event.preventDefault();
            leave();
        }
    });

    const keys = {
        ArrowRight: () => next(),
        PageDown: () => next(),
        ' ': () => next(),
        ArrowLeft: previous,
        PageUp: previous,
        Home: () => jump(0),
        End: () => jump(slides.length - 1),
        KeyO: toggleOverview,
        KeyF: toggleFull,
        KeyM: sounds.toggle,
        Escape: overview.close,
    };

    document.addEventListener('keydown', (event) => {
        const act = ink.act(event) ?? keys[event.key] ?? keys[event.code];

        if (!act || event.defaultPrevented || event.ctrlKey || event.altKey || event.metaKey) {
            return;
        }

        if ((event.key === ' ' && event.target.closest?.(PRESSED)) || (!['PageUp', 'PageDown', 'Escape'].includes(event.key) && event.target.closest?.(BUSY))) {
            return;
        }

        event.preventDefault();

        if (!event.repeat) {
            act();
        }
    });

    let touch = null;
    stage.addEventListener('touchstart', (event) => {
        touch = event.touches.length === 1 && !ink.isOn() && !event.target.closest('[data-sort], [data-grip], [data-live][role="group"]') ? [event.touches[0].clientX, event.touches[0].clientY] : null;
    }, { passive: true });
    stage.addEventListener('touchend', (event) => {
        if (touch === null || overview.isOpen()) {
            return;
        }

        const across = event.changedTouches[0].clientX - touch[0];
        const down = event.changedTouches[0].clientY - touch[1];

        if (Math.abs(across) > SWIPE_PX && Math.abs(across) > 2 * Math.abs(down)) {
            (across < 0 ? next : previous)();
        }
    }, { passive: true });

    window.addEventListener('beforeprint', () => slides.forEach(load));
    window.addEventListener('hashchange', () => {
        const asked = HASH.exec(location.hash);

        if (asked) {
            jump(Number(asked[1]) - 1);
        }
    });

    const wanted = new URLSearchParams(location.search).get('print');
    tally('present');
    [part('bar'), sound, part('time')].forEach((node) => {
        node.hidden = false;
    });
    show(Number(HASH.exec(location.hash)?.[1] ?? 1) - 1);
    wake = hideWhenIdle(deck, [part('top'), part('bar')], () => overview.isOpen() || ink.isOn() || (now().kind === 'quiz' && !answered(now())) || (now().work !== null && !now().work.isDone()));
    keepAwake();
    new ResizeObserver(() => window.requestAnimationFrame(() => fit(now()))).observe(stage);
    Promise.allSettled(WEIGHTS.map((weight) => document.fonts.load(`${weight} 20px Onest`))).then(() => {
        slides.forEach((slide) => {
            slide.fitted = null;
        });
        fit(now());
    });
    page.classList.add('lesson-live', 'lesson-ready');

    if (wanted === 'plan' && over.querySelector('[data-print="plan"]')) {
        document.fonts.ready.then(() => print(wanted));
    }
}
