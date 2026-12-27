const PLACE_DELAY_MS = 110;
const SETTLE_MS = 430;
const TOUCH_HOLD_MS = 10000;
const PRESS_WAIT_MS = 1000;
const SWIPE_PX = 40;
const LIGHTS_RUN_MS = 1500;

const calm = window.matchMedia('(prefers-reduced-motion: reduce)');

function loadPicture(card) {
    const picture = card.querySelector('img');

    picture.loading = 'eager';

    if (picture.dataset.src) {
        picture.srcset = picture.dataset.srcset;
        picture.src = picture.dataset.src;
        delete picture.dataset.src;
        delete picture.dataset.srcset;
    }

    return picture.decode().catch(() => {});
}

function createRow(node, { isHeld, onTurn }) {
    const list = node.querySelector('[data-turn-cards]');
    const places = [...node.querySelectorAll('[data-turn-place]')];
    const queue = [...document.adoptNode(node.querySelector('template').content).children];
    const bar = node.querySelector('[data-turn-bar]');
    const pending = new Map();
    let firstPlace = 0;
    let latest = 0;
    let isDue = false;
    let heldAt = null;

    const shownPlaces = () => places.filter((place) => place.getClientRects().length > 0);

    function later(run, delay) {
        const timer = setTimeout(() => {
            pending.delete(timer);
            run();
        }, delay);

        pending.set(timer, run);
    }

    function finish() {
        while (pending.size > 0) {
            const [timer, run] = pending.entries().next().value;

            clearTimeout(timer);
            pending.delete(timer);
            run();
        }
    }

    function loadAhead(direction) {
        const count = Math.min(shownPlaces().length, queue.length);
        const next = direction > 0 ? queue.slice(0, count) : queue.slice(queue.length - count);

        return Promise.all(next.map(loadPicture));
    }

    function fillPlaces() {
        const shown = shownPlaces();

        if (shown.length === 0 || places.every((place) => shown.includes(place) === (place.childElementCount > 0))) {
            return;
        }

        finish();
        places.forEach((place) => {
            const card = place.firstElementChild;

            if (!shown.includes(place) && card) {
                card.remove();
                queue.unshift(card);
            } else if (shown.includes(place) && !card && queue.length > 0) {
                loadPicture(queue[0]);
                place.append(queue.shift());
            }
        });
    }

    function replace(place, leaving, coming) {
        place.append(coming);

        if (calm.matches) {
            leaving.remove();

            return;
        }

        leaving.inert = true;
        leaving.classList.add('is-leaving');
        coming.classList.add('is-coming');
        later(() => {
            leaving.remove();
            leaving.inert = false;
            leaving.classList.remove('is-leaving');
            coming.classList.remove('is-coming');
        }, SETTLE_MS);
    }

    function restartBar() {
        bar.style.animation = 'none';
        bar.getAnimations();
        bar.style.animation = '';
        heldAt = isHeld() ? bar.getAnimations().map((animation) => [animation, animation.currentTime]) : null;
    }

    function swap(direction) {
        finish();

        const shown = shownPlaces();
        const count = Math.min(shown.length, queue.length);

        isDue = false;
        restartBar();

        if (count === 0) {
            return;
        }

        if (direction < 0) {
            firstPlace -= count;
        }

        const turning = Array.from({ length: count }, (_, index) => shown.at((firstPlace + index) % shown.length));
        const coming = direction > 0 ? queue.splice(0, count) : queue.splice(-count);
        const leaving = turning.map((place) => place.firstElementChild);

        coming.forEach(loadPicture);

        if (direction > 0) {
            firstPlace += count;
            queue.push(...leaving);
        } else {
            queue.unshift(...leaving);
        }

        turning.forEach((place, index) => {
            const change = () => replace(place, leaving[index], coming[index]);

            if (index === 0 || calm.matches) {
                change();
            } else {
                later(change, index * PLACE_DELAY_MS);
            }
        });
        onTurn(node);
    }

    async function turnWhenReady(direction) {
        const request = ++latest;

        finish();
        await Promise.race([
            loadAhead(direction),
            new Promise((done) => {
                setTimeout(done, PRESS_WAIT_MS);
            }),
        ]);

        if (request === latest) {
            swap(direction);
        }
    }

    async function turnWhenDue() {
        const request = latest;

        await loadAhead(1);

        if (isDue && request === latest && !isHeld()) {
            swap(1);
        }
    }

    bar.addEventListener('animationend', ({ animationName }) => {
        if (animationName === 'home-hero-ahead') {
            loadAhead(1);
        } else {
            isDue = true;
            turnWhenDue();
        }
    });

    node.querySelectorAll('[data-turn-arrow]').forEach((arrow) => {
        const direction = Number(arrow.dataset.turnArrow);

        arrow.addEventListener('pointerenter', () => loadAhead(direction));
        arrow.addEventListener('click', () => turnWhenReady(direction));
    });

    let start = null;
    let isSwiped = false;

    list.addEventListener('pointerdown', ({ clientX, isPrimary }) => {
        start = isPrimary ? clientX : null;
        isSwiped = false;
    });
    list.addEventListener('pointercancel', () => {
        start = null;
    });
    window.addEventListener('pointerup', ({ clientX }) => {
        if (start !== null && Math.abs(clientX - start) > SWIPE_PX) {
            isSwiped = true;
            setTimeout(() => {
                isSwiped = false;
            });
            turnWhenReady(clientX < start ? 1 : -1);
        }

        start = null;
    });
    list.addEventListener('click', (event) => {
        if (isSwiped) {
            event.preventDefault();
            event.stopPropagation();
        }
    }, { capture: true });

    fillPlaces();
    new ResizeObserver(fillPlaces).observe(list);
    node.querySelector('[data-turn-controls]').hidden = queue.length === 0;

    return {
        hold() {
            heldAt = bar.getAnimations().map((animation) => [animation, animation.currentTime]);
        },
        resume() {
            heldAt?.forEach(([animation, time]) => {
                animation.currentTime = time;
            });
            heldAt = null;

            if (isDue) {
                turnWhenDue();
            }
        },
    };
}

