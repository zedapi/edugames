import { scrollerOf } from './layout.js';
import { calm } from './scenes/stage.js';

const WRONG_MS = 1200;
const DRAG_PX = 8;
const EDGE_PX = 56;
const CREEP_PX = 9;
const LANDS_MS = 180;

const numbered = (root, name) => new Map([...root.querySelectorAll(`[data-${name}]`)].map((node) => [Number(node.dataset[name]), node]));

function solvedPiece(button, tick) {
    const node = document.createElement('span');
    const text = document.createElement('b');
    node.className = 'ls-piece ls-ok';
    text.append(...[...button.childNodes].map((child) => child.cloneNode(true)));
    node.append(tick.content.cloneNode(true), text);

    return node;
}

function boardOf(root, pieces, places, tick) {
    const kept = [...pieces.keys()];
    const solved = new Map([...pieces].map(([key, button]) => [key, solvedPiece(button, tick)]));

    if (root.dataset.sort === 'baskets') {
        const pool = root.querySelector('.ls-pool');

        return {
            fits: (key, place) => Number(pieces.get(key).dataset.to) === place,
            goals: () => [...places].map(([place, button]) => ({ node: button.parentElement, place })),
            solved,
            render: (placed) => {
                pool.replaceChildren(...kept.filter((key) => !placed.has(key)).map((key) => pieces.get(key)));
                places.forEach((button, place) => {
                    button.disabled = placed.size === pieces.size;
                    const inside = [...solved.keys()].sort((a, b) => a - b).filter((key) => placed.has(key) && Number(pieces.get(key).dataset.to) === place);
                    button.nextElementSibling.replaceChildren(...inside.map((key) => solved.get(key)));
                });
            },
        };
    }

    if (root.dataset.sort === 'pairs') {
        const rows = [...root.querySelectorAll('li')];
        const mixed = [...places.keys()];
        const matches = new Map([...places].map(([key, button]) => [key, solvedPiece(button, tick)]));

        return {
            fits: (key, place) => key === place,
            goals: (held) => [...(held.dataset.piece === undefined ? pieces : places)].map(([key, node]) => ({ node, place: key })),
            solved,
            render: (placed) => {
                const free = mixed.filter((key) => !placed.has(key));
                rows.forEach((row, key) => row.replaceChildren(...(placed.has(key)
                    ? [solved.get(key), matches.get(key)]
                    : [pieces.get(key), places.get(free.shift())])));
            },
        };
    }

    const rows = [...root.querySelectorAll('li')];
    const holes = rows.map((row) => row.lastElementChild);
    const pool = root.querySelector('.ls-order > div');

    return {
        fits: (key, place) => key === place,
        goals: () => rows.map((node, place) => ({ node, place })),
        solved,
        render: (placed) => {
            rows.forEach((row, key) => row.lastElementChild.replaceWith(placed.has(key) ? solved.get(key) : holes[key]));
            pool.replaceChildren(...kept.filter((key) => !placed.has(key)).map((key) => pieces.get(key)));
        },
    };
}

function dragging(root, { begin, goals, dropped }) {
    let hand = null;
    let moved = false;
    let frame = 0;

    const end = () => {
        const held = hand;
        hand = null;
        window.cancelAnimationFrame(frame);

        if (held?.goals) {
            held.goals.forEach(({ node }) => node.classList.remove('ls-over'));
            held.node.classList.remove('ls-held');
            held.node.style.translate = '';
            root.classList.remove('ls-drags');
        }

        return held;
    };
    const scrolled = () => hand.scroller?.scrollTop ?? 0;
    const under = ({ x, y, goals: all }) => all.find(({ node }) => {
        const box = node.getBoundingClientRect();

        return node.isConnected && x >= box.left && x <= box.right && y >= box.top && y <= box.bottom;
    });
    const follow = () => {
        hand.node.style.translate = `${hand.x - hand.from[0]}px ${hand.y - hand.from[1] + scrolled() - hand.from[2]}px`;
        const goal = under(hand);
        hand.goals.forEach((one) => one.node.classList.toggle('ls-over', one === goal));
    };
    const creep = () => {
        const [top, bottom] = hand.sight;
        const way = hand.y < top + EDGE_PX ? -1 : hand.y > bottom - EDGE_PX ? 1 : 0;

        if (way !== 0) {
            hand.scroller.scrollTop += way * CREEP_PX;
            follow();
        }

        frame = window.requestAnimationFrame(creep);
    };
    const lift = () => {
        begin();
        const scroller = scrollerOf(root.closest('.ls-panel'));
        const bar = root.closest('.lesson-deck').querySelector('[data-part="bar"]').getBoundingClientRect();
        Object.assign(hand, { scroller, goals: goals(hand.node), sight: [0, bar.height > 0 ? Math.min(window.innerHeight, bar.top) : window.innerHeight] });
        hand.from.push(scrolled());
        hand.node.setPointerCapture(hand.id);
        hand.node.classList.add('ls-held');
        root.classList.add('ls-drags');

        if (scroller) {
            creep();
        }
    };

    root.addEventListener('pointerdown', (event) => {
        moved = false;
        const node = event.target.closest('button[data-piece], button.ls-to');

        if (node && !node.disabled && event.button === 0 && hand === null) {
            hand = { id: event.pointerId, node, from: [event.clientX, event.clientY] };
        }
    });
    root.addEventListener('pointermove', (event) => {
        if (hand?.id !== event.pointerId) {
            return;
        }

        Object.assign(hand, { x: event.clientX, y: event.clientY });

        if (!hand.goals && Math.hypot(hand.x - hand.from[0], hand.y - hand.from[1]) < DRAG_PX) {
            return;
        }

        if (!hand.goals) {
            lift();
        }

        follow();
    });
    window.addEventListener('pointerup', (event) => {
        if (hand?.id !== event.pointerId) {
            return;
        }

        moved = hand.goals !== undefined;
        const goal = moved ? under(Object.assign(hand, { x: event.clientX, y: event.clientY })) : undefined;
        const { node } = end();

        if (goal) {
            dropped(node, goal.place);
        }
    });
    root.addEventListener('pointercancel', (event) => hand?.id === event.pointerId && end());
    root.addEventListener('lostpointercapture', (event) => hand?.goals && event.target === hand.node && end());
    root.addEventListener('click', (event) => {
        if (moved && event.detail > 0) {
            event.stopPropagation();
        }

        moved = false;
    }, { capture: true });
    root.addEventListener('dragstart', (event) => event.preventDefault());

    return end;
}

