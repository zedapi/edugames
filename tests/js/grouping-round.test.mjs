import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { apartTexts, Clock, clockText, dealOrders, Round, shuffled, Side } from '../../resources/js/grouping/round.js';

const NOW = { check: 'now', time: 0, hearts: 0, teams: 1 };
const END = { ...NOW, check: 'end' };
const ids = (count) => Array.from({ length: count }, (_, index) => index + 1);
const sideOf = (count, rules = NOW) => new Side({ round: 1, team: 0, order: ids(count), rules });

const sum = (side) => {
    const parts = ['deck', 'held', 'placed', 'checking', 'right', 'back'].map((where) => side.count(where));

    assert.equal(side.deck.length, parts[0]);
    assert.equal(side.held === null ? 0 : 1, parts[1]);
    assert.equal(new Set(side.deck).size, side.deck.length);
    assert.equal(parts.reduce((all, part) => all + part, 0), side.total);
};

const orders = (items) => (items.length < 2
    ? [items]
    : items.flatMap((item, at) => orders([...items.slice(0, at), ...items.slice(at + 1)]).map((rest) => [item, ...rest])));

const answers = (count) => Array.from({ length: 2 ** count }, (_, bits) => Array.from({ length: count }, (_, at) => Boolean(bits & (1 << at))));

const face = (side) => ({
    score: side.score, streak: side.streak, mistakes: side.mistakes, hearts: side.hearts, closed: side.closed,
    deck: side.deck, right: side.count('right'), back: side.count('back'), first: [...side.first],
});

describe('verdicts in any order', () => {
    it('give one result for every order of up to five moves', () => {
        let played = 0;

        for (let count = 1; count <= 5; count += 1) {
            for (const verdicts of answers(count)) {
                let expected = null;

                for (const order of orders(ids(count))) {
                    const side = sideOf(6);

                    ids(count).forEach((at) => {
                        side.place('a', at);
                        sum(side);
                    });

                    const settled = order.flatMap((seq) => {
                        const applied = side.mark(seq, verdicts[seq - 1]);

                        sum(side);

                        return applied;
                    });

                    assert.deepEqual(settled.map(({ move }) => move.seq), ids(count));
                    expected ??= face(side);
                    assert.deepEqual(face(side), expected);
                    played += 1;
                }
            }
        }

        assert.equal(played, 2 + 8 + 48 + 384 + 3840);
    });

    it('take hearts in the order of the moves', () => {
        for (const verdicts of answers(3)) {
            for (const order of orders([1, 2, 3])) {
                const side = sideOf(4, { ...NOW, hearts: 3 });

                [1, 2, 3].forEach((at) => side.place('a', at));
                assert.equal(side.place('a', 4), null);
                order.forEach((seq) => side.mark(seq, verdicts[seq - 1]));
                assert.equal(side.hearts, verdicts.filter(Boolean).length);
                assert.equal(side.closed, side.hearts === 0 ? 'hearts' : null);
                sum(side);
            }
        }
    });

    it('drop a second copy, an unknown number and one from before', () => {
        const side = sideOf(3);

        side.place('a', 1);
        assert.equal(side.mark(1, true).length, 1);
        assert.deepEqual(side.mark(1, false), []);
        assert.deepEqual(side.mark(2, false), []);
        assert.equal(side.score, 33);
        assert.equal(side.mistakes, 0);
    });
});

describe('a card on its way', () => {
    it('is held by its id and leaves no hole when it returns', () => {
        const side = sideOf(3);

        assert.equal(side.hold(2), false);
        assert.equal(side.hold(1), true);
        sum(side);
        assert.equal(side.later(), false);
        assert.equal(side.hold(2), false);
        side.release();
        assert.deepEqual(side.deck, [1, 2, 3]);
        side.hold(1);
        assert.equal(side.place('a', 5).element_id, 1);
        sum(side);
        assert.deepEqual(side.deck, [2, 3]);
    });

    it('goes under the deck after a mistake and counts as a mistake once more', () => {
        const side = sideOf(3);

        side.place('a', 1);
        side.mark(1, false);
        sum(side);
        assert.equal(side.left, 3);
        assert.equal(side.returned(1), true);
        assert.equal(side.returned(1), false);
        assert.deepEqual(side.deck, [2, 3, 1]);
        ['a', 'a', 'a'].forEach((group, at) => side.place(group, at));
        [2, 3, 4].forEach((seq) => side.mark(seq, true));
        assert.equal(side.done, true);
        assert.equal(side.score, 67);
        assert.equal(side.mistakes, 1);
    });

    it('costs no heart when its picture did not load', () => {
        const side = sideOf(3, { ...NOW, hearts: 3 });

        side.place('a', 1, { soft: true });
        side.mark(1, false);
        assert.equal(side.hearts, 3);
        assert.equal(side.mistakes, 1);
    });

    it('is put off by Later unless it is the last one', () => {
        const side = sideOf(2);

        assert.equal(side.later(), true);
        assert.deepEqual(side.deck, [2, 1]);
        side.place('a', 1);
        assert.equal(side.later(), false);
    });
});