function watchField(hero, onPanel) {
    const field = hero.querySelector('[role="combobox"]');

    if (!field) {
        return;
    }

    const words = field.placeholder;
    const pen = document.createElement('canvas').getContext('2d');

    function fitPlaceholder() {
        const { font, paddingLeft, paddingRight } = getComputedStyle(field);

        pen.font = font;

        const room = field.clientWidth - Number.parseFloat(paddingLeft) - Number.parseFloat(paddingRight);

        if (field.value === '') {
            field.placeholder = pen.measureText(words).width > room ? field.dataset.shortPlaceholder : words;
        }
    }

    document.fonts.ready.then(fitPlaceholder);
    new ResizeObserver(fitPlaceholder).observe(field);
    new MutationObserver(() => onPanel(field.getAttribute('aria-expanded') === 'true'))
        .observe(field, { attributeFilter: ['aria-expanded'] });
}

export function startCardTurns(hero) {
    const stage = hero.querySelector('[data-turn-stage]');
    const reasons = new Set();
    let rows = [];

    function hold(reason, isOn) {
        const wasHeld = reasons.size > 0;

        reasons[isOn ? 'add' : 'delete'](reason);
        hero.classList.toggle('is-stopped', reasons.has('paused') || reasons.has('hidden'));

        if (wasHeld === reasons.size > 0) {
            return;
        }

        if (!wasHeld) {
            rows.forEach((row) => row.hold());
        }

        hero.classList.toggle('is-held', !wasHeld);

        if (wasHeld) {
            rows.forEach((row) => row.resume());
        }
    }

    watchField(hero, (isOpen) => hold('search', isOpen));

    if (!stage) {
        return;
    }

    const bell = stage.querySelector('[data-turn-bell]');
    const pause = stage.querySelector('[data-turn-pause]');
    let lightsTimer = null;
    let touchTimer = null;

    function ring() {
        if (calm.matches) {
            return;
        }

        bell.classList.remove('is-ringing');
        bell.getAnimations({ subtree: true });
        bell.classList.add('is-ringing');

        if (!reasons.has('paused')) {
            hero.classList.add('is-bright');
            clearTimeout(lightsTimer);
            lightsTimer = setTimeout(() => hero.classList.remove('is-bright'), LIGHTS_RUN_MS);
        }
    }

    hold('hidden', document.hidden);
    rows = [...stage.querySelectorAll('[data-turn-row]')].map((node) => createRow(node, {
        isHeld: () => reasons.size > 0,
        onTurn: () => node.dataset.turnRow === 'games' && ring(),
    }));

    stage.addEventListener('pointerenter', ({ pointerType }) => hold('pointer', pointerType !== 'touch'));
    stage.addEventListener('pointerleave', () => hold('pointer', false));
    stage.addEventListener('focusin', ({ target }) => hold('focus', target.matches(':focus-visible')));
    stage.addEventListener('focusout', () => hold('focus', false));
    stage.addEventListener('pointerdown', ({ pointerType }) => {
        if (pointerType === 'touch') {
            hold('touch', true);
            clearTimeout(touchTimer);
            touchTimer = setTimeout(() => hold('touch', false), TOUCH_HOLD_MS);
        }
    });
    document.addEventListener('visibilitychange', () => hold('hidden', document.hidden));
    new IntersectionObserver(([entry]) => hold('away', !entry.isIntersecting)).observe(stage);

    pause.addEventListener('click', () => {
        const isPaused = !reasons.has('paused');

        pause.setAttribute('aria-label', isPaused ? pause.dataset.labelResume : pause.dataset.labelPause);
        pause.classList.toggle('is-paused', isPaused);
        hold('paused', isPaused);

        if (!isPaused) {
            hold('touch', false);
        }
    });

    hero.classList.add('is-live');
}
