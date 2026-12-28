import { CHARACTERS } from './show-state.js';

const RISE = [{ opacity: 0, transform: 'translateY(36px)' }, { opacity: 1, transform: 'none' }];
const GROW = [{ opacity: 0, transform: 'scale(0.86)' }, { opacity: 1, transform: 'none' }];
const SETTLE = 'cubic-bezier(0.2, 0.8, 0.2, 1)';
const GLYPH_ROOM = 0.15;
const SVG = 'http://www.w3.org/2000/svg';

export function element(tag, className, ...children) {
    const node = document.createElement(tag);
    node.className = className;
    node.append(...children);
    return node;
}

export function symbol(name, className, size) {
    const node = document.createElementNS(SVG, 'svg');
    const use = document.createElementNS(SVG, 'use');
    use.setAttribute('href', `#${name}`);
    node.setAttribute('class', className);
    node.setAttribute('width', size);
    node.setAttribute('height', size);
    node.setAttribute('aria-hidden', 'true');
    node.append(use);
    return node;
}

export function picture(key, className) {
    const image = document.createElement('img');
    image.className = className;
    image.width = 640;
    image.height = 640;
    image.alt = '';
    image.decoding = 'sync';
    image.src = `art/${key}.webp`;
    image.dataset.key = key;
    return image;
}

export function flag(node, name, value) {
    const text = String(value);
    if (node.dataset[name] === text) {
        return false;
    }
    node.dataset[name] = text;
    return true;
}

export function put(node, value) {
    const text = String(value);
    if (node.textContent === text) {
        return false;
    }
    node.textContent = text;
    return true;
}

export function shrink(node, box, largest, smallest, room = GLYPH_ROOM) {
    let size = largest;
    node.style.fontSize = `${size}px`;
    while (size > smallest && (box.scrollWidth > box.clientWidth || box.scrollHeight > box.clientHeight + size * room)) {
        size -= 2;
        node.style.fontSize = `${size}px`;
    }
    return size;
}

const nameAndBadge = () => [element('span', 'who-name'), element('b', 'bot', symbol('bot', 'bot-icon', 34), element('span', 'bot-word'))];

export function fillWho(node, key, words) {
    if (!node.firstChild) {
        node.append(...nameAndBadge());
    }
    const [name, badge] = node.children;
    put(badge.lastChild, words.bot);
    if (put(name, words.characters[key].name)) {
        name.style.fontSize = '';
        const largest = parseFloat(getComputedStyle(name).fontSize);
        shrink(name, name.parentElement, largest, 28);
    }
}

export function fillNames(list, words) {
    list.forEach(({ name, key }) => fillWho(name, key, words));
    const size = Math.min(...list.map(({ name }) => parseFloat(name.firstChild.style.fontSize)));
    list.forEach(({ name }) => { name.firstChild.style.fontSize = `${size}px`; });
}

export function createParts(root) {
    const calm = window.matchMedia('(prefers-reduced-motion: reduce)');
    const texts = new Map([...root.querySelectorAll('[data-text]')].map((node) => [node.dataset.text, node]));
    const text = (name) => texts.get(name);
    const part = (name) => root.querySelector(`[data-part="${name}"]`);

    function move(node, frames, { elapsed = 0, delay = 0, duration = 420, easing = SETTLE } = {}) {
        if (calm.matches || elapsed >= delay + duration) {
            return;
        }
        node.animate(frames, { duration, delay, easing, fill: 'backwards' }).currentTime = elapsed;
    }

    for (const slot of root.querySelectorAll('[data-robot]')) {
        slot.append(...CHARACTERS.map((key) => picture(key, 'robot-picture')));
        [...slot.children].forEach((image) => { image.hidden = true; });
    }

    return {
        part,
        text,
        move,
        write: (name, value) => put(text(name), value),
        writeFit(name, value, largest, smallest) {
            const node = text(name);
            const changed = put(node, value);
            if (changed) {
                shrink(node, node, largest, smallest);
            }
            return changed;
        },
        writeAbout(name, sentence, key, words, largest, smallest) {
            const node = text(name);
            if (!flag(node, 'about', [sentence, key, words.bot].join('/'))) {
                return;
            }
            const [before, after] = sentence.split(':name');
            node.replaceChildren(before);
            if (key) {
                const [own, badge] = nameAndBadge();
                put(own, words.characters[key].name);
                put(badge.lastChild, words.bot);
                node.append(own, badge, after);
            }
            shrink(node, node, largest, smallest);
        },
        who(name, key, words) {
            root.querySelectorAll(`[data-who="${name}"]`).forEach((node) => fillWho(node, key, words));
        },
        robot(name, key) {
            const slot = root.querySelector(`[data-robot="${name}"]`);
            if (flag(slot, 'shown', key)) {
                [...slot.children].forEach((image) => { image.hidden = image.dataset.key !== key; });
            }
            return slot;
        },
        fill(name, share) {
            root.querySelector(`[data-fill="${name}"]`).style.transform = `scaleX(${Math.min(1, Math.max(0, share)).toFixed(4)})`;
        },
        rise: (node, options) => move(node, RISE, options),
        grow: (node, options) => move(node, GROW, options),
    };
}
