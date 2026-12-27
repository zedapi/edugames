const WRONG_MS = 1200;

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
        render: (placed) => {
            rows.forEach((row, key) => row.lastElementChild.replaceWith(placed.has(key) ? solved.get(key) : holes[key]));
            pool.replaceChildren(...kept.filter((key) => !placed.has(key)).map((key) => pieces.get(key)));
        },
    };
}

export function startSort(root, tick, changed) {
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

    const render = () => {
        const held = root.contains(document.activeElement) ? document.activeElement : null;
        pieces.forEach((button, key) => {
            button.classList.toggle('ls-sel', selected === key);
            button.classList.toggle('ls-bad', wrong === key);

            if (root.dataset.sort !== 'order') {
                button.setAttribute('aria-pressed', String(selected === key));
            }
        });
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
            render();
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
                return settle(key, key === placed.size);
            }

            selected = selected === key ? null : key;

            return 'picked';
        }

        return selected === null ? 'nothing' : settle(selected, board.fits(selected, Number(button.dataset.place)));
    };

    render();

    return {
        isDone,
        press: (button) => {
            window.clearTimeout(timer);
            wrong = null;
            const key = button.dataset.piece === undefined ? selected : Number(button.dataset.piece);
            const result = act(button);
            render();

            return { result, text: key === null ? '' : pieces.get(key).textContent.trim() };
        },
        finish: () => {
            before = [...placed];
            pieces.forEach((_, key) => placed.add(key));
            selected = null;
            wrong = null;
            window.clearTimeout(timer);
            render();
        },
        reopen: () => {
            placed.clear();
            before.forEach((key) => placed.add(key));
            render();
        },
    };
}
