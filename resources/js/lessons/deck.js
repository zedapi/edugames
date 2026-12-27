import { lessonClock, taskClock } from './clock.js';
import { count as tally } from './counters.js';
import { startOverview } from './overview.js';
import { offerRating } from './rating.js';
import { fullScreen, hideWhenIdle, keepAwake } from './screen.js';
import { startSort } from './sort.js';
import { lessonSounds } from './sounds.js';

const SWIPE_PX = 60;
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
        clock: null,
    };
}

export function startDeck(deck) {
    const page = document.documentElement;
    const narrow = window.matchMedia('(max-width: 640px), (max-height: 480px)');
    const words = JSON.parse(deck.dataset.words);
    const part = (name) => deck.querySelector(`[data-part="${name}"]`);
    const frames = [...deck.querySelectorAll('[data-slide]')];
    const slides = frames.map(readSlide);
    const total = Number(deck.dataset.total);
    const tick = deck.querySelector('[data-tick]');
    const [stage, over, back, forward, grid, count, said, exit, sound, full] = ['stage', 'over', 'back', 'forward', 'grid', 'count', 'said', 'exit', 'sound', 'full'].map(part);
    const sounds = lessonSounds(JSON.parse(deck.dataset.sounds), sound, words);
    const time = lessonClock(part('time'));
    let at = -1;
    let fresh = null;
    let wake = () => {};

    const now = () => slides[at];
    const say = (text) => {
        said.textContent = text;
    };
    const rightOption = (slide) => slide.options.findIndex((option) => option.dataset.right !== undefined);
    const answered = (slide) => slide.opened > 0 || slide.picked.includes(rightOption(slide));
    const complete = (slide) => slide.opened >= slide.steps
        || (slide.kind === 'quiz' && answered(slide))
        || (slide.kind === 'sort' && slide.sort.isDone());
    const holdFocus = () => deck.focus({ preventScroll: true });
    const reveal = (node) => {
        if (narrow.matches) {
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

    const draw = () => {
        const slide = now();
        slide.stepped.forEach((node) => node.classList.toggle('ls-later', Number(node.dataset.step) > slide.opened));
        slide.table?.classList.toggle('ls-wait', slide.opened === 0);

        if (slide.kind === 'quiz') {
            drawQuiz(slide);
        }

        back.disabled = at === 0;
        forward.disabled = slide.kind === 'lock';
        forward.textContent = at === slides.length - 1 && complete(slide) && slide.kind !== 'lock' ? words.end : words.forward;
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
        }

        draw();
        frames.forEach((frame, order) => frame.classList.toggle('ls-on', order === at));
        slide.frame.classList.toggle('ls-fresh', !first);
        count.textContent = `${at + 1} / ${total}`;
        History.prototype.replaceState.call(window.history, window.history.state, '', at === 0 ? location.pathname : `#s=${at + 1}`);
        loadAhead();

        if (slide.kind === 'quiz') {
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
            say(words.slide.replace(':number', at + 1).replace(':title', slide.title));
        }

        if (held || document.activeElement === document.body || document.activeElement?.disabled) {
            holdFocus();
        }

        wake();
    };

    const open = (slide) => {
        fresh = { until: performance.now() + TAKE_BACK_MS, said: said.textContent };
        slide.opened += 1;

        if (slide.kind === 'sort') {
            slide.sort.finish();
            say(textOf([slide.why]));
            reveal(slide.why);
        }

        draw();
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

        now().opened -= 1;
        now().sort?.reopen();
        say(fresh.said);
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
            holdFocus();
            wake();
        },
    });

    const next = (event) => {
        if (overview.isOpen()) {
            overview.close();

            return;
        }

        const slide = now();
        time.start();

        if (!complete(slide)) {
            open(slide);
        } else if (at < slides.length - 1) {
            show(at + 1);
        } else if (event && slide.kind !== 'lock') {
            offerRating(deck).then(() => location.assign(exit.href));
        }
    };

    const previous = () => {
        if (overview.isOpen()) {
            overview.close();
        } else if (!takeBack() && at > 0) {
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
        say(`${right ? words.right : words.wrong}. ${textOf([slide.whys[index], right ? slide.proof : null].filter(Boolean))}`);
    };

    const sortPress = (slide, button) => {
        const { result, text } = slide.sort.press(button);

        slide.hint.classList.toggle('ls-now', result === 'nothing');

        if (result === 'nothing') {
            say(slide.hint.textContent);
            reveal(slide.hint);
        } else if (result === 'picked') {
            reveal(slide.frame.querySelector('.ls-screen-only .ls-sel') && slide.frame.querySelector('.ls-screen-only .ls-baskets'));
        } else if (slide.sort.isDone()) {
            reveal(slide.why);
        }

        if (result === 'right') {
            say(slide.sort.isDone() ? textOf([slide.why]) : `${words.right}: ${text}`);
        } else if (result === 'wrong') {
            say(`${words.wrong}: ${text}`);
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
            });
        }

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
        } else if (button.closest('.ls-screen-only[data-sort]')) {
            sortPress(slide, button);
        } else if (button.dataset.print) {
            print(button.dataset.print);
        }

        if ((event.detail > 0 && !over.contains(document.activeElement)) || document.activeElement === document.body) {
            holdFocus();
        }
    });
    forward.addEventListener('click', next);
    back.addEventListener('click', previous);
    grid.addEventListener('click', () => overview.toggle());
    sound.addEventListener('click', sounds.toggle);
    full.addEventListener('click', toggleFull);

    const keys = {
        ArrowRight: () => next(),
        PageDown: () => next(),
        ' ': () => next(),
        ArrowLeft: previous,
        PageUp: previous,
        Home: () => jump(0),
        End: () => jump(slides.length - 1),
        KeyO: () => overview.toggle(),
        KeyF: toggleFull,
        KeyM: sounds.toggle,
        Escape: overview.close,
    };

    document.addEventListener('keydown', (event) => {
        const act = keys[event.key] ?? keys[event.code];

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
        touch = event.touches.length === 1 && !event.target.closest('[data-sort]') ? [event.touches[0].clientX, event.touches[0].clientY] : null;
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
    show(Number(HASH.exec(location.hash)?.[1] ?? 1) - 1);
    wake = hideWhenIdle(deck, [part('top'), part('bar')], () => overview.isOpen() || (now().kind === 'quiz' && !answered(now())));
    keepAwake();
    [part('bar'), sound, part('time')].forEach((node) => {
        node.hidden = false;
    });
    page.classList.add('lesson-live', 'lesson-ready');

    if (wanted === 'plan' && over.querySelector('[data-print="plan"]')) {
        document.fonts.ready.then(() => print(wanted));
    }
}
