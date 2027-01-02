export const GAP = 6;
export const STEPS = 60;

const halfway = (a, b) => [(a[0] + b[0]) / 2, (a[1] + b[1]) / 2];
const apart = (a, b) => Math.hypot(a[0] - b[0], a[1] - b[1]);

function bend(from, over, till) {
    const count = Math.max(1, Math.ceil((2 * Math.max(apart(from, over), apart(over, till))) / GAP));

    return Array.from({ length: count }, (_, index) => {
        const t = (index + 1) / count;
        const [a, b, c] = [(1 - t) ** 2, 2 * t * (1 - t), t ** 2];

        return [a * from[0] + b * over[0] + c * till[0], a * from[1] + b * over[1] + c * till[1]];
    });
}

export function smooth(points) {
    const last = points.at(-1);
    const line = [points[0]];

    points.slice(1, -1).forEach((point, index) => line.push(...bend(line.at(-1), point, halfway(point, points[index + 2]))));

    if (points.length > 1) {
        line.push(...bend(line.at(-1), halfway(line.at(-1), last), last));
    }

    return line;
}

function frameOf(points, width) {
    const [across, down] = [points.map(([x]) => x), points.map(([, y]) => y)];
    const edge = (pick, list) => list.reduce((found, value) => pick(found, value));

    return [edge(Math.min, across) - width / 2, edge(Math.min, down) - width / 2, edge(Math.max, across) + width / 2, edge(Math.max, down) + width / 2];
}

export function strokeOf({ kind, colour, width, held = false }, points) {
    const line = smooth(points);

    return { kind, colour, width, held, points: line, frame: frameOf(line, width), line: Symbol(kind) };
}

export const newSheet = (layout = '') => ({ layout, strokes: [], past: [], future: [], before: null });
export const isUsed = ({ strokes, past, future }) => strokes.length + past.length + future.length > 0;

function change(sheet, strokes) {
    sheet.past = [...sheet.past, sheet.strokes].slice(-STEPS);
    sheet.future = [];
    sheet.strokes = strokes;
}

export function settle(sheet) {
    if (sheet.before === null) {
        return;
    }

    const rubbed = sheet.strokes;
    sheet.strokes = sheet.before;
    sheet.before = null;
    change(sheet, rubbed);
}

export function takeBack(sheet) {
    if (sheet.before !== null) {
        sheet.strokes = sheet.before;
        sheet.before = null;
    }
}

export function add(sheet, stroke) {
    settle(sheet);
    change(sheet, [...sheet.strokes, stroke]);
}

export function clear(sheet) {
    settle(sheet);

    if (sheet.strokes.length === 0) {
        return false;
    }

    change(sheet, []);

    return true;
}

function swap(sheet, from, to) {
    settle(sheet);

    if (sheet[from].length === 0) {
        return false;
    }

    sheet[to] = [...sheet[to], sheet.strokes];
    sheet.strokes = sheet[from].at(-1);
    sheet[from] = sheet[from].slice(0, -1);

    return true;
}

export const undo = (sheet) => swap(sheet, 'past', 'future');
export const redo = (sheet) => swap(sheet, 'future', 'past');

function toPath([x, y], from, till) {
    const [across, down] = [till[0] - from[0], till[1] - from[1]];
    const length = across ** 2 + down ** 2;
    const t = length === 0 ? 0 : Math.max(0, Math.min(1, ((x - from[0]) * across + (y - from[1]) * down) / length));

    return Math.hypot(x - from[0] - t * across, y - from[1] - t * down);
}

const isNear = ([left, top, right, bottom], from, till, radius) => Math.max(from[0], till[0]) + radius >= left
    && Math.min(from[0], till[0]) - radius <= right
    && Math.max(from[1], till[1]) + radius >= top
    && Math.min(from[1], till[1]) - radius <= bottom;

function cut(stroke, from, till, radius) {
    if (!isNear(stroke.frame, from, till, radius)) {
        return [stroke];
    }

    const reach = radius + stroke.width / 2;
    const pieces = [[]];

    stroke.points.forEach((point) => {
        if (toPath(point, from, till) > reach) {
            pieces.at(-1).push(point);
        } else if (pieces.at(-1).length > 0) {
            pieces.push([]);
        }
    });

    return pieces[0].length === stroke.points.length
        ? [stroke]
        : pieces.filter((points) => points.length > 1).map((points) => ({ ...stroke, points, frame: frameOf(points, stroke.width) }));
}

export function rub(sheet, from, till, radius, moved = 0) {
    const lower = ([x, y]) => [x, y + moved];
    const left = sheet.strokes.flatMap((stroke) => (stroke.held
        ? cut(stroke, lower(from), lower(till), radius)
        : cut(stroke, from, till, radius)));

    if (left.length === sheet.strokes.length && left.every((stroke, index) => stroke === sheet.strokes[index])) {
        return false;
    }

    sheet.before ??= sheet.strokes;
    sheet.strokes = left;

    return true;
}
