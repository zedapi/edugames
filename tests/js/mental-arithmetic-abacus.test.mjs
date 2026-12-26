import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
    approach,
    beadsFor,
    createAbacus,
    createInteractiveAbacus,
    digitsOf,
    fitAbacus,
    groupDigits,
    mostRods,
    pressBead,
    pushBeads,
    readDigit,
    settleBeads,
    settleSide,
    valueOf,
} from '../../resources/free-games/mental-arithmetic/abacus.js';
import { rodsToShow } from '../../resources/free-games/mental-arithmetic/abacus-screen.js';

class FakeNode {
    constructor(tag) {
        this.tag = tag;
        this.attributes = {};
        this.children = [];
        this.parent = null;
        this.listeners = {};
        this.style = {};
        this.textContent = '';
    }

    setAttribute(name, value) {
        this.attributes[name] = String(value);
    }

    getAttribute(name) {
        return name in this.attributes ? this.attributes[name] : null;
    }

    append(...nodes) {
        nodes.forEach((node) => {
            node.parent = this;
            this.children.push(node);
        });
    }

    prepend(...nodes) {
        nodes.forEach((node) => { node.parent = this; });
        this.children.unshift(...nodes);
    }

    remove() {
        this.parent.children = this.parent.children.filter((child) => child !== this);
    }

    addEventListener(type, handler) {
        (this.listeners[type] ||= []).push(handler);
    }

    closest(selector) {
        const name = /^\[([\w-]+)\]$/.exec(selector)[1];

        for (let node = this; node; node = node.parent) {
            if (name in node.attributes) return node;
        }

        return null;
    }

    find(predicate, found = []) {
        if (predicate(this)) found.push(this);
        this.children.forEach((child) => child.find(predicate, found));

        return found;
    }

    fire(type, event) {
        (this.listeners[type] || []).forEach((handler) => handler(event));
    }
}

let frames = [];
let now = 0;

const installDocument = ({ lessMotion = false } = {}) => {
    frames = [];
    now = 0;
    globalThis.document = { createElementNS: (ns, tag) => new FakeNode(tag) };
    globalThis.requestAnimationFrame = (frame) => frames.push(frame);
    globalThis.matchMedia = () => ({ matches: lessMotion });
};

const runFrames = (count = 60) => {
    for (let step = 0; step < count && frames.length > 0; step += 1) {
        now += 1000 / 60;
        frames.splice(0).forEach((frame) => frame(now));
    }
};

describe('digitsOf', () => {
    it('splits a value into one digit per rod, most significant first', () => {
        assert.deepEqual(digitsOf(0, 1), [0]);
        assert.deepEqual(digitsOf(4, 1), [4]);
        assert.deepEqual(digitsOf(5, 1), [5]);
        assert.deepEqual(digitsOf(9, 1), [9]);
        assert.deepEqual(digitsOf(19, 2), [1, 9]);
        assert.deepEqual(digitsOf(100, 3), [1, 0, 0]);
        assert.deepEqual(digitsOf(11999, 5), [1, 1, 9, 9, 9]);
    });

    it('pads with zeros and keeps the low digits when the value is wider than the rods', () => {
        assert.deepEqual(digitsOf(76, 5), [0, 0, 0, 7, 6]);
        assert.deepEqual(digitsOf(11999, 3), [9, 9, 9]);
    });

    it('treats a negative value by its magnitude and a bad value as zero', () => {
        assert.deepEqual(digitsOf(-24, 2), [2, 4]);
        assert.deepEqual(digitsOf(NaN, 2), [0, 0]);
    });
});

describe('valueOf', () => {
    it('joins digits into a number', () => {
        assert.equal(valueOf([0]), 0);
        assert.equal(valueOf([4]), 4);
        assert.equal(valueOf([5]), 5);
        assert.equal(valueOf([9]), 9);
        assert.equal(valueOf([1, 9]), 19);
        assert.equal(valueOf([1, 0, 0]), 100);
        assert.equal(valueOf([1, 1, 9, 9, 9]), 11999);
        assert.equal(valueOf([0, 0, 0, 7, 6]), 76);
    });
});

