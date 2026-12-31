import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

/**
 * A grouping set projects one pair per card, so its right side is the group name and repeats once
 * per member. Two right cards reading "Sutemizuvchi" are interchangeable on the board, yet only the
 * one carrying the matching pair id scored: the other cost a move and the points of a wrong turn.
 */

const source = readFileSync(new URL('../../resources/js/match-pairs.js', import.meta.url), 'utf8');

const block = (from, to) => {
    const start = source.indexOf(from);
    const end = source.indexOf(to, start);

    assert.ok(start !== -1 && end > start, `${from.trim().slice(0, 40)} not found`);

    return source.slice(start, end);
};

const harness = `
class Game {
    constructor(pairs) {
        this.pairs = this.normalizePairs(pairs);
        this.totalPairs = this.pairs.length;
        this.openCards = [];
        this.processing = false;
        this.round = 0;
        this.moves = 0;
        this.matchedPairs = 0;
        this.prepare();
    }
    label(key, fallback) { return fallback; }
    prepare() {}
${block('    normalizePairs(rawPairs) {', '    renderDeck() {')}
    isMatch(first, second) {
${block('        const isMatch = ', '\n\n        if (isMatch) {').replace('const isMatch = ', 'return ')}
    }
    deck() { return this.pairs.flatMap((pair) => [this.createDeckCard(pair, 'left'), this.createDeckCard(pair, 'right')]); }
}
Game`;

const Game = vm.runInNewContext(harness, { Array, Object, String, Boolean, Set, Map, console, shuffle: (list) => list });

const groupingSet = [
    { id: 'p1', left: { type: 'image', value: 'https://cdn/cat.webp' }, right: { type: 'text', value: 'Sutemizuvchi' } },
    { id: 'p2', left: { type: 'image', value: 'https://cdn/dog.webp' }, right: { type: 'text', value: 'Sutemizuvchi' } },
    { id: 'p3', left: { type: 'image', value: 'https://cdn/eagle.webp' }, right: { type: 'text', value: 'Qush' } },
];

const cardsOf = (game) => {
    const deck = game.deck();
    const find = (pairId, side) => deck.find((card) => card.pairId === pairId && card.side === side);

    return { find, deck };
};

describe('the matching board', () => {
    it('accepts the other card that reads the same', () => {
        const game = new Game(groupingSet);
        const { find } = cardsOf(game);

        assert.equal(game.isMatch(find('p1', 'left'), find('p2', 'right')), true);
        assert.equal(game.isMatch(find('p2', 'right'), find('p1', 'left')), true);
    });

    it('still accepts the card of the same pair', () => {
        const game = new Game(groupingSet);
        const { find } = cardsOf(game);

        assert.equal(game.isMatch(find('p1', 'left'), find('p1', 'right')), true);
        assert.equal(game.isMatch(find('p3', 'left'), find('p3', 'right')), true);
    });

    it('refuses a card that reads differently', () => {
        const game = new Game(groupingSet);
        const { find } = cardsOf(game);

        assert.equal(game.isMatch(find('p1', 'left'), find('p3', 'right')), false);
        assert.equal(game.isMatch(find('p3', 'left'), find('p2', 'right')), false);
    });

    it('refuses two cards of the same side', () => {
        const game = new Game(groupingSet);
        const { find } = cardsOf(game);

        assert.equal(game.isMatch(find('p1', 'right'), find('p2', 'right')), false);
        assert.equal(game.isMatch(find('p1', 'left'), find('p2', 'left')), false);
    });

    it('keeps a deck of unique pairs matching exactly as before', () => {
        const game = new Game([
            { id: 'u1', left: { type: 'text', value: 'Olma' }, right: { type: 'text', value: 'Apple' } },
            { id: 'u2', left: { type: 'text', value: 'Nok' }, right: { type: 'text', value: 'Pear' } },
        ]);
        const { find } = cardsOf(game);

        assert.equal(game.isMatch(find('u1', 'left'), find('u1', 'right')), true);
        assert.equal(game.isMatch(find('u1', 'left'), find('u2', 'right')), false);
    });
});
