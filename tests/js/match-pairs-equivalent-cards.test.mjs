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
${block('    resolveOpenCards(round = this.round) {', '    previewAll() {')}
${block('    restart() {', '    startTimer() {')}
    playSound() {}
    updateCardName() {}
    hideCard() {}
    renderDeck() {}
    updateStats() {}
    updateStatus() {}
    updateActionState() {}
    handleWin() { this.completed = true; }
    startTimer() {}
    showEmptyState() {}
    turn(first, second) {
        const before = this.matchedPairs;
        this.openCards = [first, second];
        this.resolveOpenCards();
        return this.matchedPairs === before + 1;
    }
    deck() { return this.pairs.flatMap((pair) => [this.createDeckCard(pair, 'left'), this.createDeckCard(pair, 'right')]); }
}
Game`;

const window = { setTimeout: (run) => run(), clearTimeout() {}, clearInterval() {} };

const Game = vm.runInNewContext(harness, {
    Array, Object, String, Boolean, Set, Map, window, defaultI18n: {}, shuffle: (list) => list,
});

const groupingSet = [
    { id: 'p1', left: { type: 'image', value: 'https://cdn/cat.webp' }, right: { type: 'text', value: 'Sutemizuvchi' } },
    { id: 'p2', left: { type: 'image', value: 'https://cdn/dog.webp' }, right: { type: 'text', value: 'Sutemizuvchi' } },
    { id: 'p3', left: { type: 'image', value: 'https://cdn/eagle.webp' }, right: { type: 'text', value: 'Qush' } },
];

const textPair = (id, left, right) => ({ id, left: { type: 'text', value: left }, right: { type: 'text', value: right } });

const sharedSides = [
    textPair('r1', 'Alpha', 'Xray'),
    textPair('r2', 'Alpha', 'Yard'),
    textPair('r3', 'Bravo', 'Xray'),
    textPair('r4', 'Charlie', 'Zulu'),
    textPair('r5', 'Delta', 'Whisky'),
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

    it('accepts a combination only as often as the set holds it', () => {
        const game = new Game(sharedSides);
        const { find } = cardsOf(game);

        assert.equal(game.turn(find('r1', 'left'), find('r3', 'right')), true);
        assert.equal(game.turn(find('r2', 'left'), find('r1', 'right')), false, 'Alpha-Xray was accepted twice');
        assert.equal(game.turn(find('r2', 'left'), find('r2', 'right')), true);
        assert.equal(game.turn(find('r1', 'right'), find('r3', 'left')), true);
        assert.equal(game.turn(find('r4', 'left'), find('r4', 'right')), true);
        assert.equal(game.turn(find('r5', 'left'), find('r5', 'right')), true);
        assert.equal(game.completed, true);
    });

    it('accepts a repeated combination as often as it repeats', () => {
        const game = new Game([textPair('d1', 'Alpha', 'Xray'), textPair('d2', 'Alpha', 'Xray')]);
        const { find } = cardsOf(game);

        assert.equal(game.turn(find('d1', 'left'), find('d2', 'right')), true);
        assert.equal(game.turn(find('d2', 'left'), find('d1', 'right')), true);
    });

    it('counts every combination again after a restart', () => {
        const game = new Game(sharedSides);
        const { find } = cardsOf(game);

        assert.equal(game.turn(find('r1', 'left'), find('r1', 'right')), true);
        game.restart();
        assert.equal(game.turn(find('r1', 'left'), find('r1', 'right')), true);
    });

    it('keeps values that differ only in case apart', () => {
        const game = new Game([textPair('c1', 'Megawatt', 'MW'), textPair('c2', 'Milliwatt', 'mW')]);
        const { find } = cardsOf(game);

        assert.equal(game.turn(find('c1', 'left'), find('c2', 'right')), false, 'mW was accepted for MW');
        assert.equal(game.turn(find('c2', 'left'), find('c1', 'right')), false);
        assert.equal(game.turn(find('c1', 'left'), find('c1', 'right')), true);
        assert.equal(game.turn(find('c2', 'left'), find('c2', 'right')), true);
    });

    it('lets no card text forge the key of another pair', () => {
        const forged = '\u0001text\u0000';
        const game = new Game([
            textPair('f1', `Alpha${forged}Bravo`, 'Charlie'),
            textPair('f2', 'Alpha', 'Xray'),
            textPair('f3', 'Yard', `Bravo${forged}Charlie`),
        ]);
        const { find } = cardsOf(game);

        assert.equal(game.turn(find('f2', 'left'), find('f3', 'right')), false, 'a forged key was accepted');
        assert.equal(game.turn(find('f1', 'left'), find('f1', 'right')), true);
        assert.equal(game.turn(find('f2', 'left'), find('f2', 'right')), true);
        assert.equal(game.turn(find('f3', 'left'), find('f3', 'right')), true);
        assert.equal(game.completed, true);
    });
});
