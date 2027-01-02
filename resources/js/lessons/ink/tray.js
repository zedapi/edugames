import { startSurface } from './surface.js';

const INK = { ink: '#14183A', red: '#D92D20', blue: '#2340E6', green: '#067647' };
const MARKS = { yellow: '#FFCC00', green: '#1FC16B', pink: '#F43F8E' };
const WIDTHS = { thin: 5, middle: 9, thick: 16 };
const MARK_WIDTH = 36;
const RUB_RADIUS = 22;
const HALF = 0.5;
const STEP = 0.125;
const LIFTED = 0.92;

function startCurtain(curtain, { moved }) {
    const grip = curtain.querySelector('[data-grip]');
    const [more, less] = ['more', 'less'].map((way) => curtain.querySelector(`[data-curtain="${way}"]`));
    let edge = null;
    let held = null;

    const draw = () => {
        curtain.hidden = edge === null;
        curtain.style.setProperty('--edge', `${(edge ?? HALF) * 100}%`);
        more.disabled = edge === 0;
    };
    const set = (next) => {
        edge = next === null || next >= LIFTED ? null : Math.max(0, next);
        draw();
        moved(edge);
    };
    const drop = () => {
        if (held !== null) {
            held = null;
            curtain.classList.remove('is-held');
            set(edge);
        }
    };

    grip.addEventListener('pointerdown', (event) => {
        if (event.button !== 0 || event.target.closest('button')) {
            return;
        }

        const box = curtain.parentElement.getBoundingClientRect();
        held = { id: event.pointerId, top: box.top + event.clientY - curtain.getBoundingClientRect().top, height: box.height };
        curtain.classList.add('is-held');
        grip.setPointerCapture(event.pointerId);
        event.preventDefault();
    });
    grip.addEventListener('pointermove', (event) => {
        if (held?.id === event.pointerId) {
            edge = Math.max(0, Math.min(1, (event.clientY - held.top) / held.height));
            draw();
        }
    });
    ['pointerup', 'pointercancel', 'lostpointercapture'].forEach((name) => grip.addEventListener(name, drop));
    more.addEventListener('click', () => set(edge - STEP));
    less.addEventListener('click', () => set(edge + STEP));

    return {
        isDown: () => edge !== null,
        set,
        show: (next) => {
            held = null;
            curtain.classList.remove('is-held');
            edge = next;
            draw();
        },
    };
}

const noInk = { act: () => undefined, closeBoard: () => false, isOn: () => false, rest: () => {}, show: () => {} };