describe('one heart left', () => {
    it('allows one open answer', () => {
        const side = sideOf(6, { ...NOW, hearts: 3 });

        [1, 2].forEach((seq) => {
            side.place('a', seq);
            side.mark(seq, false);
        });
        assert.equal(side.hearts, 1);
        assert.ok(side.place('a', 3));
        assert.equal(side.canMove, false);
        assert.equal(side.stuck, true);
        assert.equal(side.place('a', 4), null);
        side.mark(3, true);
        assert.equal(side.canMove, true);
        side.place('a', 5);
        side.mark(4, false);
        assert.equal(side.closed, 'hearts');
        assert.equal(side.over, true);
        assert.equal(side.place('a', 6), null);
        sum(side);
    });
});

describe('the clock', () => {
    it('counts active time and goes on when the last reason ends', () => {
        const clock = new Clock();

        clock.start(1000);
        assert.equal(clock.elapsed(1500), 500);
        clock.pause('window', 1500);
        clock.pause('hidden', 1600);
        clock.resume('window', 3000);
        assert.equal(clock.elapsed(4000), 500);
        clock.resume('hidden', 5000);
        assert.equal(clock.elapsed(5250), 750);
        clock.stop(5250);
        assert.equal(clock.elapsed(9000), 750);
    });

    it('takes a move a millisecond before the deadline and none at it', () => {
        const at = (when) => {
            const round = new Round({ id: 1, orders: [ids(3)], rules: { ...NOW, time: 1 } });

            round.clock.start(0);

            return round.opens(when);
        };

        assert.deepEqual([59999, 60000, 60001].map(at), [true, false, false]);
    });

    it('is not open behind a window', () => {
        const round = new Round({ id: 1, orders: [ids(3)], rules: NOW });

        assert.equal(round.opens(0), false);
        round.clock.start(0);
        assert.equal(round.opens(1), true);
        round.clock.pause('window', 2);
        assert.equal(round.opens(3), false);
    });

    it('writes minutes and seconds, and as many digits as a difference needs', () => {
        assert.equal(clockText(61999), '01:01');
        assert.deepEqual(apartTexts(12000, 14000), ['00:12', '00:14']);
        assert.deepEqual(apartTexts(12100, 12900), ['00:12.1', '00:12.9']);
        assert.deepEqual(apartTexts(12110, 12190), ['00:12.11', '00:12.19']);
        assert.deepEqual(apartTexts(12111, 12119), ['00:12.111', '00:12.119']);
    });
});

describe('wrong cards being read', () => {
    const asked = (rules = {}, orders = [ids(4)]) => {
        const round = new Round({ id: 1, orders, rules: { ...END, time: 1, ...rules } });
        const [side] = round.sides;

        round.clock.start(0);
        for (let index = 0; index < 4; index += 1) side.place('a', 100 * index);

        return { round, side, answer: (wrong) => side.markAll(side.ask(1000).seq, new Map(ids(4).map((id) => [id, ! wrong.includes(id)]))) };
    };

    it('stand still in time until the last one is back, and the clock goes on from there', () => {
        const { round, side, answer } = asked();

        assert.equal(round.reading, false);
        answer([1, 2]);
        assert.equal(round.reading, true);
        round.clock.rest(round.reading, 1000);
        assert.equal(round.clock.elapsed(2600), 1000);
        side.returned(1);
        round.clock.rest(round.reading, 2600);
        assert.equal(round.clock.elapsed(2800), 1000);
        side.returned(2);
        round.clock.rest(round.reading, 2800);
        assert.equal(round.reading, false);
        assert.equal(round.clock.elapsed(3000), 1200);
    });

    it('cannot run out of time, and leave the other side open', () => {
        const { round, answer } = asked({ teams: 2 }, [ids(4), ids(4)]);

        answer([1]);
        round.clock.rest(round.reading, 1000);
        assert.equal(round.expire(70000), null);
        assert.equal(round.opens(70000), true);
        assert.equal(round.sides[0].canMove, false);
        assert.equal(round.sides[1].canMove, true);
    });

    it('are not waited for when all are right, when time is over or when each card is checked at once', () => {
        const right = asked();

        right.answer([]);
        assert.equal(right.round.reading, false);

        const late = asked();

        late.side.close('time');
        late.answer([1]);
        assert.equal(late.round.reading, false);

        const now = new Round({ id: 1, orders: [ids(2)], rules: NOW });

        now.sides[0].mark(now.sides[0].place('a', 1).seq, false);
        assert.equal(now.sides[0].count('back'), 1);
        assert.equal(now.reading, false);
    });

    it('go on standing still under a pause of another kind', () => {
        const { round, answer } = asked();

        answer([1]);
        round.clock.rest(true, 1000);
        round.clock.pause('settings', 1200);
        round.clock.rest(false, 2000);
        assert.equal(round.clock.elapsed(5000), 1000);
        round.clock.resume('settings', 5000);
        assert.equal(round.clock.elapsed(5100), 1100);
    });
});

