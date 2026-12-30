import { roundPoints } from '../../true-false/score.js';

export class Clock {
    constructor(limit = 0) {
        this.limit = limit;
        this.spent = 0;
        this.since = null;
        this.running = false;
        this.resting = false;
        this.reasons = new Set();
    }

    get still() {
        return this.reasons.size > 0;
    }

    turn(now) {
        const going = this.running && ! this.still && ! this.resting;

        if (going && this.since === null) this.since = now;

        if (! going && this.since !== null) {
            this.spent += Math.max(0, now - this.since);
            this.since = null;
        }
    }

    start(now) {
        this.running = true;
        this.turn(now);
    }

    stop(now) {
        this.running = false;
        this.turn(now);
    }

    pause(reason, now) {
        this.reasons.add(reason);
        this.turn(now);
    }

    resume(reason, now) {
        this.reasons.delete(reason);
        this.turn(now);
    }

    rest(on, now) {
        this.resting = on;
        this.turn(now);
    }

    elapsed(now) {
        return this.spent + (this.since === null ? 0 : Math.max(0, now - this.since));
    }

    shown(now) {
        return this.limit ? Math.max(0, this.limit - this.elapsed(now)) : this.elapsed(now);
    }

    accepts(now) {
        return ! this.limit || this.elapsed(now) < this.limit;
    }
}

export class Side {
    constructor({ round, team, order, rules, clock = new Clock() }) {
        this.round = round;
        this.clock = clock;
        this.team = team;
        this.total = order.length;
        this.atEnd = rules.check === 'end';
        this.hearts = rules.hearts > 0 ? rules.hearts : null;
        this.deck = [...order];
        this.held = null;
        this.cards = new Map(order.map((id) => [id, { where: 'deck', group: null }]));
        this.first = new Map();
        this.moves = new Map();
        this.verdicts = new Map();
        this.seq = 0;
        this.applied = 0;
        this.streak = 0;
        this.mistakes = 0;
        this.batch = null;
        this.closed = null;
        this.doneIn = null;
    }

    count(where) {
        let sum = 0;

        for (const card of this.cards.values()) sum += card.where === where ? 1 : 0;

        return sum;
    }

    get left() {
        return this.count('deck') + this.count('held') + this.count('back');
    }

    get open() {
        return this.batch ? this.batch.ids.length : this.count('checking');
    }

    get done() {
        return this.count('right') === this.total;
    }

    get over() {
        return (this.done || this.closed !== null) && this.open === 0;
    }

    get canMove() {
        return this.closed === null && this.batch === null && (this.held !== null || this.deck.length > 0)
            && (this.hearts === null || this.count('checking') < this.hearts);
    }

    get stuck() {
        return this.closed === null && ! this.done && ! this.canMove && this.open > 0;
    }

    get reading() {
        return this.atEnd && this.closed === null && this.count('back') > 0;
    }

    get canAsk() {
        return this.atEnd && this.closed === null && this.batch === null && this.left === 0 && ! this.done;
    }

    get firstRight() {
        return [...this.first.values()].filter(Boolean).length;
    }

    get score() {
        return roundPoints(this.firstRight, this.total);
    }

    hold(id) {
        if (! this.canMove || this.held !== null || this.deck[0] !== id) return false;

        this.held = this.deck.shift();
        this.cards.get(id).where = 'held';

        return true;
    }

    release() {
        if (this.held === null) return;

        this.cards.get(this.held).where = 'deck';
        this.deck.unshift(this.held);
        this.held = null;
    }

    place(group, at, { soft = false } = {}) {
        if (! this.canMove) return null;

        const id = this.held ?? this.deck.shift();
        const move = { round: this.round, team: this.team, seq: this.seq += 1, element_id: id, group, at, spent: this.clock.elapsed(at), soft };

        this.held = null;
        Object.assign(this.cards.get(id), { where: this.atEnd ? 'placed' : 'checking', group, seq: move.seq });
        this.moves.set(move.seq, move);

        return move;
    }

    later() {
        if (this.closed !== null || this.batch !== null || this.held !== null || this.deck.length < 2) return false;

        this.deck.push(this.deck.shift());

        return true;
    }

    takeBack(id = this.lastPlaced) {
        const card = this.cards.get(id);

        if (this.closed !== null || this.batch !== null || this.held !== null || card?.where !== 'placed') return null;

        card.where = 'deck';
        this.deck.unshift(id);

        return id;
    }

    get lastPlaced() {
        let last = null;

        for (const [id, card] of this.cards) {
            if (card.where === 'placed' && (last === null || card.seq > this.cards.get(last).seq)) last = id;
        }

        return last;
    }

    mark(seq, correct) {
        const move = this.moves.get(seq);

        if (this.atEnd || ! move || seq <= this.applied || this.verdicts.has(seq)) return [];

        this.verdicts.set(seq, correct);

        const settled = [];

        while (this.verdicts.has(this.applied + 1)) {
            this.applied += 1;
            settled.push(this.settle(this.moves.get(this.applied), this.verdicts.get(this.applied)));
        }

        return settled;
    }