export function startInk(deck, { say, back, forward, wake }) {
    if (!window.PointerEvent || !window.ResizeObserver) {
        return noInk;
    }

    const part = (name) => deck.querySelector(`[data-part="${name}"]`);
    const [tray, layer, board, grounds, bar] = ['tray', 'ink', 'board', 'grounds', 'bar'].map(part);
    const words = JSON.parse(tray.dataset.words);
    const openers = [...deck.querySelectorAll('[data-pen]')];
    const all = (name, inside = tray) => [...inside.querySelectorAll(`[data-${name}]`)];
    const named = (name) => tray.querySelector(`[data-ink="${name}"]`);
    const ways = tray.querySelector('.lesson-ways');
    const kept = new WeakMap();
    const chosen = { tool: 'pen', pen: 'ink', mark: 'yellow', width: 'middle', ground: 'squared' };
    let slide = null;
    let on = false;
    let resting = false;
    let cameFrom = null;
    let render = () => {};

    const of = (one) => {
        if (!kept.has(one)) {
            kept.set(one, { slide: [], board: [], curtain: null });
        }

        return kept.get(one);
    };
    const onBoard = () => !board.hidden;
    const nameOf = (button) => button.getAttribute('aria-label');
    const surface = startSurface(part('surface'), {
        brush: (rubbing) => {
            if (rubbing || chosen.tool === 'rub') {
                return { kind: 'rub', width: RUB_RADIUS };
            }

            if (chosen.tool === 'laser') {
                return { kind: 'laser' };
            }

            return chosen.tool === 'mark'
                ? { kind: 'mark', colour: MARKS[chosen.mark], width: MARK_WIDTH }
                : { kind: 'pen', colour: INK[chosen.pen], width: WIDTHS[chosen.width] };
        },
        changed: () => render(),
        card: () => (slide === null || onBoard() ? null : slide.panel),
    });
    const curtain = startCurtain(part('curtain'), {
        moved: (edge) => {
            of(slide).curtain = edge;
            render();
            say(edge === null ? words.curtain_off : words.curtain_on);
        },
    });

    const press = (button, pressed) => button.setAttribute('aria-pressed', String(pressed));
    const palette = (open) => {
        tray.classList.toggle('is-picking', open);
        named('palette').setAttribute('aria-expanded', String(open));
    };

    render = () => {
        const can = surface.can();
        const kind = chosen.tool === 'mark' ? 'mark' : 'pen';
        const draws = ['pen', 'mark'].includes(chosen.tool);
        const last = document.activeElement;

        layer.dataset.used = chosen.tool;
        tray.dataset.kind = kind;
        tray.style.setProperty('--pen', INK[chosen.pen]);
        tray.style.setProperty('--mark', MARKS[chosen.mark]);
        all('tool').forEach((button) => press(button, button.dataset.tool === chosen.tool));
        all('colour').forEach((button) => press(button, draws && button.dataset.of === chosen.tool && button.dataset.colour === chosen[button.dataset.of]));
        all('width').forEach((button) => press(button, chosen.tool === 'pen' && button.dataset.width === chosen.width));
        all('ground', grounds).forEach((button) => press(button, button.dataset.ground === chosen.ground));
        press(named('board'), onBoard());
        press(named('curtain'), curtain.isDown());
        named('curtain').disabled = onBoard();
        ['undo', 'redo', 'clear'].forEach((name) => {
            named(name).disabled = !can[name];
        });

        if (last?.disabled && tray.contains(last)) {
            tray.focus({ preventScroll: true });
        }
    };

    const use = (tool) => {
        chosen.tool = tool;
        surface.use(tool);
        palette(false);

        if (tool === 'pen') {
            surface.allowFingers();
        }

        render();
    };

    const setBoard = (open) => {
        surface.finish();
        board.hidden = !open;
        grounds.hidden = !open;
        layer.classList.toggle('is-board', open);
        surface.show(open ? of(slide).board : of(slide).slide);
    };

    const toggleBoard = () => {
        setBoard(!onBoard());
        say(onBoard() ? words.board_on : words.board_off);
    };

    const closeBoard = () => {
        if (!onBoard()) {
            return false;
        }

        toggleBoard();

        return true;
    };

    const toggleCurtain = () => {
        if (!onBoard()) {
            curtain.set(curtain.isDown() ? null : HALF);
        }
    };

    const open = () => {
        if (resting) {
            return;
        }

        cameFrom = deck.contains(document.activeElement) ? document.activeElement : deck;
        on = true;
        layer.hidden = false;
        tray.hidden = false;
        ways.append(back, forward);
        deck.classList.add('is-pen');
        openers.forEach((button) => button.setAttribute('aria-expanded', 'true'));
        surface.show(of(slide).slide);
        use('pen');
        tray.focus({ preventScroll: true });
        say(words.on);
        wake();
    };

    const close = () => {
        if (onBoard()) {
            setBoard(false);
        }

        surface.finish();
        on = false;
        palette(false);
        bar.prepend(back);
        bar.append(forward);
        tray.hidden = true;
        deck.classList.remove('is-pen');
        openers.forEach((button) => button.setAttribute('aria-expanded', 'false'));
        (cameFrom.getClientRects().length > 0 ? cameFrom : deck).focus({ preventScroll: true });
        say(words.off);
        wake();
    };

    const history = (name) => {
        if (surface[name]()) {
            say(words[name]);
        }
    };

    const pick = (name, button) => {
        chosen[name] = button.dataset[name];
        render();
        say(nameOf(button));
    };

    const choose = (tool) => {
        use(tool);
        say(nameOf(tray.querySelector(`[data-tool="${tool}"]`)));
    };

    openers.forEach((button) => {
        button.hidden = false;
        button.addEventListener('click', open);
    });
    all('tool').forEach((button) => button.addEventListener('click', () => choose(button.dataset.tool)));
    all('colour').forEach((button) => {
        const { of: kind, colour } = button.dataset;
        button.style.setProperty('--swatch', (kind === 'mark' ? MARKS : INK)[colour]);
        button.addEventListener('click', () => {
            const held = document.activeElement === button;
            chosen[kind] = colour;
            use(kind);
            say(nameOf(button));

            if (held && button.getClientRects().length === 0) {
                named('palette').focus({ preventScroll: true });
            }
        });
    });
    all('width').forEach((button) => button.addEventListener('click', () => {
        const held = document.activeElement === button;
        surface.finish();
        chosen.width = button.dataset.width;
        use('pen');
        say(nameOf(button));

        if (held && button.getClientRects().length === 0) {
            named('palette').focus({ preventScroll: true });
        }
    }));
    all('ground', grounds).forEach((button) => button.addEventListener('click', () => {
        board.dataset.sheet = button.dataset.ground;
        pick('ground', button);
    }));
    named('palette').addEventListener('click', () => {
        palette(true);
        tray.querySelector(`[data-of="${tray.dataset.kind}"]`).focus({ preventScroll: true });
    });
    ['undo', 'redo', 'clear'].forEach((name) => named(name).addEventListener('click', () => history(name)));
    named('board').addEventListener('click', toggleBoard);
    named('curtain').addEventListener('click', toggleCurtain);
    named('done').addEventListener('click', close);

    const pressPen = () => (chosen.tool === 'pen' ? close() : choose('pen'));
    const keys = {
        KeyH: () => choose('mark'),
        KeyE: () => choose('rub'),
        KeyL: () => choose('laser'),
        KeyD: toggleBoard,
        KeyC: toggleCurtain,
        Delete: () => history('clear'),
    };

    const escape = () => {
        if (onBoard()) {
            return closeBoard;
        }

        if (curtain.isDown()) {
            return () => curtain.set(null);
        }

        return on ? close : undefined;
    };

    const act = (event) => {
        if (resting) {
            return undefined;
        }

        if (event.key === 'Escape') {
            return escape();
        }

        if (event.code === 'KeyP') {
            return on ? pressPen : open;
        }

        if (!on) {
            return undefined;
        }

        return event.code === 'KeyZ' ? () => history(event.shiftKey ? 'redo' : 'undo') : keys[event.code];
    };

    return {
        act,
        closeBoard,
        isOn: () => on,
        rest: (still) => {
            surface.finish();
            resting = still;
            tray.inert = still;
            layer.inert = still;
        },
        show: (next) => {
            slide = next;

            if (onBoard()) {
                setBoard(false);
            } else if (!layer.hidden) {
                surface.show(of(slide).slide);
            }

            curtain.show(of(slide).curtain);
            render();
        },
    };
}
