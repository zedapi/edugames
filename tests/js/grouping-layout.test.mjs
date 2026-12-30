import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { BOARD } from '../../resources/js/grouping/constants.js';
import { fitsTeams, gapFor, planBoard, planCard } from '../../resources/js/grouping/layout.js';

const CONTROLS = { dock: 96, tools: 101, compact: 101 };
const FOUR = { dock: 96, tools: 229, compact: 160 };
const SIZES = [
    [1440, 832], [1280, 576], [1024, 536], [1024, 704], [768, 960], [768, 756], [780, 776], [820, 796],
    [390, 788], [320, 512], [568, 264], [740, 296], [667, 311], [844, 326], [1920, 1012],
];

const crosses = (one, two) => one.x < two.x + two.width && two.x < one.x + one.width
    && one.y < two.y + two.height && two.y < one.y + one.height;

const boxes = (board) => [...board.trays, board.deck];

const everyPlan = (check) => {
    for (const [width, height] of SIZES) {
        for (let groups = 2; groups <= 8; groups += 1) {
            for (const longest of [12, 200]) {
                for (const undo of [false, true]) {
                    const given = { width, height, groups, longest, undo, controls: undo ? FOUR : CONTROLS };

                    check(planBoard(given), given, `${width}x${height}, ${groups} groups, ${longest} long, undo ${undo}`);
                }
            }
        }
    }
};

describe('the line of the queue', () => {
    const controls = { dock: 96, tools: 90, compact: 90 };
    const lineOf = (width, height, groups = 4) => planBoard({ width, height, groups, controls });

    it('stays in the column of the deck where that is narrow, and over no tray', () => {
        for (const [width, height] of [[740, 310], [568, 270], [1024, 550], [667, 325]]) {
            const { line, boards: [{ deck }] } = lineOf(width, height);

            assert.equal(line.form, 'column', `${width}x${height}`);
            assert.deepEqual([line.x, line.width], [deck.x, deck.width], `${width}x${height}`);
        }
    });

    it('is short on a phone and whole where there is room', () => {
        assert.equal(lineOf(320, 518).line.form, 'short');
        assert.equal(lineOf(390, 794).line.form, 'short');
        assert.equal(lineOf(820, 810).line.form, 'whole');
        assert.equal(lineOf(1440, 850).line.form, 'whole');
    });
});

describe('the board of one player', () => {
    it('lays out no tray over another, over the deck or out of the board', () => {
        everyPlan((plan, given, name) => {
            const parts = boxes(plan.boards[0]);

            parts.forEach((one, at) => {
                parts.slice(at + 1).forEach((two) => assert.equal(crosses(one, two), false, name));
                assert.ok(one.x >= plan.gap && one.x + one.width <= given.width - plan.gap + 0.5, name);
                assert.ok(one.y >= plan.gap && one.y + one.height <= plan.height - plan.gap + 0.5, name);
                Object.values(one).forEach((value) => assert.equal(Number.isInteger(value), true, name));
            });
        });
    });

    it('keeps the floors of trays and deck', () => {
        everyPlan((plan, given, name) => {
            plan.boards[0].trays.forEach((tray) => assert.ok(tray.height >= BOARD.trayFloor, `${name}: ${tray.height}`));
            assert.ok(plan.boards[0].deck.height >= BOARD.deckFloor, name);
        });
    });

    it('scrolls only when the floors do not fit', () => {
        everyPlan((plan, given, name) => {
            const rows = given.groups === 3 && plan.wide ? 1 : Math.ceil(given.groups / 2);
            const room = plan.view - plan.gap * 2;
            const least = plan.wide && given.groups !== 3
                ? Math.max(BOARD.deckFloor, rows * BOARD.trayFloor + (rows - 1) * plan.gap)
                : BOARD.deckFloor + rows * (BOARD.trayFloor + plan.gap);

            assert.equal(plan.scrolls, least > room, name);
        });
    });

    it('keeps home, settings and the other buttons off every tray and the deck', () => {
        everyPlan((plan, given, name) => {
            if (plan.scrolls) return;

            const board = plan.boards[0];
            const buttons = [
                { ...plan.dock, width: given.controls.dock, height: 44 },
                { x: board.tools.x, y: board.tools.y, width: board.tools.width, height: 44 },
            ];

            assert.equal(crosses(...buttons), false, name);
            buttons.forEach((button) => {
                assert.ok(button.x >= 0 && button.x + button.width <= given.width, name);
                boxes(board).forEach((part) => assert.equal(crosses(button, part), false, name));
            });
        });
    });

    it('chooses the table from the outer size alone', () => {
        for (const tools of [60, 101, 180, 260, 400]) {
            for (const undo of [false, true]) {
                const plan = (width, height) => planBoard({ width, height, groups: 4, undo, controls: { dock: 96, tools, compact: tools } });

                assert.equal(plan(1050, 1000).wide, false);
                assert.equal(plan(1051, 1000).wide, true);
                assert.equal(plan(768, 756).wide, false);
                assert.equal(plan(820, 776).wide, true);
            }
        }
    });

    it('puts the buttons under the deck only where the column holds them', () => {
        const place = (width, options = {}) => planBoard({ width, height: 600, groups: 4, controls: CONTROLS, ...options }).inColumn;
        const undoFrom = (BOARD.columnForUndo - 0.5) / BOARD.column + 24;

        assert.equal(place(740), true);
        assert.equal(place(740, { controls: { dock: 96, tools: 200, compact: 200 } }), false);
        assert.equal(place(Math.floor(undoFrom) - 2, { undo: true, controls: FOUR }), false);
        assert.equal(place(Math.ceil(undoFrom) + 2, { undo: true, controls: FOUR }), true);
        assert.equal(place(1440, { groups: 3 }), false);
        assert.equal(place(1440, { teams: 2 }), false);
    });

    it('gives the deck its share of an upright board', () => {
        const share = (options) => {
            const plan = planBoard({ width: 700, height: 900, groups: 4, controls: CONTROLS, ...options });
            const inner = plan.view - plan.gap * 2;

            return plan.boards[0].deck.height / inner;
        };

        assert.ok(Math.abs(share({}) - 0.36) < 0.01);
        assert.ok(Math.abs(share({ groups: 6 }) - 0.32) < 0.01);
        assert.ok(Math.abs(share({ longest: 91 }) - 0.46) < 0.01);
        assert.ok(Math.abs(share({ longest: 90 }) - 0.36) < 0.01);
        assert.equal(planBoard({ width: 900, height: 1400, groups: 2, controls: CONTROLS }).boards[0].deck.height, 340);
        assert.ok(planBoard({ width: 900, height: 1400, groups: 2, longest: 120, controls: CONTROLS }).boards[0].deck.height > 340);
    });

    it('shares a low board of three groups 1.3 to 1', () => {
        const { deck, trays } = planBoard({ width: 740, height: 296, groups: 3, controls: CONTROLS }).boards[0];

        assert.ok(Math.abs(deck.height / trays[0].height - 1.3) < 0.03);
    });

    it('names first every tray above or left of the deck', () => {
        everyPlan((plan, given, name) => {
            const { deck, trays } = plan.boards[0];
            const { before, after } = plan.order;

            assert.deepEqual([...before, ...after].sort(), trays.map((_, index) => index), name);
            before.forEach((index) => assert.ok(trays[index].y + trays[index].height <= deck.y || trays[index].x + trays[index].width <= deck.x, name));
            after.forEach((index) => assert.ok(trays[index].y >= deck.y + deck.height || trays[index].x >= deck.x + deck.width, name));
        });

        const upright = (groups) => planBoard({ width: 390, height: 788, groups, controls: CONTROLS }).order.before;

        assert.deepEqual([2, 3, 4, 5, 6, 7, 8].map((groups) => upright(groups).length), [1, 2, 2, 4, 4, 4, 4]);
    });

    it('keeps the order of the teacher: left to right, then down', () => {
        everyPlan((plan, given, name) => {
            const { trays } = plan.boards[0];

            for (let index = 1; index < trays.length; index += 1) {
                const [one, two] = [trays[index - 1], trays[index]];

                assert.ok(two.x > one.x || two.y > one.y, name);
            }
        });
    });
});