export function startSort(root, tick, changed, answered) {
    const paper = root.cloneNode(true);
    paper.classList.add('ls-paper-only');
    root.before(paper);
    root.classList.add('ls-screen-only');

    const pieces = numbered(root, 'piece');
    const places = numbered(root, 'place');
    const board = boardOf(root, pieces, places, tick);
    const placed = new Set();
    let before = [];
    let selected = null;
    let wrong = null;
    let timer = 0;

    [...pieces.values(), ...places.values()].forEach((button) => {
        button.disabled = false;
    });

    const isDone = () => placed.size === pieces.size;

    const mark = () => pieces.forEach((button, key) => {
        button.classList.toggle('ls-sel', selected === key);
        button.classList.toggle('ls-bad', wrong === key);

        if (root.dataset.sort !== 'order') {
            button.setAttribute('aria-pressed', String(selected === key));
        }
    });

    const render = () => {
        const held = root.contains(document.activeElement) ? document.activeElement : null;
        mark();
        board.render(placed);

        if (held) {
            const next = held.isConnected && !held.disabled ? held : root.querySelector('[data-piece]');
            next?.focus({ preventScroll: true });
        }

        changed();
    };

    const refuse = (key) => {
        window.clearTimeout(timer);
        wrong = key;
        timer = window.setTimeout(() => {
            wrong = null;
            mark();
        }, WRONG_MS);
    };

    const settle = (key, right) => {
        if (!right) {
            refuse(key);

            return 'wrong';
        }

        placed.add(key);
        selected = null;

        return 'right';
    };

    const act = (button) => {
        if (button.dataset.piece !== undefined) {
            const key = Number(button.dataset.piece);

            if (root.dataset.sort === 'order') {
                return settle(key, key === [...pieces.keys()].sort((a, b) => a - b).find((one) => !placed.has(one)));
            }

            selected = selected === key ? null : key;

            return 'picked';
        }

        return selected === null ? 'nothing' : settle(selected, board.fits(selected, Number(button.dataset.place)));
    };

    const clean = () => {
        window.clearTimeout(timer);
        wrong = null;
    };

    const answer = (key, result, dragged = false) => {
        render();
        const piece = result === 'right' ? board.solved.get(key) : null;

        if (piece && !calm()) {
            piece.animate([{ scale: 1 }, { scale: 1.08 }, { scale: 1 }], { duration: LANDS_MS });
        }

        answered({ result, text: key === null ? '' : pieces.get(key).textContent.trim(), spot: piece?.getBoundingClientRect(), dragged });
    };

    const letGo = dragging(root, {
        begin: () => {
            clean();
            selected = null;
            mark();
        },
        goals: board.goals,
        dropped: (node, place) => {
            const [key, spot] = node.dataset.piece === undefined ? [place, Number(node.dataset.place)] : [Number(node.dataset.piece), place];
            answer(key, settle(key, board.fits(key, spot)), true);
        },
    });

    render();

    return {
        isDone,
        press: (button) => {
            clean();
            const key = button.dataset.piece === undefined ? selected : Number(button.dataset.piece);
            answer(key, act(button));
        },
        rehearse: (holds) => {
            const now = new Set(placed);
            const held = document.activeElement;
            const keys = [...pieces.keys()];
            const groups = root.dataset.sort === 'baskets' ? [...places.keys()] : [null];
            const all = groups.every((first) => {
                const order = [...keys].sort((a, b) => (Number(pieces.get(b).dataset.to) === first) - (Number(pieces.get(a).dataset.to) === first) || a - b);
                placed.clear();

                return [null, ...order].every((key) => {
                    if (key !== null) {
                        placed.add(key);
                    }

                    board.render(placed);
                    changed();

                    return holds();
                });
            });
            placed.clear();
            now.forEach((key) => placed.add(key));
            board.render(placed);
            changed();

            if (held !== document.activeElement && root.contains(held)) {
                held.focus({ preventScroll: true });
            }

            return all;
        },
        finish: () => {
            letGo();
            before = [...placed];
            pieces.forEach((_, key) => placed.add(key));
            selected = null;
            clean();
            render();
        },
        reopen: () => {
            placed.clear();
            before.forEach((key) => placed.add(key));
            render();
        },
    };
}
