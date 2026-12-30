import { BOARD } from './constants.js';

const between = (low, value, high) => Math.min(high, Math.max(low, value));

export const gapFor = (width, height) => between(8, Math.round(Math.min(width, height) * 0.02), 14);

export const fitsTeams = (groups, width, height) => groups >= 2 && groups <= BOARD.teamsGroups
    && width >= BOARD.teamsWidth && height >= BOARD.teamsHeight;

const split = (start, size, count, gap) => {
    const free = size - gap * (count - 1);

    return Array.from({ length: count }, (_, index) => {
        const from = Math.round((free * index) / count);

        return { at: start + from + gap * index, size: Math.round((free * (index + 1)) / count) - from };
    });
};

const uprightRows = (groups) => (groups === 2
    ? [[0], [1]]
    : Array.from({ length: Math.ceil(groups / 2) }, (_, row) => [row * 2, row * 2 + 1].filter((index) => index < groups)));

const wideTable = ({ groups, width, height, gap, foot }) => {
    const need = (rows) => rows * BOARD.trayFloor + (rows - 1) * gap;

    if (groups === 3) {
        const total = Math.max(height, BOARD.deckFloor + gap + BOARD.trayFloor);
        const share = total < BOARD.lowThree ? 1.3 / 2.3 : 1 / 2.15;
        const deck = Math.min(total - gap - BOARD.trayFloor, Math.max(BOARD.deckFloor, Math.round((total - gap) * share)));

        return {
            height: total,
            deck: { x: 0, y: 0, width, height: deck },
            trays: split(0, width, 3, gap).map(({ at, size }) => ({ x: at, y: deck + gap, width: size, height: total - deck - gap })),
            before: [],
        };
    }

    const middle = Math.max(BOARD.columnMin, Math.round(width * BOARD.column));
    const left = Math.floor((width - middle - gap * 2) / 2);
    const right = width - middle - gap * 2 - left;
    const rows = [Math.ceil(groups / 2), Math.floor(groups / 2)];
    const total = Math.max(height, need(rows[0]), BOARD.deckFloor + foot);
    const sides = rows.map((count) => split(0, total, count, gap));

    return {
        height: total,
        deck: { x: left + gap, y: 0, width: middle, height: total - foot },
        trays: Array.from({ length: groups }, (_, index) => {
            const { at, size } = sides[index % 2][Math.floor(index / 2)];

            return index % 2
                ? { x: left + middle + gap * 2, y: at, width: right, height: size }
                : { x: 0, y: at, width: left, height: size };
        }),
        before: Array.from({ length: groups }, (_, index) => index).filter((index) => index % 2 === 0),
    };
};

const uprightTable = ({ groups, width, height, gap, long, teams, foot }) => {
    const rows = uprightRows(groups);
    const above = Math.ceil(rows.length / 2);
    const gaps = gap * rows.length;
    const share = teams ? BOARD.deckTeams : (groups > 4 ? BOARD.deckMany : BOARD.deckFew);
    const wanted = Math.max(
        between(BOARD.deckMin, Math.round(height * share), BOARD.deckMax),
        long ? Math.round(height * BOARD.deckLong) : 0,
    );
    const floor = BOARD.deckFloor + foot;
    const total = Math.max(height, floor + gaps + rows.length * BOARD.trayFloor);
    const deck = Math.max(floor, Math.min(Math.max(wanted, floor), total - gaps - rows.length * BOARD.trayFloor));
    const heights = split(0, total - deck - gap, rows.length, gap);
    const trays = [];

    rows.forEach((row, index) => {
        const shift = index < above ? 0 : deck + gap;

        split(0, width, row.length, gap).forEach(({ at, size }, place) => {
            trays[row[place]] = { x: at, y: heights[index].at + shift, width: size, height: heights[index].size };
        });
    });

    return {
        height: total,
        deck: { x: 0, y: heights[above - 1].at + heights[above - 1].size + gap, width, height: deck - foot },
        trays,
        before: rows.slice(0, above).flat(),
    };
};

