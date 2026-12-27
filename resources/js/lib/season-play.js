const LINGER_MS = 1000;
const RUN_MS = 1600;
const PRESS_GAP_MS = 400;
const LAMPS = 'home-hero-glow';
const LAMPS_SPEED = 2.8;
const SPARKS = 8;
const TREE_TOP = 0.3;
const CONTENT = 'a, button, input, .header-global-search__panel';

export function pieceAt(boxes, x, y) {
    return boxes.find(({ isTree, box: { left, top, width, height } }) => {
        const down = (y - top) / height;
        const reach = (isTree ? Math.max(TREE_TOP, down) : 1) * (width / 2);

        return width > 0 && down >= 0 && down <= 1 && Math.abs(x - left - width / 2) <= reach;
    })?.piece ?? null;
}

export function startSeasonPlay(hero) {
    const garland = hero.querySelector('.home-hero__garland');
    const swags = [...garland.children];
    const tree = hero.querySelector('.home-hero__tree');
    const bell = hero.querySelector('[data-turn-bell]');
    const halos = document.createElement('span');
    const sparks = document.createElement('span');
    const timers = new Map();
    let boxes = null;
    let hand = null;
    let frame = null;
    let current = null;
    let release = null;
    let pressedAt = -PRESS_GAP_MS;

    halos.className = 'home-hero__halos';
    halos.append(...swags.map(() => document.createElement('span')));
    garland.append(halos);
    sparks.className = 'home-hero__sparks';
    sparks.append(...Array.from({ length: SPARKS }, () => document.createElement('span')));

    const light = (piece, isOn) => {
        [piece, halos.children[swags.indexOf(piece)]].forEach((node) => node?.classList.toggle('is-awake', isOn));
        piece.getAnimations({ subtree: true })
            .filter(({ animationName }) => animationName === LAMPS)
            .forEach((lamps) => {
                lamps.playbackRate = isOn ? LAMPS_SPEED : 1;
            });
    };

    const wake = (piece) => {
        clearTimeout(timers.get(piece));
        light(piece, true);
    };

    const rest = (piece, delay) => {
        clearTimeout(timers.get(piece));
        timers.set(piece, setTimeout(() => light(piece, false), delay));
    };

    const scatter = (piece, isStrong) => {
        if (sparks.parentNode !== piece || sparks.getAnimations({ subtree: true }).length === 0) {
            sparks.classList.toggle('is-many', isStrong);
            piece.append(sparks);
        } else if (isStrong) {
            sparks.classList.add('is-many');
        }
    };

    const swing = (piece, isStrong) => {
        const name = piece === bell ? 'is-ringing' : 'is-swinging';

        if (!isStrong && piece.getAnimations().length > 0) {
            return;
        }

        piece.classList.remove(name);
        piece.getAnimations();
        piece.classList.add(name);
        piece.classList.toggle('is-strong', isStrong);

        if (piece === tree || (isStrong && piece !== bell)) {
            scatter(piece, isStrong);
        }
    };

    const answer = (piece, isStrong) => {
        swing(piece, isStrong);

        if (piece !== bell) {
            wake(piece);

            return;
        }

        swags.forEach((swag) => {
            wake(swag);
            rest(swag, RUN_MS);

            if (isStrong) {
                swing(swag, false);
            }
        });
    };

    const touch = (piece, isStrong = false) => {
        clearTimeout(release);

        if (piece === current && !isStrong) {
            return;
        }

        if (current !== null && current !== bell && current !== piece) {
            rest(current, LINGER_MS);
        }

        current = piece;

        if (piece !== null) {
            answer(piece, isStrong);
        }
    };

    const under = ({ x, y, target }) => {
        if (target.closest(CONTENT)) {
            return null;
        }

        boxes ??= [tree, bell, ...swags]
            .filter((piece) => piece !== null)
            .map((piece) => ({ piece, isTree: piece === tree, box: piece.getBoundingClientRect() }));

        return pieceAt(boxes, x, y);
    };

    const look = () => {
        frame = null;
        touch(hand && under(hand));
    };

    const leave = () => {
        hand = null;
        look();
    };

    hero.addEventListener('pointerenter', () => {
        boxes = null;
    });
    hero.addEventListener('pointermove', ({ pointerType, clientX: x, clientY: y, target }) => {
        if (pointerType !== 'touch') {
            hand = { x, y, target };
            frame ??= requestAnimationFrame(look);
        }
    });
    hero.addEventListener('pointerleave', () => hand && leave());
    hero.addEventListener('animationend', ({ target, pseudoElement }) => pseudoElement === '' && target.classList.remove('is-swinging'));
    hero.addEventListener('mousedown', (event) => {
        if (event.detail > 1 && under({ x: event.clientX, y: event.clientY, target: event.target }) !== null) {
            event.preventDefault();
        }
    });
    hero.addEventListener('click', ({ clientX: x, clientY: y, target, timeStamp }) => {
        const piece = timeStamp - pressedAt < PRESS_GAP_MS ? null : under({ x, y, target });

        if (piece === null) {
            return;
        }

        pressedAt = timeStamp;
        touch(piece, true);

        if (hand === null) {
            release = setTimeout(() => touch(null), RUN_MS - LINGER_MS);
        }
    });
    window.addEventListener('resize', () => {
        boxes = null;
    });
    window.addEventListener('scroll', () => {
        boxes = null;

        if (hand) {
            leave();
        }
    }, { capture: true, passive: true });
    document.addEventListener('visibilitychange', () => document.hidden && leave());
}