    settle(move, correct) {
        const { element_id: id, soft } = move;
        const card = this.cards.get(id);

        if (! this.first.has(id)) this.first.set(id, correct);
        card.where = correct ? 'right' : 'back';

        if (correct) {
            this.streak += 1;
        } else {
            this.streak = 0;
            this.mistakes += 1;

            if (this.hearts > 0 && ! soft) this.hearts -= 1;
            if (this.hearts === 0) this.close('hearts');
        }

        if (this.done && ! this.batch?.sentByClock) this.doneIn = this.batch?.spent ?? Math.max(...[...this.moves.values()].map(({ spent }) => spent));

        return { move, id, group: card.group, correct, streak: this.streak };
    }

    ask(at, { sentByClock = false } = {}) {
        const placed = [...this.cards].filter(([, card]) => card.where === 'placed').map(([id]) => id);
        const right = [...this.cards].filter(([, card]) => card.where === 'right').map(([id]) => id);

        if (! this.atEnd || this.batch !== null || placed.length === 0) return null;

        const full = placed.length + right.length === this.total;
        const ids = full ? [...right, ...placed] : placed;

        this.batch = { round: this.round, team: this.team, seq: this.seq += 1, at, spent: this.clock.elapsed(at), full, sentByClock, ids: placed };

        return { ...this.batch, placements: ids.map((id) => ({ element_id: id, group_key: this.cards.get(id).group })) };
    }

    markAll(seq, results) {
        if (this.batch?.seq !== seq) return [];

        const settled = this.batch.ids
            .map((id) => ({ element_id: id, seq: this.cards.get(id).seq }))
            .sort((one, two) => one.seq - two.seq)
            .map((move) => this.settle(move, results.get(move.element_id)));

        this.batch = null;

        return settled;
    }

    returned(id) {
        const card = this.cards.get(id);

        if (card?.where !== 'back') return false;

        card.where = 'deck';
        this.deck.push(id);

        return true;
    }

    close(why) {
        this.release();
        if (! this.done) this.closed ??= why;
    }
}

export class Round {
    constructor({ id, orders, rules }) {
        this.id = id;
        this.rules = rules;
        this.clock = new Clock(rules.time * 60000);
        this.sides = orders.map((order, team) => new Side({ round: id, team, order, rules, clock: this.clock }));
        this.stopped = false;
    }

    opens(at) {
        return ! this.stopped && this.clock.running && ! this.clock.still && this.clock.accepts(at);
    }

    get open() {
        return this.sides.reduce((sum, side) => sum + side.open, 0);
    }

    get over() {
        return ! this.stopped && this.sides.every((side) => side.over);
    }

    get stuck() {
        return this.sides.some((side) => side.stuck);
    }

    get reading() {
        return this.sides.some((side) => side.reading);
    }

    expire(now) {
        if (this.clock.accepts(now) || ! this.clock.running) return null;

        this.clock.stop(now);
        this.sides.forEach((side) => side.close('time'));

        return this.sides.map((side) => side.ask(now, { sentByClock: true })).filter(Boolean);
    }

    get winner() {
        const [one, two] = this.sides;

        if (one.score !== two.score) return one.score > two.score ? 0 : 1;
        if (one.doneIn === null || two.doneIn === null || one.doneIn === two.doneIn) return null;

        return one.doneIn < two.doneIn ? 0 : 1;
    }
}

export function shuffled(items, random = Math.random) {
    const copy = [...items];

    for (let index = copy.length - 1; index > 0; index -= 1) {
        const other = Math.floor(random() * (index + 1));

        [copy[index], copy[other]] = [copy[other], copy[index]];
    }

    return copy;
}

const same = (one, two) => one.every((id, index) => id === two[index]);

export function dealOrders({ ids, second = null, teams = 1, random = Math.random }) {
    const first = second === null ? shuffled(ids, random) : [...ids];

    if (teams === 1) return [first];

    const known = Array.isArray(second) && second.length === ids.length && ids.every((id) => second.includes(id));
    const other = known ? [...second] : shuffled(ids, random);

    if (other.length > 1 && same(first, other)) other.push(other.shift());

    return [first, other];
}

export function clockText(ms) {
    const seconds = Math.floor(ms / 1000);

    return `${String(Math.floor(seconds / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`;
}

export function apartTexts(one, two) {
    for (let digits = 0; digits < 3; digits += 1) {
        const unit = 1000 / 10 ** digits;
        const texts = [one, two].map((ms) => clockText(ms) + (digits ? `.${String(Math.floor((ms % 1000) / unit)).padStart(digits, '0')}` : ''));

        if (texts[0] !== texts[1]) return texts;
    }

    return [one, two].map((ms) => `${clockText(ms)}.${String(Math.floor(ms % 1000)).padStart(3, '0')}`);
}