export function planBoard({ width, height, groups, teams = 1, longest = 0, controls, undo = false }) {
    const gap = gapFor(width, height);
    const wide = teams === 1 && width > height * BOARD.wideFrom;
    const inner = width - gap * 2;
    const column = Math.max(BOARD.columnMin, Math.round(inner * BOARD.column));
    const foot = BOARD.control + gap;
    const half = teams === 1 ? inner : Math.floor((width - BOARD.divider) / 2) - gap * 2;
    const compact = controls.tools > (teams === 1 ? inner - controls.dock - 8 : half);
    const tools = compact ? controls.compact : controls.tools;
    const total = controls.dock + (teams === 1 ? 8 + tools : 0);
    const tableIn = (inColumn) => {
        const room = height - gap * 2 - (inColumn ? 0 : foot);

        return {
            inColumn,
            room,
            ...(wide ? wideTable : uprightTable)({
                groups,
                width: half,
                height: room,
                gap,
                teams: teams > 1,
                long: longest > BOARD.longText,
                foot: teams > 1 || inColumn ? foot : 0,
            }),
        };
    };
    const reaches = wide && groups !== 3 && column >= total && (! undo || column >= BOARD.columnForUndo);
    const first = reaches ? tableIn(true) : null;
    const table = first && first.height <= first.room ? first : tableIn(false);
    const { inColumn, room } = table;
    const scrolls = table.height > room;
    const deck = scrolls && wide && groups !== 3
        ? { ...table.deck, height: Math.max(BOARD.deckFloor, Math.min(room, table.deck.height)) }
        : table.deck;
    const line = height - gap - BOARD.control;
    const start = inColumn ? gap + deck.x + Math.round((column - total) / 2) : gap;
    const place = (left) => {
        const move = (box) => ({ ...box, x: box.x + left + gap, y: box.y + gap });

        return { deck: move(deck), trays: table.trays.map(move) };
    };
    const boards = teams === 1 ? [place(0)] : [place(0), place(Math.floor((width + BOARD.divider) / 2))];

    boards.forEach((board) => {
        board.tools = teams === 1
            ? { x: inColumn ? start + controls.dock + 8 : width - gap - tools, y: line, width: tools }
            : { x: board.deck.x, y: board.deck.y + board.deck.height + gap, width: board.deck.width };
    });

    const free = width - gap * 2 - controls.dock - 16 - (teams === 1 ? tools : 0);
    const inRow = ! inColumn && free >= 420;
    const narrow = wide && deck.width < BOARD.lineColumn;
    const band = deck.width >= BOARD.lineColumn || narrow ? Math.min(deck.width, 560) : Math.min(inner, 420);

    return {
        wide,
        inColumn,
        compact,
        gap,
        scrolls,
        view: inColumn ? height : height - foot,
        height: table.height + gap * 2,
        dock: { x: start, y: line },
        order: { before: table.before, after: table.trays.map((_, index) => index).filter((index) => ! table.before.includes(index)) },
        boards,
        line: inRow
            ? { x: gap + controls.dock + 8, bottom: line + BOARD.control, width: free, form: 'whole' }
            : {
                x: Math.round(boards[0].deck.x + deck.width / 2 - band / 2),
                bottom: Math.min(line - gap, boards[0].deck.y + deck.height),
                width: band,
                form: narrow ? 'column' : (band < BOARD.lineWhole ? 'short' : 'whole'),
            },
    };
}

export function planCard({ width, height }, longest = 0) {
    const long = longest > BOARD.longText;
    const free = height - (height < 190 ? 30 : 42);
    const wide = Math.min(Math.round(width * 0.92), 460);
    const tall = Math.max(80, Math.min(free, Math.max(Math.round(wide * (long ? 1 : 0.72)), 176)));
    const broad = Math.max(200, Math.min(wide, Math.round(tall * (long ? 4 : 2.6))));

    return {
        width: Math.min(broad, width),
        height: tall,
        x: Math.round((width - Math.min(broad, width)) / 2),
        y: Math.max(4, Math.round((height - tall) / 2 - (height < 190 ? 10 : 14))),
    };
}
