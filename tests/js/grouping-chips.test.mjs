import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { ChipShelf } from '../../resources/js/grouping/chips.js';

const shelf = (change = {}) => new ChipShelf({ width: 200, height: 98, line: 46, gap: 6, marker: 50, ...change });
const crossed = ({ placed, marked, marker, gap, width }) => {
    const all = [...placed.values(), ...(marked ? [{ row: 0, x: 0, width: marker }] : [])];

    return all.some((a, index) => a.x + a.width > width || all.slice(index + 1).some((b) => a.row === b.row && a.x < b.x + b.width + gap && b.x < a.x + a.width + gap));
};
const numbers = (seed) => () => {
    seed = (seed * 16807) % 2147483647;

    return seed / 2147483647;
};

describe('placed cards in a tray', () => {
    it('fill the lowest row first and then the next', () => {
        const chips = shelf();

        [80, 80, 80].forEach((width, id) => chips.add(id, width));
        assert.deepEqual([...chips.placed.values()], [{ row: 0, x: 0, width: 80 }, { row: 0, x: 86, width: 80 }, { row: 1, x: 0, width: 80 }]);
    });

    it('never move once they lie, whatever comes and goes', () => {
        for (let seed = 1; seed <= 300; seed += 1) {
            const random = numbers(seed);
            const chips = shelf({ width: 90 + random() * 400, height: 40 + random() * 200 });
            const all = new Set();

            for (let id = 0; id < 40; id += 1) {
                const before = new Map(chips.placed);

                if (all.size && random() < 0.25) {
                    const gone = [...all][Math.floor(random() * all.size)];

                    all.delete(gone);
                    chips.remove(gone);
                } else {
                    all.add(id);
                    chips.add(id, 40 + random() * 160);
                }

                before.forEach((spot, key) => {
                    if (chips.placed.has(key)) assert.deepEqual(chips.placed.get(key), spot);
                });
                assert.equal(crossed(chips), false);
                assert.deepEqual([...chips.placed.keys(), ...chips.hidden.map(([key]) => key)].sort(), [...all].sort());
            }
        }
    });

    it('give way from the oldest on and leave a place for the count', () => {
        const chips = shelf();

        [80, 80, 80, 80, 80].forEach((width, id) => chips.add(id, width));
        assert.deepEqual([...chips.placed.keys()], [2, 3, 4]);
        assert.deepEqual(chips.placed.get(4), { row: 0, x: 56, width: 80 });
        assert.equal(chips.marked, true);
        assert.equal(chips.hidden.length, 2);
    });

    it('come back when there is room again', () => {
        const chips = shelf({ height: 46 });

        [80, 80, 80].forEach((width, id) => chips.add(id, width));
        assert.deepEqual([...chips.placed.keys()], [2]);
        chips.remove(2);
        assert.deepEqual([...chips.placed.keys()].sort(), [1]);
        assert.equal(chips.hidden.length, 1);
        chips.remove(1);
        assert.deepEqual([...chips.placed.keys()], [0]);
        assert.equal(chips.marked, false);
    });

    it('show the newest card rather than the count when only one fits, and none without a row', () => {
        const chips = shelf({ width: 70, height: 46 });

        chips.add(0, 60);
        chips.add(1, 60);
        assert.deepEqual([[...chips.placed.keys()], chips.marked], [[1], false]);

        const low = shelf({ height: 20 });

        low.add(0, 60);
        assert.deepEqual([low.placed.size, low.hidden.length], [0, 1]);
    });
});
