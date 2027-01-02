import { phrase } from './support.js';

export const WIDTH = 1200;
export const HEIGHTS = { groups: 484, jumps: 460 };
export const SIZE = 60;
export const COLORS = {
    main: '#2340E6',
    mainTint: '#DDE4FF',
    rest: '#B54708',
    text: '#14183A',
    axis: '#667085',
};

const num = (value) => Number(value.toFixed(2));
const escape = (value) => String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const attributes = (map) => Object.entries(map).filter(([, value]) => value !== undefined).map(([key, value]) => ` ${key}="${typeof value === 'number' ? num(value) : escape(value)}"`).join('');
const tag = (name, map) => `<${name}${attributes(map)}/>`;
const text = (value, x, y, { role, reach, fill = COLORS.text, weight = 600 } = {}) => `<text${attributes({ class: reach === undefined ? undefined : 'ls-hop', 'data-role': role, 'data-reach': reach, x, y, 'text-anchor': 'middle', 'font-size': SIZE, 'font-weight': weight, fill })}>${escape(value)}</text>`;

export const widthOf = (value) => [...String(value)].reduce((sum, char) => sum + (/\s/.test(char) ? 0.27 : /[0-9+]/.test(char) ? 0.63 : /\p{Script=Cyrillic}/u.test(char) ? 0.6 : 0.48), 0) * SIZE;

const whole = (value, least) => Number.isInteger(value) && value >= least;

export function assert(truth, message) {
    if (!truth) {
        throw new Error(message);
    }
}

export function pattern(size) {
    if (size === 4) {
        return [[0, 0], [1, 0], [0, 1], [1, 1]];
    }
    if (size === 5) {
        return [[0, 0], [2, 0], [1, 1], [0, 2], [2, 2]];
    }
    if (size === 6) {
        return [[0, 0], [1, 0], [0, 1], [1, 1], [0, 2], [1, 2]];
    }

    const lines = Math.ceil(size / 3);
    const across = Math.min(size, 3);

    return Array.from({ length: size }, (_, i) => {
        const inLine = Math.floor(i / 3) === lines - 1 ? size - (lines - 1) * 3 : 3;

        return [(i % 3) + (across - inLine) / 2, Math.floor(i / 3)];
    });
}

function dot(thing, cx, cy, r, map) {
    return thing
        ? tag('image', { 'data-role': map['data-role'], 'data-group': map['data-group'], href: thing, x: cx - r * 1.05, y: cy - r * 1.36, width: r * 2.1, height: r * 2.52 })
        : tag('circle', { ...map, cx, cy, r });
}

function cluster(thing, size, cx, cy, diameter, map) {
    const places = pattern(size);
    const pitch = diameter * (size === 5 ? 1.05 : 1.3);
    const across = Math.max(...places.map(([x]) => x));
    const down = Math.max(...places.map(([, y]) => y));
    const radius = map['data-shape'] === 'ring' ? diameter / 2 - 5 : diameter / 2;

    return places.map(([x, y]) => dot(thing, cx + (x - across / 2) * pitch, cy + (y - down / 2) * pitch, radius, map)).join('');
}

function extent(size) {
    const places = pattern(size);
    const factor = size === 5 ? 1.05 : 1.3;

    return [Math.max(...places.map(([x]) => x)) * factor + 1, Math.max(...places.map(([, y]) => y)) * factor + 1];
}

function groups({ total, size, made, hint = false }, thing, words) {
    assert(whole(total, 1) && whole(size, 1) && whole(made, 1) && made * size <= total, 'groups: made · size must be at most total');
    const rest = total - made * size;
    assert(!hint || rest >= size, 'groups: a hint needs a rest of at least one more group');

    const loose = hint ? rest - size : rest;
    const boxes = made + (hint ? 1 : 0);
    const gap = 24;
    const hintGap = hint ? 40 : 0;
    const looseGap = loose > 0 ? (hint ? 88 : 48) : 0;
    const counted = phrase(words, 'count', { count: loose });
    const [looseAcross, looseDown] = loose > 0 ? extent(Math.min(loose, 2)) : [0, 0];
    const [across, down] = extent(size);
    const [looseLabel, looseWidth, boxWidth, diameter] = [...(hint ? [] : [phrase(words, 'left', { count: loose })]), counted].map((label) => {
        const aside = loose > 0 ? Math.max(Math.ceil(widthOf(label)), looseAcross * 64) : 0;
        const box = Math.min(280, (WIDTH - 80 - aside - looseGap - hintGap - gap * (made - 1)) / boxes);

        return [label, aside, box, Math.min(72, (box - 36) / across)];
    }).find(([, , , wide], index, all) => wide >= 56 || index === all.length - 1);
    assert(diameter >= 56, 'groups: too many dots to draw them 56 px wide');

    const boxHeight = Math.max(Math.min(340, boxWidth * 1.2), diameter * down + 48);
    const top = (HEIGHTS.groups - boxHeight - 74) / 2;
    const middle = top + boxHeight / 2;
    const under = top + boxHeight + 74;
    let x = (WIDTH - (boxes * boxWidth + gap * (made - 1) + hintGap + looseGap + looseWidth)) / 2;
    let out = '';

    for (let i = 0; i < made; i += 1) {
        out += tag('rect', { 'data-role': 'box', x, y: top, width: boxWidth, height: boxHeight, rx: 28, fill: COLORS.mainTint, stroke: COLORS.main, 'stroke-width': 6 })
            + cluster(thing, size, x + boxWidth / 2, middle, diameter, { 'data-role': 'dot', 'data-group': i, fill: COLORS.main })
            + text(phrase(words, 'count', { count: size }), x + boxWidth / 2, under, { role: 'count' });
        x += boxWidth + (i < made - 1 ? gap : 0);
    }

    if (hint) {
        x += hintGap;
        out += tag('rect', { 'data-role': 'hint-box', x, y: top, width: boxWidth, height: boxHeight, rx: 28, fill: 'none', stroke: COLORS.main, 'stroke-width': 6, 'stroke-dasharray': '22 14' })
            + cluster(thing, size, x + boxWidth / 2, middle, diameter, { 'data-role': 'dot', 'data-group': 'hint', 'data-shape': 'ring', fill: 'none', stroke: COLORS.main, 'stroke-width': 10 })
            + text(phrase(words, 'more', { count: size }), x + boxWidth / 2, under, { role: 'more', fill: COLORS.main, weight: 700 });
        x += boxWidth;
    }

    if (loose > 0) {
        x += looseGap;
        const pitch = diameter * 1.3;
        const lines = Math.ceil(loose / 2);
        assert(lines * pitch * (looseDown || 1) <= boxHeight, 'groups: the rest does not fit');

        for (let i = 0; i < loose; i += 1) {
            const inLine = Math.floor(i / 2) === lines - 1 ? loose - (lines - 1) * 2 : 2;
            const cx = x + looseWidth / 2 + ((i % 2) - (inLine - 1) / 2) * pitch;
            const cy = middle + (Math.floor(i / 2) - (lines - 1) / 2) * pitch;
            out += dot(thing, cx, cy, diameter / 2, { 'data-role': 'dot', 'data-group': 'rest', fill: COLORS.rest });
        }

        out += text(looseLabel, x + looseWidth / 2, under, { role: 'rest', fill: COLORS.rest, weight: 700 });
    }

    return out;
}