describe('groupDigits', () => {
    it('groups by three from the right', () => {
        assert.equal(groupDigits(0), '0');
        assert.equal(groupDigits(999), '999');
        assert.equal(groupDigits(1203), '1 203');
        assert.equal(groupDigits(9999999999999), '9 999 999 999 999');
    });
});

describe('the positions of the beads', () => {
    it('reads back the digit it was given', () => {
        for (let digit = 0; digit <= 9; digit += 1) assert.equal(readDigit(beadsFor(digit)), digit);
        assert.deepEqual(beadsFor(7), [1, 0, 0, 1, 1]);
    });

    it('reads a bead by the half of the way it stands on', () => {
        assert.equal(readDigit([0.49, 0.51, 1, 1, 1]), 0);
        assert.equal(readDigit([0.5, 0.49, 1, 1, 1]), 6);
    });

    it('pushes the beads above it up and the beads below it down, never the five-bead', () => {
        assert.deepEqual(pushBeads([0, 1, 1, 1, 1], 3, 0.4), [0, 0.4, 0.4, 0.4, 1]);
        assert.deepEqual(pushBeads([1, 0, 0, 0, 0], 2, 0.6), [1, 0, 0.6, 0.6, 0.6]);
        assert.deepEqual(pushBeads([0, 0, 0.3, 1, 1], 0, 0.7), [0.7, 0, 0.3, 1, 1]);
    });

    it('leaves a bead alone until it is touched and stops at both ends', () => {
        assert.deepEqual(pushBeads([0, 0, 0, 1, 1], 3, 0.2), [0, 0, 0, 0.2, 1]);
        assert.deepEqual(pushBeads([0, 1, 1, 1, 1], 4, -3), [0, 0, 0, 0, 0]);
        assert.deepEqual(pushBeads([0, 0, 0, 0, 0], 1, 3), [0, 1, 1, 1, 1]);
    });

    it('never lets two beads overlap or change places, whatever is dragged', () => {
        let beads = beadsFor(0);
        for (let step = 0; step < 2000; step += 1) {
            const bead = 1 + ((step * 7) % 4);
            beads = pushBeads(beads, bead, ((step * 37) % 120) / 100 - 0.1);
            for (let index = 2; index <= 4; index += 1) assert.ok(beads[index] >= beads[index - 1], `step ${step}: ${beads}`);
        }
    });

    it('settles on the nearer side, or on the side of a quick flick', () => {
        assert.equal(settleSide(0.49), 0);
        assert.equal(settleSide(0.5), 1);
        assert.equal(settleSide(0.9, -0.2), 1);
        assert.equal(settleSide(0.9, -0.6), 0);
        assert.equal(settleSide(0.1, 0.6), 1);
    });

    it('takes the pushed beads along when a flick carries the held one over', () => {
        assert.deepEqual(settleBeads([0, 0.8, 0.8, 0.8, 1], 3, -0.6), [0, 0, 0, 0, 1]);
        assert.deepEqual(settleBeads([0, 0, 0.2, 0.2, 0.2], 2, 0.6), [0, 0, 1, 1, 1]);
        assert.deepEqual(settleBeads([0, 0.4, 0.4, 1, 1], 2), [0, 0, 0, 1, 1]);
    });

    it('comes to rest in about 120 ms, never past the end, whatever the frame rate', () => {
        for (const frame of [1000 / 120, 1000 / 60, 1000 / 30]) {
            let at = 1;
            let spent = 0;
            while (at !== 0) {
                const next = approach(at, 0, frame);
                assert.ok(next >= 0 && next < at);
                at = next;
                spent += frame;
            }
            assert.ok(spent >= 100 && spent <= 150, `${spent} ms at ${frame}`);
        }
    });
});

