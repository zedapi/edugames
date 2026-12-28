import { createHash } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '..');
const topicsDir = path.join(root, 'resources/data/maths/uz/topics');
const manifestFile = path.join(root, 'resources/data/maths/pictures.json');
const imagesDir = path.join(root, 'public/images/maths');
const artDir = path.join(root, 'resources/data/maths/art');
const fontsDir = path.join(root, 'public/fonts/app-onest');
const FONTS = { 600: 'Onest-SemiBold.woff2', 700: 'Onest-Bold.woff2' };
const MOST_BYTES = { groups: 125000, jumps: 125000, bars: 125000, strip: 85000, cover: 40000 };
const QUALITIES = [82, 78, 74, 70, 68];

export const WIDTH = 1200;
export const WIDTHS = { groups: WIDTH, jumps: WIDTH, bars: WIDTH, strip: WIDTH, cover: 640 };
export const HEIGHTS = { groups: 800, jumps: 800, bars: 960, strip: 540, cover: 360 };
export const SIZE = 60;
export const COLORS = {
    main: '#2340E6',
    mainLight: '#4A63F5',
    rest: '#B54708',
    cream: '#FFFDF6',
    text: '#14183A',
    axis: '#667085',
    grid: '#948872',
    shadow: '#7A4A12',
};

const area = (left, top, right, bottom) => ({ left, top, right, bottom });
const TABLE = area(0, 400, 1200, 790);
const STRIP_SOURCE = 675;
const STRIP = { top: 100 };
export const AREAS = {
    groups: { 'apple-table': TABLE, 'magnifier-table': TABLE },
    jumps: { 'leap-board': area(62, 310, 1138, 706) },
    bars: {
        'library-board': area(62, 396, 1138, 892),
        'compare-board': area(66, 406, 1138, 892),
        'fruit-board': area(62, 394, 1138, 890),
        'reading-board': area(60, 373, 1138, 884),
        'search-board': area(64, 398, 1140, 890),
    },
    strip: { 'orchard-teacher': STRIP, 'orchard-pair': STRIP, 'orchard-thinking': STRIP, 'orchard-tug': STRIP, 'orchard-quiz': STRIP },
    cover: { 'orchard-thinking': area(268, 94, 620, 266), 'orchard-teacher': area(284, 28, 620, 332) },
};
export const heightOf = (scene) => (scene.type === 'strip' && scene.height) || HEIGHTS[scene.type];
const ICONS = { apple: 180 / 216, grapes: 144 / 216, pomegranate: 188 / 216 };

