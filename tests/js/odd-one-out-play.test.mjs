import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/odd-one-out/script.js', import.meta.url), 'utf8');
const between = (from, to) => source.slice(source.indexOf(from), source.indexOf(to));
const methods = [
    between('    renderQuestion(moveFocus) {', '    setItemsDisabled(disabled) {'),
    between('    renderReview() {', '    setRankStatus(message) {'),
].join('\n');

const BAD = 'Picture unavailable';

function makeNode(tag) {
    const listeners = {};
    const node = {
        tagName: String(tag).toUpperCase(),
        className: '',
        textContent: '',
        children: [],
        attributes: {},
        parent: null,
        hidden: false,
        classList: { set: new Set(), add(name) { this.set.add(name); } },
        setAttribute(name, value) { node.attributes[name] = String(value); },
        getAttribute(name) { return node.attributes[name] ?? null; },
        addEventListener(type, handler) { listeners[type] = handler; },
        fire(type) { listeners[type]?.(); },
        appendChild(child) { child.parent = node; node.children.push(child); return child; },
        append(...items) { items.forEach((item) => (item.isFragment ? item.children.forEach((c) => node.appendChild(c)) : node.appendChild(item))); },
        replaceChildren(...items) { node.children = []; node.append(...items); },
        replaceWith(other) { node.parent.children[node.parent.children.indexOf(node)] = other; other.parent = node.parent; },
        querySelector: () => null,
        focus() {},
    };

    return node;
}

function harness() {
    const document = {
        createElement: makeNode,
        createDocumentFragment: () => ({ ...makeNode('fragment'), isFragment: true }),
        getElementById: () => makeNode('div'),
        querySelector: () => null,
    };
    const context = { document, byId: () => makeNode('div') };
    vm.runInNewContext(`class Play { ${methods} }; this.Play = Play;`, context);

    const play = new context.Play();
    play.labels = { imageUnavailable: BAD, optionPosition: 'Item :number', reviewOdd: 'Odd', reviewPicked: 'Picked' };
    play.stage = makeNode('div');
    play.pick = () => {};
    play.icon = () => makeNode('svg');

    return { play, document };
}

const find = (node, predicate) => {
    if (predicate(node)) return node;
    for (const child of node.children) {
        const hit = find(child, predicate);
        if (hit) return hit;
    }

    return null;
};

const question = (options, extra = {}) => ({ id: 1, prompt: 'Which?', imageUrl: '', options, ...extra });

describe('Odd One Out play: an image-only item', () => {
    const render = (options, extra = {}) => {
        const { play } = harness();
        play.questions = [question(options, extra)];
        play.index = 0;
        play.renderQuestion(false);

        return {
            card: play.stage.children[0],
            grid: find(play.stage, (n) => n.className.split(' ').includes('oo-grid')),
        };
    };

    it('marks the card and the grid as a picture question so the four cards share one screen', () => {
        const pictures = render([
            { id: 1, text: '', imageUrl: '/a.png' },
            { id: 2, text: '', imageUrl: '/b.png' },
        ]);

        assert.equal(pictures.card.className, 'oo-card oo-card--images');
        assert.equal(pictures.grid.className, 'oo-grid oo-grid--images');

        const words = render([
            { id: 1, text: 'cat', imageUrl: '' },
            { id: 2, text: 'dog', imageUrl: '' },
        ]);

        assert.equal(words.card.className, 'oo-card');
        assert.equal(words.grid.className, 'oo-grid');
    });

    it('marks a question whose every picture is missing, and one that only the question itself illustrates', () => {
        const missing = render([
            { id: 1, text: '', imageUnavailable: true },
            { id: 2, text: '', imageUnavailable: true },
        ]);

        assert.equal(missing.card.className, 'oo-card oo-card--images');
        assert.equal(missing.grid.className, 'oo-grid oo-grid--images');

        const illustrated = render(
            [
                { id: 1, text: 'cat', imageUrl: '' },
                { id: 2, text: 'dog', imageUrl: '' },
            ],
            { imageUrl: '/question.png' },
        );

        assert.equal(illustrated.card.className, 'oo-card oo-card--images');
        assert.equal(illustrated.grid.className, 'oo-grid oo-grid--images');

        const lostIllustration = render(
            [
                { id: 1, text: 'cat', imageUrl: '' },
                { id: 2, text: 'dog', imageUrl: '' },
            ],
            { imageUnavailable: true },
        );

        assert.equal(lostIllustration.card.className, 'oo-card oo-card--images');
        assert.equal(lostIllustration.grid.className, 'oo-grid oo-grid--images');
    });

    it('names a picture item by its position and appends the unavailable note when the server flags it', () => {
        const { grid } = render([
            { id: 1, text: '', imageUrl: '/a.png' },
            { id: 2, text: '', imageUnavailable: true },
        ]);

        assert.equal(grid.children[0].getAttribute('aria-label'), 'Item 1');
        assert.equal(grid.children[1].getAttribute('aria-label'), `Item 2. ${BAD}`);
    });

    it('swaps a picture that fails to load for the unavailable note and names the item with it', () => {
        const { grid } = render([{ id: 1, text: '', imageUrl: '/a.png' }]);
        const button = grid.children[0];
        const image = find(button, (n) => n.tagName === 'IMG');

        image.fire('error');

        assert.equal(find(button, (n) => n.tagName === 'IMG'), null);
        assert.equal(find(button, (n) => n.className === 'oo-image-unavailable').textContent, BAD);
        assert.equal(button.getAttribute('aria-label'), `Item 1. ${BAD}`);
    });
});

describe('Odd One Out play: the end-of-round review', () => {
    it('shows a thumbnail for each picture item of a missed question and none for a word item', () => {
        const misses = [
            { prompt: 'Which?', picked: 'Item 1', pickedImage: '/picked.png', odd: 'Item 3', oddImage: '/odd.png' },
            { prompt: 'And?', picked: 'cat', pickedImage: '', odd: 'dog', oddImage: '' },
        ];
        const list = makeNode('ul');
        const empty = makeNode('p');
        const context = { document: { querySelector: (s) => (s === '[data-review-list]' ? list : empty), createElement: makeNode, createDocumentFragment: () => ({ ...makeNode('fragment'), isFragment: true }) } };
        vm.runInNewContext(`class Play { ${methods} }; this.Play = Play;`, context);
        const review = new context.Play();
        review.labels = { reviewOdd: 'Odd', reviewPicked: 'Picked' };
        review.misses = misses;
        review.questions = misses;
        review.score = 0;
        review.renderReview();

        const images = (item) => item.children.flatMap((p) => p.children).filter((n) => n.tagName === 'IMG').map((n) => n.src);

        assert.deepEqual(images(list.children[0]), ['/odd.png', '/picked.png']);
        assert.deepEqual(images(list.children[1]), []);
    });
});