describe('the size of the abacus', () => {
    const heightOf = (g) => (g.height + 34) * g.scale;

    it('never leaves the room it was given', () => {
        for (const [width, height] of [[300, 330], [370, 560], [570, 300], [1346, 430], [1880, 830]]) {
            for (let rods = 1; rods <= 13; rods += 1) {
                const g = fitAbacus({ width, height, rods });
                assert.ok(g.width * g.scale <= width + 0.01 && heightOf(g) <= height + 0.01, `${rods} rods in ${width}x${height}`);
            }
        }
    });

    it('fills the height of an upright phone and the height of a wide board', () => {
        assert.ok(heightOf(fitAbacus({ width: 370, height: 500, rods: 5 })) > 450);
        assert.ok(heightOf(fitAbacus({ width: 1880, height: 830, rods: 1 })) > 829);
    });

    it('keeps a rod at 40 px or wider', () => {
        assert.equal(mostRods(370), 8);
        assert.equal(mostRods(300), 6);
        assert.equal(mostRods(2000), 13);
        assert.equal(mostRods(0), 1);
        for (let width = 100; width <= 700; width += 1) {
            const rods = mostRods(width);
            if (rods > 1) assert.ok(fitAbacus({ width, height: 2000, rods }).scale * 60 >= 40 - 1e-6, `${rods} rods in ${width}`);
        }
    });

    it('shows the wanted rods, fewer where they do not fit, and always those the number needs', () => {
        assert.equal(rodsToShow({ wanted: 9, most: 13, value: 0 }), 9);
        assert.equal(rodsToShow({ wanted: 13, most: 8, value: 276 }), 8);
        assert.equal(rodsToShow({ wanted: 13, most: 8, value: 1234567890 }), 10);
        assert.equal(rodsToShow({ wanted: 1, most: 8, value: 0 }), 1);
    });
});

describe('pressBead', () => {
    it('toggles the upper bead', () => {
        assert.equal(pressBead(0, 'upper'), 5);
        assert.equal(pressBead(4, 'upper'), 9);
        assert.equal(pressBead(5, 'upper'), 0);
        assert.equal(pressBead(9, 'upper'), 4);
    });

    it('activates an inactive lower bead with every bead between it and the bar', () => {
        assert.equal(pressBead(0, 1), 1);
        assert.equal(pressBead(0, 2), 2);
        assert.equal(pressBead(0, 3), 3);
        assert.equal(pressBead(0, 4), 4);
        assert.equal(pressBead(5, 1), 6);
        assert.equal(pressBead(5, 4), 9);
        assert.equal(pressBead(6, 3), 8);
    });

    it('deactivates an active lower bead with every bead beyond it', () => {
        assert.equal(pressBead(4, 1), 0);
        assert.equal(pressBead(4, 2), 1);
        assert.equal(pressBead(4, 3), 2);
        assert.equal(pressBead(4, 4), 3);
        assert.equal(pressBead(9, 1), 5);
        assert.equal(pressBead(9, 4), 8);
        assert.equal(pressBead(7, 2), 6);
    });

    it('leaves the digit alone for an unknown bead', () => {
        assert.equal(pressBead(3, 5), 3);
        assert.equal(pressBead(3, 'lower'), 3);
    });
});