function jumps({ to, step, max }) {
    assert(whole(to, 1) && whole(step, 1) && whole(max, 1) && to <= max, 'jumps: to must lie on the line');
    const left = 80;
    const unit = (WIDTH - left * 2) / max;
    assert(unit >= 24, 'jumps: the line is too long to draw every whole number');

    const at = (value) => left + value * unit;
    const line = 250;
    const reached = Math.floor(to / step) * step;
    const rest = to - reached;
    const nearest = [reached, reached + step].filter((value) => value <= max && value !== to);
    const low = rest > 0 && nearest.some((value) => Math.abs(at(value) - at(to)) - (widthOf(value) + widthOf(to)) / 2 < SIZE);
    const arc = (from, till, height, colour, role) => tag('path', {
        'data-role': role,
        'data-from': from,
        'data-to': till,
        pathLength: 1,
        d: `M${num(at(from))} ${line}A${num((at(till) - at(from)) / 2)} ${height} 0 0 1 ${num(at(till))} ${line}`,
        fill: 'none',
        stroke: colour,
        'stroke-width': 8,
        'stroke-linecap': 'round',
    });
    let out = tag('line', { x1: at(0), y1: line, x2: at(max), y2: line, stroke: COLORS.axis, 'stroke-width': 6, 'stroke-linecap': 'round' });

    for (let value = 0; value <= max; value += 1) {
        const long = value % step === 0;
        const half = long ? 26 : 14;
        out += tag('line', { 'data-role': 'tick', 'data-value': value, x1: at(value), y1: line - half, x2: at(value), y2: line + half, stroke: COLORS.axis, 'stroke-width': long ? 6 : 4 });

        if (long) {
            out += text(value, at(value), line + 96, { role: 'axis-label', reach: value > 0 && value <= reached ? value / step : undefined });
        }
    }

    const span = Math.min(120, (step * unit) / 2);

    for (let from = 0; from < reached; from += step) {
        out += `<g class="ls-hop" data-jump="${from / step + 1}">${arc(from, from + step, span, COLORS.main, 'arc')}${text(`+${step}`, at(from + step / 2), line - span - 26, { role: 'arc-label', fill: COLORS.main, weight: 700 })}</g>`;
    }

    if (rest > 0) {
        const small = Math.min(60, span / 2);
        const clear = reached > 0 ? at(reached - step / 2) + (widthOf(`+${step}`) + widthOf(`+${rest}`)) / 2 + 8 : 0;
        const aside = Math.max(at(reached + rest / 2), span - small < SIZE ? clear : 0);
        out += `<g class="ls-hop" data-jump="${reached / step + 1}">${tag('line', { 'data-role': 'to-tick', x1: at(to), y1: line - 26, x2: at(to), y2: line + (low ? 112 : 26), stroke: COLORS.rest, 'stroke-width': 6 })}${arc(reached, to, small, COLORS.rest, 'rest-arc')}${text(`+${rest}`, aside, line - small - 26, { role: 'rest-label', fill: COLORS.rest, weight: 700 })}${text(to, at(to), line + (low ? 172 : 96), { role: 'to-label', fill: COLORS.rest, weight: 700 })}</g>`;
    }

    return out;
}

const SCENES = { groups, jumps };

export function drawing(scene, thing, words) {
    assert(Object.hasOwn(SCENES, scene.type), `${scene.type}: there is no such drawing`);

    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${WIDTH} ${HEIGHTS[scene.type]}" aria-hidden="true">${SCENES[scene.type](scene, thing, words)}</svg>`;
}