describe('time over', () => {
    const over = (placed, rules) => {
        const round = new Round({ id: 1, orders: [ids(12)], rules: { ...rules, time: 1 } });

        round.clock.start(0);
        ids(placed).forEach((at) => round.sides[0].place('a', at));

        return round;
    };

    it('asks nothing for no card, a part for some and the whole for all', () => {
        assert.deepEqual(over(0, END).expire(60000), []);
        assert.equal(over(0, END).sides[0].score, 0);

        for (const [placed, full] of [[1, false], [8, false], [11, false], [12, true]]) {
            const round = over(placed, END);

            assert.equal(round.expire(59999), null);

            const [batch] = round.expire(60000);

            assert.equal(batch.full, full);
            assert.equal(batch.placements.length, placed);
            assert.equal(round.over, false);
            round.sides[0].markAll(batch.seq, new Map(batch.ids.map((id) => [id, true])));
            assert.equal(round.over, true);
            assert.equal(round.sides[0].score, Math.round((100 * placed) / 12));
            sum(round.sides[0]);
        }
    });

    it('waits for the open answers of moves already taken', () => {
        const round = over(8, NOW);

        assert.deepEqual(round.expire(60000), []);
        assert.equal(round.over, false);
        assert.equal(round.open, 8);
        ids(8).forEach((seq) => round.sides[0].mark(seq, true));
        assert.equal(round.over, true);
        assert.equal(round.sides[0].score, 67);
    });

    it('lets a held card go back and awaits a batch already on its way', () => {
        const held = over(3, NOW);

        held.sides[0].hold(4);
        held.expire(60000);
        assert.equal(held.sides[0].held, null);
        sum(held.sides[0]);

        const asked = over(12, END);
        const batch = asked.sides[0].ask(59000);

        assert.deepEqual(asked.expire(60000), []);
        assert.equal(asked.over, false);
        asked.sides[0].markAll(batch.seq, new Map(ids(12).map((id) => [id, id <= 8])));
        assert.equal(asked.over, true);
        assert.equal(asked.sides[0].score, 67);
    });
});

describe('checking at the end', () => {
    it('sends every placement each time and counts only the new answers', () => {
        const side = sideOf(4, END);

        side.clock.start(0);

        ids(4).forEach((at) => side.place(at > 2 ? 'b' : 'a', at));
        assert.equal(side.canAsk, true);

        const first = side.ask(10);

        assert.equal(first.full, true);
        assert.deepEqual(first.placements.map(({ element_id: id }) => id), ids(4));
        assert.equal(side.canMove, false);
        assert.equal(side.takeBack(4), null);
        assert.deepEqual(side.markAll(99, new Map()), []);
        side.markAll(first.seq, new Map([[1, true], [2, false], [3, true], [4, true]]));
        sum(side);
        assert.equal(side.score, 75);
        assert.equal(side.takeBack(1), null);
        side.returned(2);
        side.place('b', 20);

        const second = side.ask(30);

        assert.deepEqual(second.placements.map(({ element_id: id }) => id).sort(), ids(4));
        side.markAll(second.seq, new Map(ids(4).map((id) => [id, true])));
        assert.equal(side.done, true);
        assert.equal(side.doneIn, 30);
        assert.equal(side.score, 75);
        assert.equal(side.mistakes, 1);
    });

    it('takes back the last placed card or any other', () => {
        const side = sideOf(4, END);

        ids(3).forEach((at) => side.place('a', at));
        assert.equal(side.takeBack(), 3);
        assert.deepEqual(side.deck, [3, 4]);
        assert.equal(side.takeBack(1), 1);
        assert.equal(side.takeBack(), 2);
        assert.equal(side.takeBack(), null);
        sum(side);
    });
});