describe('createAbacus', () => {
    it('draws one rod and one digit per place with an accessible name', () => {
        installDocument();
        const svg = createAbacus({ value: 19, rods: 2, label: '19 on the abacus' });

        assert.equal(svg.getAttribute('role'), 'img');
        assert.equal(svg.getAttribute('aria-label'), '19 on the abacus');
        assert.equal(svg.find((node) => node.getAttribute('class') === 'ma-abacus__rod-line').length, 2);
        assert.deepEqual(svg.find((node) => node.tag === 'text').map((node) => node.textContent), ['1', '9']);
        assert.equal(svg.find((node) => node.getAttribute('data-bead') !== null).length, 10);
    });

    it('draws at least one rod and takes the rod count from the value when none is given', () => {
        installDocument();

        assert.equal(createAbacus({ value: 0 }).find((node) => node.getAttribute('class') === 'ma-abacus__rod-line').length, 1);
        assert.equal(createAbacus({ value: 276 }).find((node) => node.getAttribute('class') === 'ma-abacus__rod-line').length, 3);
    });

    it('omits the digits and the name when decorative', () => {
        installDocument();
        const svg = createAbacus({ value: 7, rods: 1, decorative: true, showDigits: false });

        assert.equal(svg.getAttribute('aria-hidden'), 'true');
        assert.equal(svg.getAttribute('role'), null);
        assert.equal(svg.find((node) => node.tag === 'text').length, 0);
    });

    it('gives every picture gradients of its own', () => {
        installDocument();
        const idsOf = (svg) => svg.find((node) => node.getAttribute('id') !== null).map((node) => node.getAttribute('id'));
        const first = createAbacus({ value: 2 });
        const second = createAbacus({ value: 5 });
        const own = idsOf(second);

        assert.equal(new Set([...idsOf(first), ...own]).size, own.length * 2);
        second.find((node) => /^url/.test(node.getAttribute('fill') ?? '')).forEach((node) => {
            assert.ok(own.includes(node.getAttribute('fill').slice(5, -1)));
        });
    });
});