describe('buttons too wide for a phone', () => {
    it('gives way to the short form only where the long one does not fit', () => {
        const compact = (width) => planBoard({ width, height: 788, groups: 4, undo: true, controls: FOUR }).compact;

        assert.equal(compact(96 + 8 + 229 + 16), false);
        assert.equal(compact(96 + 8 + 229 + 15), true);
    });
});

describe('the board of two teams', () => {
    it('gives each half an upright board of the same shape', () => {
        for (const [width, height] of [[1024, 536], [1366, 577], [1920, 901], [1440, 832]]) {
            for (const groups of [2, 3, 4]) {
                const plan = planBoard({ width, height, groups, teams: 2, controls: CONTROLS });
                const [one, two] = plan.boards;
                const shift = two.deck.x - one.deck.x;

                assert.equal(plan.wide, false);
                assert.equal(plan.scrolls, false);
                boxes(two).forEach((box, index) => assert.deepEqual({ ...box, x: box.x - shift }, boxes(one)[index]));
                boxes(one).forEach((box) => assert.ok(box.x + box.width <= width / 2 - 2));
                boxes(two).forEach((box) => assert.ok(box.x >= width / 2 + 2 && box.x + box.width <= width));
                [one, two].forEach((board) => {
                    const tools = { ...board.tools, height: 44 };

                    boxes(board).forEach((box) => assert.equal(crosses(tools, box), false));
                });
            }
        }
    });

    it('needs two to four groups and a window of 1024 by 600', () => {
        assert.equal(fitsTeams(4, 1024, 600), true);
        assert.equal(fitsTeams(5, 1024, 600), false);
        assert.equal(fitsTeams(4, 1023, 600), false);
        assert.equal(fitsTeams(4, 1024, 599), false);
    });
});

describe('the card', () => {
    it('stays inside its deck with room for the edges under it', () => {
        for (const height of [104, 141, 190, 256, 340, 620]) {
            for (const width of [207, 304, 374, 395, 560, 1400]) {
                for (const longest of [10, 200]) {
                    const card = planCard({ width, height }, longest);

                    assert.ok(card.x >= 0 && card.x + card.width <= width);
                    assert.ok(card.y >= 0 && card.y + card.height + 16 <= height, `${width}x${height}: ${JSON.stringify(card)}`);
                }
            }
        }
    });
});

describe('the gap', () => {
    it('follows the smaller side', () => {
        assert.deepEqual([gapFor(320, 512), gapFor(768, 900), gapFor(1440, 832)], [8, 14, 14]);
    });
});