describe('two teams', () => {
    const pair = (rules = NOW) => {
        const round = new Round({ id: 1, orders: [ids(2), [2, 1]], rules });

        round.clock.start(0);

        return round;
    };
    const play = (side, verdicts, from) => verdicts.forEach((verdict, at) => {
        const move = side.place('a', from + at);

        side.mark(move.seq, verdict);
    });

    it('end when both sides have ended', () => {
        const round = pair();

        play(round.sides[0], [true, true], 1);
        assert.equal(round.over, false);
        play(round.sides[1], [true, true], 5);
        assert.equal(round.over, true);
    });

    it('win by score, then by the earlier last move, else nobody', () => {
        const higher = pair();

        play(higher.sides[0], [true, false], 1);
        play(higher.sides[1], [true, true], 1);
        assert.equal(higher.winner, 1);

        const earlier = pair();

        play(earlier.sides[1], [true, true], 1);
        play(earlier.sides[0], [true, true], 2);
        assert.equal(earlier.winner, 1);

        const unfinished = pair();

        play(unfinished.sides[0], [true], 1);
        play(unfinished.sides[1], [true], 2);
        unfinished.sides.forEach((side) => side.close('time'));
        assert.equal(unfinished.winner, null);
    });

    describe('when the time ends a round checked at the end', () => {
        const full = (rules) => {
            const round = pair({ ...rules, time: 1 });

            round.sides.forEach((side, team) => [1, 2].forEach((turn) => side.place('a', turn * 1000 + team)));

            return round;
        };
        const right = (side, batch) => side.markAll(batch.seq, new Map([[1, true], [2, true]]));

        it('share the win when the clock sent the cards of one of them', () => {
            const round = full(END);
            const pressed = round.sides[0].ask(30000);

            right(round.sides[0], pressed);

            const [sent, ...more] = round.expire(60000);

            assert.deepEqual([sent.team, more.length], [1, 0]);
            right(round.sides[1], sent);
            assert.equal(round.over, true);
            assert.deepEqual(round.sides.map(({ score, doneIn }) => [score, doneIn]), [[100, 30000], [100, null]]);
            assert.equal(round.winner, null);
        });

        it('share the win when the clock sent the cards of both', () => {
            const round = full(END);

            round.expire(60000).reverse().forEach((sent) => right(round.sides[sent.team], sent));
            assert.equal(round.over, true);
            assert.deepEqual(round.sides.map(({ score, doneIn }) => [score, doneIn]), [[100, null], [100, null]]);
            assert.equal(round.winner, null);
        });

        it('count the moment of a press before the end although its answer comes after it', () => {
            const round = full(END);
            const late = round.sides[1].ask(59000);
            const early = round.sides[0].ask(58000);

            assert.deepEqual(round.expire(60000), []);
            right(round.sides[1], late);
            right(round.sides[0], early);
            assert.deepEqual(round.sides.map(({ doneIn }) => doneIn), [58000, 59000]);
            assert.equal(round.winner, 0);
        });

        it('count moves accepted before the end when each card is checked at once', () => {
            const round = full(NOW);

            assert.deepEqual(round.expire(60000), []);
            round.sides.forEach((side) => [1, 2].forEach((seq) => side.mark(seq, true)));
            assert.deepEqual(round.sides.map(({ doneIn }) => doneIn), [2000, 2001]);
            assert.equal(round.winner, 0);
        });
    });

    it('keep the round time of their last move, pauses left out', () => {
        const round = pair();
        const [one, two] = round.sides;

        play(one, [true, true], 1000);
        round.clock.pause('settings', 2000);
        round.clock.resume('settings', 11000);
        play(two, [true, true], 11500);
        round.clock.stop(14000);
        assert.deepEqual([one.doneIn, two.doneIn], [1001, 2501]);
        assert.equal(round.winner, 0);
    });

    it('lose the last heart for themselves only', () => {
        const round = new Round({ id: 1, orders: [ids(5), ids(5)], rules: { ...NOW, hearts: 3 } });

        play(round.sides[0], [false, false, false], 1);
        assert.equal(round.sides[0].over, true);
        assert.equal(round.over, false);
        assert.ok(round.sides[1].place('a', 9));
    });
});

describe('the order of the cards', () => {
    it('is that of the server for the first round', () => {
        assert.deepEqual(dealOrders({ ids: [3, 1, 2], second: [2, 3, 1], teams: 2 }), [[3, 1, 2], [2, 3, 1]]);
        assert.deepEqual(dealOrders({ ids: [3, 1, 2], second: [], teams: 1 }), [[3, 1, 2]]);
    });

    it('never is the same for two teams, whatever the second order says', () => {
        for (const second of [null, [], [1, 2, 9], [1, 2, 3], undefined]) {
            for (let turn = 0; turn < 40; turn += 1) {
                const [one, two] = dealOrders({ ids: [1, 2, 3], second, teams: 2 });

                assert.notDeepEqual(one, two);
                assert.deepEqual([...two].sort(), [1, 2, 3]);
            }
        }
    });

    it('is shuffled without losing a card', () => {
        assert.deepEqual(shuffled(ids(20)).sort((one, two) => one - two), ids(20));
        assert.deepEqual(shuffled([1, 2, 3], () => 0), [2, 3, 1]);
    });
});