describe('createInteractiveAbacus', () => {
    const ROOM = { width: 700, height: 420, digits: true };
    const build = (options = {}, motion) => {
        installDocument(motion);
        const seen = [];
        const rested = [];
        const abacus = createInteractiveAbacus({ rods: 5, onChange: (value) => seen.push(value), onRest: (value) => rested.push(value), ...options });
        abacus.fit(ROOM);

        return { abacus, seen, rested };
    };
    const rodOf = (abacus, place) => abacus.element.find((node) => node.getAttribute('data-rod') === String(place))[0];
    const beadOf = (abacus, place, name) => rodOf(abacus, place).find((node) => node.getAttribute('data-bead') === String(name))[0];
    const send = (abacus, type, bead, { y = 0, at = 0, id = 1, button = 0 } = {}) => abacus.element.fire(type, { target: bead, clientY: y, timeStamp: at, pointerId: id, button, preventDefault() {} });
    const tap = (abacus, place, name) => {
        send(abacus, 'pointerdown', beadOf(abacus, place, name));
        send(abacus, 'pointerup', null);
    };
    const heights = (abacus, place) => ['upper', 1, 2, 3, 4].map((name) => Number(/, (-?[\d.]+)px/.exec(beadOf(abacus, place, name).style.transform)[1]));
    const travel = (() => {
        const g = fitAbacus({ ...ROOM, rods: 5 });

        return { lower: g.lowerTravel * g.scale, upper: g.upperTravel * g.scale };
    })();
    const press = (abacus, place, key) => {
        const event = { key, target: rodOf(abacus, place), prevented: false, preventDefault() { this.prevented = true; } };
        abacus.element.fire('keydown', event);

        return event;
    };

    it('exposes each rod as one slider labelled by its place value, the highest first', () => {
        const { abacus } = build({ labels: { group: 'Abacus', rod: (place) => `Place ${place}` } });
        const sliders = abacus.element.find((node) => node.getAttribute('role') === 'slider');

        assert.deepEqual(sliders.map((node) => node.getAttribute('aria-label')), ['Place 10 000', 'Place 1 000', 'Place 100', 'Place 10', 'Place 1']);
        assert.ok(sliders.every((node) => node.getAttribute('aria-valuemin') === '0' && node.getAttribute('aria-valuemax') === '9'));
        assert.ok(sliders.every((node) => node.getAttribute('tabindex') === '0'));
        press(abacus, 1, '6');
        assert.equal(rodOf(abacus, 1).getAttribute('aria-valuenow'), '6');
        assert.equal(rodOf(abacus, 1).getAttribute('aria-valuetext'), '60');
    });

    it('builds 76 from taps, tells each change at once and the total once at rest', () => {
        const { abacus, seen, rested } = build();

        tap(abacus, 1, 'upper');
        tap(abacus, 1, 2);
        tap(abacus, 0, 'upper');
        tap(abacus, 0, 1);

        assert.deepEqual(seen, [50, 70, 75, 76]);
        assert.deepEqual(rested, []);
        runFrames();
        assert.deepEqual(rested, [76]);
        assert.equal(frames.length, 0, 'the loop still runs with every bead at rest');
    });

    it('lets a bead follow the finger one to one and push its neighbours', () => {
        const { abacus, seen, rested } = build();
        const before = heights(abacus, 0);
        const bead = beadOf(abacus, 0, 3);
        const scale = fitAbacus({ ...ROOM, rods: 5 }).scale;

        send(abacus, 'pointerdown', bead);
        send(abacus, 'pointermove', null, { y: -20, at: 100 });
        runFrames(1);
        const after = heights(abacus, 0);
        [1, 2, 3].forEach((index) => assert.ok(Math.abs((before[index] - after[index]) * scale - 20) < 0.1, `bead ${index}`));
        assert.equal(after[4], before[4]);
        assert.equal(after[0], before[0]);
        assert.deepEqual(seen, []);

        send(abacus, 'pointermove', null, { y: -travel.lower * 0.6, at: 300 });
        assert.deepEqual(seen, [3]);
        runFrames();
        assert.deepEqual(rested, [], 'announced while the finger still holds a bead');
        send(abacus, 'pointerup', null, { y: -travel.lower * 0.6, at: 900 });
        runFrames();
        assert.deepEqual(rested, [3]);
        assert.equal(abacus.getValue(), 3);
    });

    it('gives the five-bead its own way', () => {
        const { abacus } = build();

        send(abacus, 'pointerdown', beadOf(abacus, 0, 'upper'));
        send(abacus, 'pointermove', null, { y: travel.upper * 0.45, at: 300 });
        assert.equal(abacus.getValue(), 0);
        send(abacus, 'pointermove', null, { y: travel.upper * 0.55, at: 600 });
        assert.equal(abacus.getValue(), 5);
    });

    it('reads a movement under 8 px as a press and a longer one as a drag', () => {
        const { abacus } = build();

        send(abacus, 'pointerdown', beadOf(abacus, 0, 2));
        send(abacus, 'pointermove', null, { y: 7, at: 100 });
        send(abacus, 'pointerup', null, { y: 7, at: 200 });
        assert.equal(abacus.getValue(), 2);
        runFrames();
        send(abacus, 'pointerdown', beadOf(abacus, 0, 2));
        send(abacus, 'pointermove', null, { y: 8, at: 1000 });
        send(abacus, 'pointerup', null, { y: 8, at: 2000 });
        assert.equal(abacus.getValue(), 2);
    });

    it('carries a flicked bead over although it was let go near its start', () => {
        const { abacus } = build();

        send(abacus, 'pointerdown', beadOf(abacus, 0, 1), { at: 1000 });
        send(abacus, 'pointermove', null, { y: -6, at: 1010 });
        send(abacus, 'pointermove', null, { y: -14, at: 1020 });
        assert.equal(abacus.getValue(), 0);
        send(abacus, 'pointerup', null, { y: -14, at: 1024 });
        assert.equal(abacus.getValue(), 1);
    });

    it('settles the bead when the system takes the pointer away', () => {
        for (const type of ['pointercancel', 'lostpointercapture']) {
            const { abacus, rested } = build();

            send(abacus, 'pointerdown', beadOf(abacus, 0, 4));
            send(abacus, type, null, { at: 50 });
            assert.equal(abacus.getValue(), 0, `${type} counted as a press`);

            send(abacus, 'pointerdown', beadOf(abacus, 0, 4), { at: 100 });
            send(abacus, 'pointermove', null, { y: -travel.lower * 0.7, at: 110 });
            send(abacus, type, null, { y: -travel.lower * 0.7, at: 115 });
            runFrames();
            assert.deepEqual(rested, [4]);
            assert.equal(heights(abacus, 0)[4], heights(abacus, 0)[1] + (heights(abacus, 0)[2] - heights(abacus, 0)[1]) * 3);
        }
    });

    it('moves several rods with several fingers and keeps a second finger off a held rod', () => {
        const { abacus } = build();

        send(abacus, 'pointerdown', beadOf(abacus, 0, 1), { id: 1 });
        send(abacus, 'pointerdown', beadOf(abacus, 0, 'upper'), { id: 2 });
        send(abacus, 'pointerdown', beadOf(abacus, 1, 2), { id: 3 });
        send(abacus, 'pointermove', null, { id: 1, y: -travel.lower, at: 200 });
        send(abacus, 'pointermove', null, { id: 2, y: travel.upper, at: 200 });
        send(abacus, 'pointermove', null, { id: 3, y: -travel.lower, at: 200 });
        assert.equal(abacus.getValue(), 21);
        send(abacus, 'pointerup', null, { id: 2, at: 300 });
        assert.equal(abacus.getValue(), 21);
    });

    it('ignores the right mouse button', () => {
        const { abacus } = build();

        send(abacus, 'pointerdown', beadOf(abacus, 0, 1), { button: 2 });
        send(abacus, 'pointerup', null, { button: 2 });
        assert.equal(abacus.getValue(), 0);
    });

    it('keeps going while the clock of the frames stands still, a held bead included', () => {
        const { abacus, rested } = build();
        const up = heights(build().abacus, 0)[4];
        const stand = (count) => {
            for (let step = 0; step < count && frames.length > 0; step += 1) frames.splice(0).forEach((frame) => frame(now));
        };

        press(abacus, 0, '9');
        stand(5);
        assert.equal(frames.length, 1, 'the loop gave up before the beads arrived');
        runFrames();
        assert.ok(heights(abacus, 0)[4] < up, 'the picture stayed at 0');
        assert.deepEqual(rested, [9]);
        assert.equal(frames.length, 0);

        send(abacus, 'pointerdown', beadOf(abacus, 0, 4));
        press(abacus, 1, '4');
        stand(5);
        runFrames();
        assert.equal(heights(abacus, 1)[4], heights(abacus, 0)[4]);
        assert.equal(frames.length, 0, 'the loop runs under a finger that rests');
    });

    it('forgets the speed of a flick when the finger paused before it let go', () => {
        const { abacus } = build();

        send(abacus, 'pointerdown', beadOf(abacus, 0, 1), { at: 1000 });
        send(abacus, 'pointermove', null, { y: -travel.lower * 0.2, at: 1010 });
        send(abacus, 'pointermove', null, { y: -travel.lower * 0.4, at: 1020 });
        send(abacus, 'pointerup', null, { y: -travel.lower * 0.4, at: 1200 });
        assert.equal(abacus.getValue(), 0);
    });

    it('leaves a held rod to the finger when a key asks for another digit', () => {
        const { abacus } = build();

        send(abacus, 'pointerdown', beadOf(abacus, 0, 1));
        assert.ok(press(abacus, 0, '7').prevented);
        assert.equal(abacus.getValue(), 0);
        press(abacus, 1, '7');
        assert.equal(abacus.getValue(), 70, 'a free rod was locked too');
        send(abacus, 'pointerup', null);
        press(abacus, 0, '7');
        assert.equal(abacus.getValue(), 77);
    });

    it('takes the beads out of the fingers when it is cleared', () => {
        const { abacus } = build();

        send(abacus, 'pointerdown', beadOf(abacus, 1, 4));
        send(abacus, 'pointermove', null, { y: -travel.lower, at: 200 });
        assert.equal(abacus.getValue(), 40);
        abacus.clear();
        send(abacus, 'pointermove', null, { y: -travel.lower * 1.1, at: 400 });
        send(abacus, 'pointerup', null, { y: -travel.lower * 1.1, at: 500 });
        runFrames();
        assert.equal(abacus.getValue(), 0);
    });

    it('catches a bead on its way and goes on from there', () => {
        const { abacus } = build();
        const start = heights(abacus, 0)[1];

        press(abacus, 0, '1');
        runFrames(2);
        const caught = heights(abacus, 0)[1];
        assert.ok(caught < start && caught > start - fitAbacus({ ...ROOM, rods: 5 }).lowerTravel);
        send(abacus, 'pointerdown', beadOf(abacus, 0, 1));
        runFrames(10);
        assert.equal(heights(abacus, 0)[1], caught);
        send(abacus, 'pointermove', null, { y: 3, at: 200 });
        runFrames(1);
        const pulled = (heights(abacus, 0)[1] - caught) * fitAbacus({ ...ROOM, rods: 5 }).scale;
        assert.ok(Math.abs(pulled - 3) < 0.1, `moved ${pulled} px`);
        send(abacus, 'pointerup', null);
        assert.equal(abacus.getValue(), 0, 'a second press did not switch the bead back');
        runFrames();
        assert.equal(heights(abacus, 0)[1], start);
    });

    it('jumps with less motion', () => {
        const { abacus, rested } = build({}, { lessMotion: true });

        press(abacus, 0, '9');
        runFrames(2);
        assert.deepEqual(rested, [9]);
        assert.equal(frames.length, 0);
    });

    it('moves a rod with the arrow keys, a digit, Home and End', () => {
        const { abacus } = build();

        assert.equal(press(abacus, 0, 'ArrowUp').prevented, true);
        assert.equal(abacus.getValue(), 1);
        press(abacus, 0, 'ArrowUp');
        press(abacus, 0, 'ArrowDown');
        assert.equal(abacus.getValue(), 1);
        press(abacus, 0, 'End');
        assert.equal(abacus.getValue(), 9);
        press(abacus, 0, 'ArrowUp');
        assert.equal(abacus.getValue(), 9);
        press(abacus, 0, '4');
        assert.equal(abacus.getValue(), 4);
        press(abacus, 0, 'Home');
        press(abacus, 0, 'ArrowDown');
        assert.equal(abacus.getValue(), 0);
        assert.equal(press(abacus, 0, 'Tab').prevented, false);
    });

    it('adds a rod at the left with the number kept and takes the left one with its digit', () => {
        const { abacus, seen } = build({ rods: 2 });
        const widthOf = () => Number(abacus.element.getAttribute('viewBox').split(' ')[2]);
        const narrow = widthOf();

        abacus.setValue(76);
        abacus.setRods(3);
        assert.equal(abacus.getValue(), 76);
        assert.equal(abacus.rods, 3);
        assert.equal(widthOf(), narrow, 'the new rod stood there at once');
        runFrames(4);
        assert.ok(widthOf() > narrow && widthOf() < narrow + 60);
        runFrames();
        assert.equal(widthOf(), narrow + 60);
        assert.deepEqual(seen, []);

        press(abacus, 2, '4');
        abacus.setRods(2);
        assert.deepEqual(seen, [476, 76]);
        runFrames();
        assert.equal(rodOf(abacus, 2), undefined);
        assert.equal(widthOf(), narrow);
    });

    it('stays between 1 and 13 rods', () => {
        const { abacus } = build();

        abacus.setRods(0);
        assert.equal(abacus.rods, 1);
        abacus.setRods(20);
        assert.equal(abacus.rods, 13);
    });

    it('clears to zero and reports once', () => {
        const { abacus, seen, rested } = build();

        abacus.setValue(76);
        abacus.clear();
        abacus.clear();
        runFrames();

        assert.equal(abacus.getValue(), 0);
        assert.deepEqual(seen, [0]);
        assert.deepEqual(rested, [0]);
    });
});