const num = (value) => Number(value.toFixed(2));
const escape = (value) => String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const attributes = (map) => Object.entries(map).filter(([, value]) => value !== undefined).map(([key, value]) => ` ${key}="${typeof value === 'number' ? num(value) : value}"`).join('');
const tag = (name, map) => `<${name}${attributes(map)}/>`;
const text = (value, x, y, { role, fill = COLORS.text, weight = 600, anchor = 'middle', size = SIZE } = {}) => `<text${attributes({ 'data-role': role, x, y, 'text-anchor': anchor, 'font-size': size, 'font-weight': weight, fill })}>${escape(value)}</text>`;
const advance = (char) => [[/\s/, 17], [/1/, 24], [/[0-9]/, 38], [/[+]/, 36], [/[-']/, 28], [/[ijl]/, 15], [/[frt]/, 25], [/[mw]/, 52], [/[A-Z]/, 46]]
    .find(([pattern]) => pattern.test(char))?.[1] ?? 37;
export const widthOf = (value) => [...String(value)].reduce((sum, char) => sum + advance(char), 0) * (SIZE / 60);
const picture = (name, map) => tag('image', { ...map, href: `art:${name}` });

function assert(truth, message) {
    if (!truth) {
        throw new Error(message);
    }
}

const whole = (value, least) => Number.isInteger(value) && value >= least;

function pattern(size) {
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

const APPLE = { most: 86, least: 66, tall: 1.2 };
const PILL = { top: 412, height: 80, pad: 22 };
const BOX = { top: 452, bottom: 776, inner: 264, middle: 634, side: 14 };

const spacing = (size) => (size === 5 ? { x: 2, y: -0.3 * APPLE.tall } : { x: 8, y: 8 });

function fitting(size, width) {
    const places = pattern(size);
    const across = Math.max(...places.map(([x]) => x));
    const down = Math.max(...places.map(([, y]) => y));
    const tall = size === 5 ? BOX.inner / 3 : (BOX.inner - 8 * down) / (APPLE.tall * (down + 1));
    return Math.min(APPLE.most, Math.floor(Math.min((width - BOX.side * 2 - spacing(size).x * across) / (across + 1), tall)));
}

function apple(x, y, wide, group) {
    const high = wide * APPLE.tall;
    return tag('ellipse', { 'data-role': 'shadow', cx: x + wide / 2, cy: y + high - 5, rx: wide * 0.34, ry: 6, fill: COLORS.shadow, opacity: 0.2 })
        + picture('apple', { 'data-role': 'dot', 'data-group': group, x, y, width: wide, height: high });
}

function cluster(size, cx, wide, group) {
    const places = pattern(size);
    const pitchX = wide + spacing(size).x;
    const pitchY = size === 5 ? wide * 0.9 : wide * APPLE.tall + 8;
    const across = Math.max(...places.map(([x]) => x));
    const down = Math.max(...places.map(([, y]) => y));
    return places.map(([x, y]) => apple(cx + (x - across / 2) * pitchX - wide / 2, BOX.middle + (y - down / 2) * pitchY - (wide * APPLE.tall) / 2, wide, group)).join('');
}

const pillWidth = (label) => Math.ceil(widthOf(label)) + PILL.pad * 2;

const pill = (label, cx, colour, role) => tag('rect', { 'data-role': 'pill', x: cx - pillWidth(label) / 2, y: PILL.top, width: pillWidth(label), height: PILL.height, rx: PILL.height / 2, fill: colour })
    + text(label, cx, PILL.top + PILL.height / 2 + 21, { role, fill: COLORS.cream, weight: 700 });

const frame = (role, x, width, extra) => tag('rect', { 'data-role': role, x, y: BOX.top, width, height: BOX.bottom - BOX.top, rx: 28, fill: COLORS.cream, stroke: COLORS.main, 'stroke-width': 6, ...extra });

function groups({ total, size, made, hint = false }) {
    assert(whole(total, 1) && whole(size, 1) && whole(made, 1) && made * size <= total, 'groups: made · size must be at most total');
    const rest = total - made * size;
    assert(!hint || rest >= size, 'groups: a hint needs a rest of at least one more group');
    const loose = hint ? rest - size : rest;
    const gap = hint ? 14 : 16;
    const hintWidth = hint ? 260 : 0;
    const hintGap = hint ? Math.ceil(pillWidth(`yana ${size} ta`) / 2) + 18 - hintWidth / 2 : 0;
    const looseGap = loose > 0 ? (hint ? hintGap : 24) : 0;
    const looseLabel = `${loose} ta${hint ? '' : ' ortdi'}`;
    const perLine = loose > 4 ? 3 : 2;
    const inLine = Math.min(loose, perLine);
    const looseRoom = loose > 0 ? Math.max(pillWidth(looseLabel), inLine * APPLE.most + (inLine - 1) * 8) : 0;
    const margin = 24;
    const boxWidth = Math.min(hint ? 196 : 300, Math.floor((WIDTH - margin * 2 - looseRoom - looseGap - hintGap - hintWidth - gap * (made - 1)) / made));
    const wide = fitting(size, boxWidth);
    assert(wide >= APPLE.least, 'groups: too many apples to draw them 66 px wide');
    const lines = Math.ceil(loose / perLine);
    assert(lines * (wide * APPLE.tall + 8) - 8 <= BOX.inner, 'groups: the rest does not fit');
    let x = (WIDTH - (made * boxWidth + gap * (made - 1) + hintGap + hintWidth + looseGap + looseRoom)) / 2;
    assert(x >= margin, 'groups: the row does not fit');
    assert(pillWidth(`${size} ta`) + 6 <= boxWidth + gap, 'groups: the labels do not fit');
    let out = '';
    for (let i = 0; i < made; i += 1) {
        out += frame('box', x, boxWidth, { 'fill-opacity': 0.9 })
            + cluster(size, x + boxWidth / 2, wide, i)
            + pill(`${size} ta`, x + boxWidth / 2, COLORS.main, 'count');
        x += boxWidth + (i < made - 1 ? gap : 0);
    }
    if (hint) {
        x += hintGap;
        out += frame('hint-box', x, hintWidth, { 'fill-opacity': 0.75, 'stroke-dasharray': '22 14' })
            + cluster(size, x + hintWidth / 2, wide, 'hint')
            + pill(`yana ${size} ta`, x + hintWidth / 2, COLORS.main, 'more');
        x += hintWidth;
    }
    if (loose > 0) {
        x += looseGap;
        for (let i = 0; i < loose; i += 1) {
            const line = Math.floor(i / perLine);
            const here = line === lines - 1 ? loose - (lines - 1) * perLine : perLine;
            out += apple(
                x + looseRoom / 2 + ((i % perLine) - (here - 1) / 2) * (wide + 8) - wide / 2,
                BOX.middle + (line - (lines - 1) / 2) * (wide * APPLE.tall + 8) - (wide * APPLE.tall) / 2,
                wide,
                'rest',
            );
        }
        out += pill(looseLabel, x + looseRoom / 2, COLORS.rest, 'rest');
    }
    return out;
}

function jumps({ to, step, max }, board) {
    assert(whole(to, 1) && whole(step, 1) && whole(max, 1) && to <= max, 'jumps: to must lie on the line');
    const left = board.left + 60;
    const unit = (board.right - 60 - left) / max;
    assert(unit >= 24, 'jumps: the line is too long to draw every whole number');
    const at = (value) => left + value * unit;
    const reached = Math.floor(to / step) * step;
    const rest = to - reached;
    const nearest = [reached, reached + step].filter((value) => value <= max && value !== to);
    const low = rest > 0 && nearest.some((value) => Math.abs(at(value) - at(to)) - (widthOf(value) + widthOf(to)) / 2 < SIZE);
    const span = Math.min(120, (step * unit) / 2);
    const line = (board.top + board.bottom) / 2 + (span + 69 - (low ? 172 : 96)) / 2;
    const arc = (from, till, height, colour, role) => tag('path', {
        'data-role': role,
        'data-from': from,
        'data-to': till,
        d: `M${num(at(from))} ${line}A${num((at(till) - at(from)) / 2)} ${height} 0 0 1 ${num(at(till))} ${line}`,
        fill: 'none',
        stroke: colour,
        'stroke-width': 9,
        'stroke-linecap': 'round',
    });
    let out = tag('line', { x1: at(0), y1: line, x2: at(max), y2: line, stroke: COLORS.axis, 'stroke-width': 6, 'stroke-linecap': 'round' });
    for (let value = 0; value <= max; value += 1) {
        const long = value % step === 0;
        const half = long ? 26 : 14;
        const last = rest > 0 && value === to;
        out += tag('line', { 'data-role': 'tick', 'data-value': value, x1: at(value), y1: line - (last ? 26 : half), x2: at(value), y2: line + (last ? (low ? 112 : 26) : half), stroke: last ? COLORS.rest : COLORS.axis, 'stroke-width': long || last ? 6 : 4 });
        if (long) {
            out += text(value, at(value), line + 96, { role: 'axis-label' });
        }
    }
    for (let from = 0; from < reached; from += step) {
        out += arc(from, from + step, span, COLORS.main, 'arc')
            + text(`+${step}`, at(from + step / 2), line - span - 26, { role: 'arc-label', fill: COLORS.main, weight: 700 });
    }
    if (rest > 0) {
        const small = Math.min(60, span / 2);
        out += arc(reached, to, small, COLORS.rest, 'rest-arc')
            + text(`+${rest}`, at(reached + rest / 2), line - small - 26, { role: 'rest-label', fill: COLORS.rest, weight: 700 })
            + text(to, at(to), line + (low ? 172 : 96), { role: 'to-label', fill: COLORS.rest, weight: 700 });
    }
    return out;
}

function column(role, x, y, width, floor, map) {
    const round = Math.min(10, floor - y);
    const d = `M${num(x)} ${num(floor)}V${num(y + round)}A${num(round)} ${num(round)} 0 0 1 ${num(x + round)} ${num(y)}H${num(x + width - round)}A${num(round)} ${num(round)} 0 0 1 ${num(x + width)} ${num(y + round)}V${num(floor)}Z`;
    return tag('path', { 'data-role': role, ...map, d });
}

function bars({ unit, step, max, bars: list, guide, compare }, board) {
    assert(whole(step, 1) && whole(max, step) && max % step === 0, 'bars: max must be a multiple of step');
    assert(Array.isArray(list) && list.length > 0 && list.every(({ value }) => value >= 0 && value <= max), 'bars: every value must lie between 0 and max');
    assert(list.every(({ icon }) => icon === undefined || Object.hasOwn(ICONS, icon)), 'bars: unknown icon');
    const find = (name) => {
        const index = list.findIndex((bar) => bar.name === name);
        assert(index >= 0, `bars: no bar named ${name}`);
        return index;
    };
    const left = board.left + 150;
    const right = board.right - 24;
    const bottom = board.bottom - 88;
    const highest = board.top + 88;
    const top = highest + Math.min(20, Math.max(0, bottom - highest - (max / step) * 72));
    assert((bottom - top) / (max / step) >= 62, 'bars: the axis numbers are too close');
    const slot = (right - left) / list.length;
    const width = Math.min(190, slot * 0.62);
    const y = (value) => bottom - (value / max) * (bottom - top);
    const x = (index) => left + slot * index + (slot - width) / 2;
    const guided = guide === undefined ? null : find(guide);
    let out = `<defs><linearGradient id="bar" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="${COLORS.mainLight}"/><stop offset="1" stop-color="${COLORS.main}"/></linearGradient></defs>`
        + text(unit, board.left + 24, board.top + 48, { role: 'unit', anchor: 'start' });
    for (let value = 0; value <= max; value += step) {
        const marked = guided !== null && list[guided].value === value;
        out += tag('line', { 'data-role': 'grid', 'data-value': value, x1: left, y1: y(value), x2: right, y2: y(value), stroke: COLORS.grid, 'stroke-width': 3 })
            + text(value, left - 24, y(value) + 21, { role: 'axis-label', anchor: 'end', ...(marked ? { fill: COLORS.rest, weight: 700 } : {}) });
    }
    list.forEach(({ name, value, icon }, i) => {
        const centre = x(i) + width / 2;
        out += column('bar', x(i), y(value), width, bottom, { 'data-name': escape(name), fill: 'url(#bar)' });
        if (icon === undefined) {
            out += text(name, centre, bottom + 66, { role: 'name' });
            return;
        }
        const iconWidth = 70 * ICONS[icon];
        const from = centre - (iconWidth + 12 + widthOf(name)) / 2;
        out += picture(icon, { 'data-role': 'icon', 'data-name': escape(name), x: from, y: bottom + 10, width: iconWidth, height: 70 })
            + text(name, from + iconWidth + 12, bottom + 66, { role: 'name', anchor: 'start' });
    });
    out += tag('path', { 'data-role': 'axis', d: `M${left} ${top - 16}V${bottom}H${right}`, fill: 'none', stroke: COLORS.axis, 'stroke-width': 5 });
    const dashed = (role, x1, x2, level) => tag('line', { 'data-role': role, x1, y1: level, x2, y2: level, stroke: COLORS.rest, 'stroke-width': 8, 'stroke-dasharray': '22 14' });
    if (guided !== null) {
        out += dashed('guide', left, x(guided), y(list[guided].value));
    }
    if (compare !== undefined) {
        const [small, big] = compare.map(find);
        const from = list[small].value;
        const till = list[big].value;
        assert(from < till, 'bars: compare needs the lower bar first');
        out += column('difference', x(big), y(till), width, y(from), { fill: COLORS.rest });
        for (let value = from; value < till; value += step) {
            out += tag('line', { 'data-role': 'division', 'data-value': value, x1: x(big), y1: y(value), x2: x(big) + width, y2: y(value), stroke: COLORS.cream, 'stroke-width': 6 });
        }
        out += dashed('across', small < big ? x(small) + width : x(small), small < big ? x(big) : x(big) + width, y(from));
    }
    return out;
}

const COVER = { size: 60, label: 32 };

function cover({ text: line, chart }, board) {
    assert((line === undefined) !== (chart === undefined), 'cover: needs a line of text or a chart');
    const [width, height] = [board.right - board.left, board.bottom - board.top];
    const card = tag('rect', { 'data-role': 'card', x: board.left, y: board.top, width, height, rx: 24, fill: COLORS.cream, stroke: COLORS.main, 'stroke-width': 5 });
    if (line !== undefined) {
        assert(widthOf(line) * (COVER.size / SIZE) <= width - 32, 'cover: the text is too long');
        return card + text(line, board.left + width / 2, board.top + height / 2 + COVER.size * 0.36, { role: 'line', weight: 700, size: COVER.size });
    }
    const { step, max, values } = chart;
    assert(whole(step, 1) && whole(max, step) && max % step === 0, 'cover: max must be a multiple of step');
    assert(Array.isArray(values) && values.length > 0 && values.length < 6 && values.every((value) => whole(value, 0) && value <= max), 'cover: every value must lie between 0 and max');
    const [left, right, top, bottom] = [board.left + 62, board.right - 22, board.top + 34, board.bottom - 30];
    const y = (value) => bottom - (value / max) * (bottom - top);
    const slot = (right - left) / values.length;
    const lines = Array.from({ length: max / step + 1 }, (_, place) => place * step)
        .map((value) => tag('line', { 'data-role': 'grid', 'data-value': value, x1: left, y1: y(value), x2: right, y2: y(value), stroke: COLORS.grid, 'stroke-width': 2 })).join('');
    const labels = [0, max].map((value) => text(value, left - 12, y(value) + COVER.label * 0.36, { role: 'axis-label', anchor: 'end', size: COVER.label })).join('');
    const columns = values.map((value, place) => column('bar', left + slot * place + slot * 0.16, y(value), slot * 0.68, bottom, { 'data-value': value, fill: COLORS.main })).join('');
    return card + lines + labels + columns + tag('path', { 'data-role': 'axis', d: `M${left} ${top - 8}V${bottom}H${right}`, fill: 'none', stroke: COLORS.axis, 'stroke-width': 4 });
}

const SCENES = { groups, jumps, bars, strip: () => '', cover };

export function svg(scene) {
    assert(Object.hasOwn(SCENES, scene?.type), `unknown scene type ${scene?.type}`);
    assert(Object.hasOwn(AREAS[scene.type], scene.art), `${scene.type}: unknown art ${scene.art}`);
    const [width, height] = [WIDTHS[scene.type], heightOf(scene)];
    const board = AREAS[scene.type][scene.art];
    let top = 0;
    if (scene.type === 'strip') {
        top = scene.top ?? board.top;
        assert(whole(height, HEIGHTS.strip), 'strip: height is too small');
        assert(whole(top, 0) && top <= STRIP_SOURCE - height, 'strip: top leaves the art');
    }
    const ground = picture(scene.art, { 'data-role': 'art', x: 0, y: 0 - top, width, height: scene.type === 'strip' ? STRIP_SOURCE : height });
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${width} ${height}" width="${width}" height="${height}">${ground}${SCENES[scene.type](scene, board)}</svg>`;
}

export function collect(documents) {
    const found = new Map();
    const walk = (value) => {
        if (value === null || typeof value !== 'object') {
            return;
        }
        if (value.file !== undefined && value.scene !== undefined) {
            assert(/^[a-z0-9-]+\.webp$/.test(value.file), `unusable picture name ${value.file}`);
            const before = found.get(value.file);
            assert(before === undefined || JSON.stringify(before) === JSON.stringify(value.scene), `${value.file} has two different scenes`);
            found.set(value.file, value.scene);
        }
        Object.values(value).forEach(walk);
    };
    documents.forEach(walk);
    return [...found.keys()].sort().map((file) => ({ file, scene: found.get(file) }));
}

const sha = (contents) => createHash('sha256').update(contents).digest('hex');

async function main() {
    const check = process.argv.includes('--check');
    const draw = process.argv.includes('--draw');
    const fonts = Object.fromEntries(Object.entries(FONTS).map(([weight, name]) => [weight, readFileSync(path.join(fontsDir, name))]));
    const fontHash = sha(Buffer.concat(Object.values(fonts)));
    const documents = readdirSync(topicsDir).filter((name) => name.endsWith('.json')).sort()
        .map((name) => JSON.parse(readFileSync(path.join(topicsDir, name), 'utf8')));
    const art = new Map();
    const bytesOf = (name) => {
        if (!art.has(name)) {
            art.set(name, readFileSync(path.join(artDir, `${name}.webp`)));
        }
        return art.get(name);
    };
    const pictures = collect(documents).map(({ file, scene }) => {
        const markup = svg(scene);
        const used = [...new Set([...markup.matchAll(/href="art:([a-z-]+)"/g)].map(([, name]) => name))].sort();
        return {
            name: file,
            target: path.join(imagesDir, file),
            width: WIDTHS[scene.type],
            height: heightOf(scene),
            most: MOST_BYTES[scene.type],
            markup,
            scene: sha(fontHash + markup + used.map((name) => sha(bytesOf(name))).join('')),
        };
    });
    const manifest = existsSync(manifestFile) ? JSON.parse(readFileSync(manifestFile, 'utf8')) : {};
    const state = ({ name, target, width, height, scene }) => {
        if (!manifest[name] || !existsSync(target)) {
            return 'missing';
        }
        const entry = manifest[name];
        return entry.scene === scene && entry.width === width && entry.height === height && entry.file === sha(readFileSync(target)) ? null : 'outdated';
    };

    if (draw) {
        const due = pictures.filter((picture) => state(picture) !== null);
        if (due.length > 0) {
            const { chromium } = createRequire(path.join(process.env.PLAYWRIGHT_ROOT ?? root, 'package.json'))('playwright');
            const faces = Object.entries(fonts).map(([weight, bytes]) => `@font-face{font-family:Onest;font-weight:${weight};src:url(data:font/woff2;base64,${bytes.toString('base64')})}`).join('');
            const browser = await chromium.launch();
            const context = await browser.newContext({ viewport: { width: WIDTH, height: Math.max(...Object.values(HEIGHTS)) } });
            const page = await context.newPage();
            const cdp = await context.newCDPSession(page);
            await page.setContent(`<style>${faces}body{margin:0}svg{display:block}svg text{font-family:Onest}</style><div id="s"></div>`);
            await page.evaluate((weights) => Promise.all(weights.map((weight) => document.fonts.load(`${weight} 60px Onest`))), Object.keys(FONTS));
            mkdirSync(imagesDir, { recursive: true });
            for (const picture of due) {
                const markup = picture.markup.replace(/href="art:([a-z-]+)"/g, (_, name) => `href="data:image/webp;base64,${bytesOf(name).toString('base64')}"`);
                const spilling = await page.evaluate(async (html) => {
                    document.getElementById('s').innerHTML = html;
                    await Promise.all([...document.querySelectorAll('svg image')].map((node) => {
                        const image = new Image();
                        image.src = node.getAttribute('href');
                        return image.decode();
                    }));
                    await new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done)));
                    return [...document.querySelectorAll('[data-role="pill"]')]
                        .filter((pill) => pill.nextElementSibling.getComputedTextLength() > Number(pill.getAttribute('width')) - 24)
                        .map((pill) => pill.nextElementSibling.textContent);
                }, markup);
                assert(spilling.length === 0, `${picture.name}: labels spill out of their pill: ${spilling.join(', ')}`);
                let contents;
                for (const quality of QUALITIES) {
                    const { data } = await cdp.send('Page.captureScreenshot', { format: 'webp', quality, clip: { x: 0, y: 0, width: picture.width, height: picture.height, scale: 1 } });
                    contents = Buffer.from(data, 'base64');
                    if (contents.length <= picture.most) {
                        break;
                    }
                }
                assert(contents.length <= picture.most, `${picture.name} is ${contents.length} bytes`);
                writeFileSync(picture.target, contents);
                manifest[picture.name] = { width: picture.width, height: picture.height, scene: picture.scene, file: sha(contents) };
            }
            await browser.close();
        }
        const kept = pictures.filter(({ name }) => manifest[name]).map(({ name }) => [name, manifest[name]]);
        writeFileSync(manifestFile, `${JSON.stringify(Object.fromEntries(kept), null, 2)}\n`);
        console.log(`${due.length} pictures drawn`);
        if (!check) {
            return;
        }
    }

    const named = new Set(pictures.map(({ name }) => name));
    const current = existsSync(manifestFile) ? Object.keys(JSON.parse(readFileSync(manifestFile, 'utf8'))) : [];
    const stored = existsSync(imagesDir) ? readdirSync(imagesDir) : [];
    const wrong = [
        ...pictures.map((picture) => [state(picture), picture.name]).filter(([problem]) => problem !== null),
        ...[...new Set([...current, ...stored])].filter((name) => !named.has(name)).sort().map((name) => ['left over', name]),
    ];
    wrong.forEach(([problem, name]) => console.log(`${problem}: ${path.relative(root, path.join(imagesDir, name))}`));
    if (wrong.length === 0) {
        console.log(`${pictures.length} pictures are current`);
    } else if (check) {
        process.exitCode = 1;
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(path.resolve(process.argv[1])).href) {
    await main();
}
