import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
    createAbacus,
    createInteractiveAbacus,
    digitsOf,
    fitValue,
    pressBead,
    valueOf,
} from '../../resources/free-games/mental-arithmetic/abacus.js';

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

const installDocument = () => {
    globalThis.document = { createElementNS: (ns, tag) => new FakeNode(tag) };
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

describe('fitValue', () => {
    it('keeps a value that fits and clears one that does not', () => {
        assert.equal(fitValue(76, 5), 76);
        assert.equal(fitValue(99999, 5), 99999);
        assert.equal(fitValue(100000, 5), 0);
        assert.equal(fitValue(276, 5), 276);
        assert.equal(fitValue(123456, 5), 0);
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
        assert.equal(svg.find((node) => node.tag === 'path').length, 2);
        assert.deepEqual(svg.find((node) => node.tag === 'text').map((node) => node.textContent), ['1', '9']);
        assert.equal(svg.find((node) => node.getAttribute('data-bead') !== null).length, 10);
    });

    it('draws at least one rod and takes the rod count from the value when none is given', () => {
        installDocument();

        assert.equal(createAbacus({ value: 0 }).find((node) => node.tag === 'path').length, 1);
        assert.equal(createAbacus({ value: 276 }).find((node) => node.tag === 'path').length, 3);
    });

    it('omits the digits and the name when decorative', () => {
        installDocument();
        const svg = createAbacus({ value: 7, rods: 1, decorative: true, showDigits: false });

        assert.equal(svg.getAttribute('aria-hidden'), 'true');
        assert.equal(svg.getAttribute('role'), null);
        assert.equal(svg.find((node) => node.tag === 'text').length, 0);
    });
});

describe('createInteractiveAbacus', () => {
    const rodOf = (abacus, index) => abacus.element.find((node) => node.getAttribute('data-rod') === String(index))[0];
    const beadOf = (rod, name) => rod.find((node) => node.getAttribute('data-bead') === String(name))[0];
    const click = (abacus, bead) => abacus.element.fire('click', { target: bead });
    const press = (abacus, rod, key) => {
        const event = { key, target: rod, prevented: false, preventDefault() { this.prevented = true; } };
        abacus.element.fire('keydown', event);

        return event;
    };

    it('exposes each rod as one slider labelled by its place value', () => {
        installDocument();
        const abacus = createInteractiveAbacus({ rods: 5, labels: { group: 'Abacus', rod: (place) => `Place ${place}` } });
        const sliders = abacus.element.find((node) => node.getAttribute('role') === 'slider');

        assert.deepEqual(sliders.map((node) => node.getAttribute('aria-label')), ['Place 10000', 'Place 1000', 'Place 100', 'Place 10', 'Place 1']);
        assert.ok(sliders.every((node) => node.getAttribute('aria-valuemin') === '0' && node.getAttribute('aria-valuemax') === '9'));
        assert.ok(sliders.every((node) => node.getAttribute('tabindex') === '0'));
        assert.equal(abacus.element.find((node) => node.getAttribute('data-bead') !== null && node.getAttribute('tabindex') !== null).length, 0);
    });

    it('builds 76 from taps on the beads and reports each change', () => {
        installDocument();
        const seen = [];
        const abacus = createInteractiveAbacus({ rods: 5, onChange: (value) => seen.push(value) });

        click(abacus, beadOf(rodOf(abacus, 3), 'upper'));
        click(abacus, beadOf(rodOf(abacus, 3), 2));
        click(abacus, beadOf(rodOf(abacus, 4), 'upper'));
        click(abacus, beadOf(rodOf(abacus, 4), 1));

        assert.deepEqual(seen, [50, 70, 75, 76]);
        assert.equal(abacus.getValue(), 76);
        assert.equal(rodOf(abacus, 4).getAttribute('aria-valuenow'), '6');
    });

    it('changes nothing for a touch that never becomes a click', () => {
        installDocument();
        const seen = [];
        const abacus = createInteractiveAbacus({ rods: 5, onChange: (value) => seen.push(value) });
        const bead = beadOf(rodOf(abacus, 4), 1);

        abacus.element.fire('pointerdown', { target: bead });
        abacus.element.fire('touchstart', { target: bead });
        abacus.element.fire('touchmove', { target: bead });

        assert.deepEqual(seen, []);
        assert.equal(abacus.getValue(), 0);
    });

    it('moves a rod with the arrow keys, a digit, Home and End', () => {
        installDocument();
        const abacus = createInteractiveAbacus({ rods: 5 });
        const rod = rodOf(abacus, 4);

        assert.equal(press(abacus, rod, 'ArrowUp').prevented, true);
        assert.equal(abacus.getValue(), 1);
        press(abacus, rod, 'ArrowUp');
        press(abacus, rod, 'ArrowDown');
        assert.equal(abacus.getValue(), 1);
        press(abacus, rod, 'End');
        assert.equal(abacus.getValue(), 9);
        press(abacus, rod, 'ArrowUp');
        assert.equal(abacus.getValue(), 9);
        press(abacus, rod, '4');
        assert.equal(abacus.getValue(), 4);
        press(abacus, rod, 'Home');
        press(abacus, rod, 'ArrowDown');
        assert.equal(abacus.getValue(), 0);
    });

    it('ignores other keys without cancelling them', () => {
        installDocument();
        const abacus = createInteractiveAbacus({ rods: 5 });

        assert.equal(press(abacus, rodOf(abacus, 4), 'Tab').prevented, false);
    });

    it('clears to zero and reports once', () => {
        installDocument();
        const seen = [];
        const abacus = createInteractiveAbacus({ rods: 5, onChange: (value) => seen.push(value) });

        abacus.setValue(76);
        abacus.clear();
        abacus.clear();

        assert.equal(abacus.getValue(), 0);
        assert.deepEqual(seen, [0]);
    });

    it('keeps a larger value written by setValue within its rods', () => {
        installDocument();
        const abacus = createInteractiveAbacus({ rods: 9 });

        abacus.setValue(276);

        assert.equal(abacus.getValue(), 276);
        assert.equal(rodOf(abacus, 6).getAttribute('aria-valuenow'), '2');
    });
});
