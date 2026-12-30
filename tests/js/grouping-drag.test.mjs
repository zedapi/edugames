import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { DRAG } from '../../resources/js/grouping/constants.js';
import { aimAt, landing, pose, remember, shrinkFor } from '../../resources/js/grouping/drag.js';

const box = (left, top, width, height) => ({ left, top, right: left + width, bottom: top + height });
const PAIR = [box(0, 0, 200, 400), box(800, 0, 200, 400)];
const CORNERS = [box(0, 0, 300, 180), box(700, 0, 300, 180), box(0, 220, 300, 180), box(700, 220, 300, 180)];
const FIVE = [...CORNERS, box(400, 380, 200, 20)];
const GRAB = { x: 500, y: 200, cx: 500, cy: 200, ox: 0, oy: 0, reach: 100, shrink: 0.4 };

const pulled = (dx, dy, rects = PAIR) => aimAt(GRAB, rects, GRAB.x + dx, GRAB.y + dy);
const trailTo = (points) => {
    const trail = [];

    points.forEach(([at, x, y]) => remember(trail, { at, x: GRAB.x + x, y: GRAB.y + y }));

    return trail;
};
const released = (points, rects = PAIR) => landing(GRAB, rects, trailTo(points), points.at(-1)[0]);

describe('the tray that lights', () => {
    it('is the one under the pointer, for any number of groups', () => {
        assert.equal(aimAt(GRAB, PAIR, 100, 100), 0);
        assert.equal(aimAt(GRAB, FIVE, 750, 230), 3);
        assert.equal(aimAt(GRAB, FIVE, 500, 390), 4);
    });

    it('lights at 30 percent of the way and not before', () => {
        const way = 400 * DRAG.pull;

        assert.equal(pulled(way - 1, 0), -1);
        assert.equal(pulled(way, 0), 1);
        assert.equal(pulled(-way, 0), 0);
    });

    it('needs at least 48 pixels to a near tray', () => {
        const near = [box(520, 100, 100, 200), box(0, 0, 10, 10)];
        const grab = { ...GRAB, x: 300, cx: 460 };

        assert.equal(aimAt(grab, near, 300 + DRAG.pullMin - 1, 200), -1);
        assert.equal(aimAt(grab, near, 300 + DRAG.pullMin, 200), 0);
    });

    it('needs the direction of the tray within the cone', () => {
        const edge = Math.acos(DRAG.cone);
        const at = (angle) => pulled(Math.cos(angle) * 200, Math.sin(angle) * 200);

        assert.equal(at(edge - 0.01), 1);
        assert.equal(at(edge + 0.01), -1);
    });

    it('never lights from afar with five groups or more', () => {
        assert.equal(pulled(180, 0, FIVE), -1);
        assert.notEqual(pulled(150, -70, CORNERS), -1);
    });

    it('goes out when the card is brought back', () => {
        assert.equal(pulled(200, 0), 1);
        assert.equal(pulled(20, 0), -1);
        assert.equal(pulled(0, 0), -1);
    });
});

describe('the release', () => {
    it('gives the card to the lit tray first, whatever the speed', () => {
        assert.equal(released([[0, 0, 0], [20, 130, 0], [500, 130, 0]]), 1);
        assert.equal(released([[0, 0, 0], [100, 200, 0], [110, 140, 0]]), 1);
    });

    it('takes a throw from 40 pixels on', () => {
        assert.equal(released([[0, 0, 0], [30, DRAG.throwTravel - 1, 0]]), -1);
        assert.equal(released([[0, 0, 0], [30, DRAG.throwTravel, 0]]), 1);
    });

    it('takes a throw from 0.4 pixels a millisecond on', () => {
        const at = (speed) => released([[0, 50, 0], [80, 50 + speed * 80, 0]]);

        assert.equal(at(DRAG.throwSpeed - 0.01), -1);
        assert.equal(at(DRAG.throwSpeed + 0.001), 1);
    });

    it('looks 180 milliseconds ahead by the rule of the light', () => {
        const need = 400 * DRAG.pull;
        const speed = 0.4001;
        const from = need - speed * DRAG.throwAhead;

        assert.ok(from > DRAG.throwTravel);
        assert.equal(released([[0, from - speed * 80, 0], [80, from + 1, 0]]), 1);
        assert.equal(released([[0, from - speed * 80 - 4, 0], [80, from - 4, 0]]), -1);
    });

    it('counts only the last 90 milliseconds', () => {
        assert.equal(released([[0, 0, 0], [10, 100, 0], [10 + DRAG.throwWindow + 1, 100, 0]]), -1);
        assert.equal(released([[0, 0, 0], [40, 60, 0], [40 + DRAG.throwWindow, 100, 0]]), 1);
    });

    it('knows no throw with five groups or more', () => {
        assert.equal(released([[0, 0, 0], [30, 90, -20]], FIVE), -1);
        assert.notEqual(released([[0, 0, 0], [30, 90, -20]], CORNERS), -1);
    });

    it('returns a card that was only pressed', () => {
        assert.equal(released([[0, 0, 0], [80, 0, 0]]), -1);
    });
});

describe('the pose of a held card', () => {
    it('is moved by exactly the way of the pointer', () => {
        assert.match(pose(GRAB, 537, 181), /^translate3d\(37px, -19px, 0\)/);
        assert.match(pose({ ...GRAB, ox: 3, oy: -4 }, 537, 181), /^translate3d\(40px, -23px, 0\)/);
    });

    it('leans at most six degrees and shrinks to its share', () => {
        assert.match(pose(GRAB, 5000, 200), /rotate\(6deg\) scale\(0\.63/);
        assert.match(pose(GRAB, -5000, 200), /rotate\(-6deg\)/);
        assert.match(pose(GRAB, 500, 200), /rotate\(0deg\) scale\(1\.03\)/);
    });

    it('shrinks between an eighth and just over a half', () => {
        assert.equal(shrinkFor({ width: 300 }, { width: 2000, height: 2000 }), 0.12);
        assert.equal(shrinkFor({ width: 300 }, { width: 40, height: 40 }), 0.58);
    });
});
