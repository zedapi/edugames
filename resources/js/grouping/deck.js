import { renderRich } from '../lib/render-rich.js';
import { BOARD } from './constants.js';
import { fitText, hasFormula, measured } from './text.js';

const PAD = 16;
const LINE = 1.22;
const RISE_MS = 190;
const strong = measured(700);
const plain = measured(600);

const make = (tag, name) => {
    const node = document.createElement(tag);

    node.className = name;

    return node;
};

const sizesFor = (length) => {
    if (length > BOARD.longText) return [16, 17];

    return length > 26 ? [17, 28] : [20, 44];
};

function cardPicture(element, { small = false, sizes = '' } = {}) {
    const image = make('img', small ? 'gg-chip__pic' : 'gg-card__pic');

    image.alt = String(element.text || element.name);
    image.draggable = false;
    image.decoding = 'async';

    if (! small && element.image_srcset) {
        image.sizes = sizes;
        image.srcset = String(element.image_srcset);
    }

    image.src = String((small && element.image_thumb_url) || element.image_url);

    return image;
}

export function shownPicture(element, options, onFail = () => {}) {
    if (element.type !== 'image' || element.lost) return [];

    const image = cardPicture(element, options);

    image.addEventListener('error', () => {
        image.remove();
        onFail();
    }, { once: true });

    return [image];
}

export function createDeck({ pile, element, labels, icon, drag, onRead }) {
    let nodes = new Map();
    let size = null;
    const marks = new Map();
    const isLost = (id) => marks.get(id) ?? element(id).lost;
    const isPresent = (node, id) => [undefined, node].includes(nodes.get(id));

    const readAll = (id) => {
        const button = make('button', 'gg-card__more');

        button.type = 'button';
        button.textContent = labels.read_all;
        button.addEventListener('click', () => onRead(id));

        return button;
    };

    const fit = (node, id) => {
        const item = element(id);
        const text = node.querySelector('.gg-card__text');

        if (! text) return;

        const picture = node.querySelector('.gg-card__pic, .gg-card__lost');
        const length = [...item.text].length;
        const [min, max] = picture ? [16, 22] : sizesFor(length);
        const width = size.width - PAD * 2;
        const height = picture ? Math.max(20, size.height * 0.3) : size.height - 30;
        const measure = length > BOARD.longText && ! picture ? plain : strong;
        const rich = hasFormula(item.text);
        const lost = picture?.matches('.gg-card__lost');
        const found = rich
            ? { size: Math.min(max, Math.max(min, Math.round(size.height * 0.2))), fits: true }
            : fitText({ text: item.text, width, height, min, max, line: LINE, most: picture ? 2 : Infinity, measure });
        let { fits } = found;

        node.querySelector(':scope > .gg-card__more')?.remove();
        text.style.fontSize = `${found.size}px`;
        text.style.removeProperty('-webkit-line-clamp');

        if (rich) {
            const room = () => text.scrollHeight <= height + 1 && text.scrollWidth <= width + 1;
            const ratio = Math.min(height / Math.max(1, text.scrollHeight), width / Math.max(1, text.scrollWidth));

            if (! room()) text.style.fontSize = `${Math.max(16, Math.floor(found.size * ratio))}px`;
            fits = room();
        }

        if (fits || lost) return;

        if (! rich) text.style.webkitLineClamp = String(Math.max(1, Math.floor((height - (picture ? 0 : 46)) / (found.size * LINE))));
        node.append(readAll(id));
    };

    const lose = (node, id) => {
        const item = element(id);
        const lost = make('span', 'gg-card__lost');
        const word = make('span', '');

        word.textContent = labels.image_unavailable;
        lost.append(icon('image'), word);

        if (item.image_url) {
            const again = make('button', 'gg-card__more');

            again.type = 'button';
            again.textContent = labels.load_again;
            again.addEventListener('click', () => {
                lost.replaceWith(picture(node, id));
                node.parentNode?.closest('.gg-board')?.focus({ preventScroll: true });
                fit(node, id);
            });
            lost.append(again);
        }

        node.querySelector('.gg-card__pic')?.remove();
        node.prepend(lost);
        fit(node, id);
    };

    const picture = (node, id) => {
        const image = cardPicture(element(id), { sizes: `${size.width}px` });

        image.addEventListener('error', () => {
            if (! node.contains(image)) return;

            if (isPresent(node, id)) marks.set(id, true);
            lose(node, id);
        }, { once: true });
        image.addEventListener('load', () => {
            if (isPresent(node, id)) marks.set(id, false);
        });
        image.decode?.().catch(() => {});

        return image;
    };

    const build = (id) => {
        const item = element(id);
        const node = make('div', 'gg-card');

        node.dataset.id = String(id);
        node.dataset.pos = '3';

        if (item.text) {
            const text = make('span', 'gg-card__text');

            node.append(text);

            if (hasFormula(item.text)) {
                renderRich(text, item.text, { displayAuto: true });
                new ResizeObserver(() => {
                    if (node.dataset.pos !== '0' || node.closest('.is-idle')) fit(node, id);
                }).observe(text);
            } else {
                text.textContent = item.text;
            }

            if ([...item.text].length > BOARD.longText) node.classList.add('is-long');
        }

        if (item.type === 'image') {
            if (! isLost(id)) node.prepend(picture(node, id));
            else lose(node, id);
        }

        drag.bind(node, id);

        return node;
    };

    return {
        node: (id) => nodes.get(id) ?? null,
        lost: isLost,

        resize(card) {
            size = card;
            nodes.forEach((node, id) => {
                node.querySelector('.gg-card__pic')?.setAttribute('sizes', `${size.width}px`);
                fit(node, id);
            });
        },

        release(id) {
            const node = nodes.get(id);

            nodes.delete(id);
            node?.setAttribute('data-pos', 'flying');

            return node;
        },

        show(ids) {
            const wanted = ids.slice(0, 4);

            nodes.forEach((node, id) => {
                if (wanted.includes(id)) return;

                nodes.delete(id);
                node.dataset.pos = 'out';
                window.setTimeout(() => node.remove(), RISE_MS);
            });
            wanted.filter((id) => ! nodes.has(id)).forEach((id) => {
                const node = build(id);

                nodes.set(id, node);
                pile.append(node);
                fit(node, id);
            });
            void pile.offsetWidth;
            wanted.forEach((id, index) => {
                const node = nodes.get(id);

                if (node.dataset.pos !== String(index)) node.style.transformOrigin = '';
                node.dataset.pos = String(index);
                node.inert = index > 0;
            });
        },

        clear() {
            pile.replaceChildren();
            nodes = new Map();
        },
    };
}
