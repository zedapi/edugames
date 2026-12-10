import { createBook } from '@openpageflip/core';

// The reader only holds the two visible pages. A temporary four-page book gives
// the fold engine the current and destination spreads without downloading a book.
export function turnPages(host, before, after, direction, spread) {
    const root = document.createElement('div');
    root.className = 'lr-turn-book';
    root.setAttribute('aria-hidden', 'true');
    const ordered = direction > 0 ? [...before, ...after] : [...after, ...before];
    for (const source of ordered) {
        const face = document.createElement('div');
        face.className = 'lr-turn-face';
        if (source) face.appendChild(source);
        root.appendChild(face);
    }
    host.appendChild(root);
    const width = host.offsetWidth / (spread ? 2 : 1);
    const height = host.offsetHeight;
    if (!width || !height) {
        root.remove();
        return { done: Promise.resolve(), cancel() {} };
    }
    let book;
    try {
        book = createBook(root, {
            width, height, size: 'stretch', layout: spread ? 'spread' : 'single',
            startPage: direction > 0 ? 0 : (spread ? 2 : 1),
            autoSize: false, flipDuration: 550, shadows: true, shadowOpacity: 0.35,
            click: 'off', drag: false, swipe: false, hover: false,
        });
    } catch (error) {
        root.remove();
        throw error;
    }
    let destroyed = false;
    const cancel = () => {
        if (destroyed) return;
        destroyed = true;
        book.destroy();
        root.remove();
    };
    const done = (direction > 0 ? book.flipNext('bottom') : book.flipPrev('bottom'))
        .finally(cancel);
    return { done, cancel };
}
