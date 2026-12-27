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
const fontsDir = path.join(root, 'public/fonts/app-onest');
const FONTS = { 600: 'Onest-SemiBold.woff2', 700: 'Onest-Bold.woff2' };
const MOST_BYTES = 40000;

export const WIDTH = 1200;
export const HEIGHTS = { groups: 480, jumps: 460, bars: 760 };
export const SIZE = 60;
export const COLORS = {
    ground: '#F6F8FF',
    main: '#2340E6',
    mainTint: '#DDE4FF',
    rest: '#C2540A',
    restTint: '#FFE6D1',
    text: '#14183A',
    axis: '#667085',
    grid: '#CBD3E6',
};

const num = (value) => Number(value.toFixed(2));
const escape = (value) => String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const attributes = (map) => Object.entries(map).filter(([, value]) => value !== undefined).map(([key, value]) => ` ${key}="${typeof value === 'number' ? num(value) : value}"`).join('');
const tag = (name, map) => `<${name}${attributes(map)}/>`;
const text = (value, x, y, { role, fill = COLORS.text, weight = 600, anchor = 'middle' } = {}) => `<text${attributes({ 'data-role': role, x, y, 'text-anchor': anchor, 'font-size': SIZE, 'font-weight': weight, fill })}>${escape(value)}</text>`;
const widthOf = (value) => [...String(value)].reduce((sum, char) => sum + (/\s/.test(char) ? 0.27 : /[0-9+]/.test(char) ? 0.63 : 0.48), 0) * SIZE;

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

function cluster(size, cx, cy, diameter, map) {
    const places = pattern(size);
    const pitch = diameter * (size === 5 ? 1.05 : 1.3);
    const across = Math.max(...places.map(([x]) => x));
    const down = Math.max(...places.map(([, y]) => y));
    const ring = map['data-shape'] === 'ring';
    return places.map(([x, y]) => tag('circle', {
        ...map,
        cx: cx + (x - across / 2) * pitch,
        cy: cy + (y - down / 2) * pitch,
        r: ring ? diameter / 2 - 5 : diameter / 2,
    })).join('');
}

function extent(size) {
    const places = pattern(size);
    const factor = size === 5 ? 1.05 : 1.3;
    return [Math.max(...places.map(([x]) => x)) * factor + 1, Math.max(...places.map(([, y]) => y)) * factor + 1];
}

function groups({ total, size, made, hint = false }) {
    assert(whole(total, 1) && whole(size, 1) && whole(made, 1) && made * size <= total, 'groups: made · size must be at most total');
    const rest = total - made * size;
    assert(!hint || rest >= size, 'groups: a hint needs a rest of at least one more group');
    const loose = hint ? rest - size : rest;
    const boxes = made + (hint ? 1 : 0);
    const gap = 24;
    const hintGap = hint ? 40 : 0;
    const looseGap = loose > 0 ? (hint ? 88 : 48) : 0;
    const looseLabel = `${loose} ta${hint ? '' : ' ortdi'}`;
    const [looseAcross, looseDown] = loose > 0 ? extent(Math.min(loose, 2)) : [0, 0];
    const looseWidth = loose > 0 ? Math.max(Math.ceil(widthOf(looseLabel)), looseAcross * 64) : 0;
    const boxWidth = Math.min(280, (WIDTH - 80 - looseWidth - looseGap - hintGap - gap * (made - 1)) / boxes);
    const [across, down] = extent(size);
    const diameter = Math.min(72, (boxWidth - 36) / across);
    assert(diameter >= 56, 'groups: too many dots to draw them 56 px wide');
    const boxHeight = Math.max(Math.min(340, boxWidth * 1.2), diameter * down + 48);
    const top = (HEIGHTS.groups - boxHeight - 74) / 2;
    const middle = top + boxHeight / 2;
    const under = top + boxHeight + 74;
    let x = (WIDTH - (boxes * boxWidth + gap * (made - 1) + hintGap + looseGap + looseWidth)) / 2;
    let out = '';
    for (let i = 0; i < made; i += 1) {
        out += tag('rect', { 'data-role': 'box', x, y: top, width: boxWidth, height: boxHeight, rx: 28, fill: COLORS.mainTint, stroke: COLORS.main, 'stroke-width': 6 })
            + cluster(size, x + boxWidth / 2, middle, diameter, { 'data-role': 'dot', 'data-group': i, fill: COLORS.main })
            + text(`${size} ta`, x + boxWidth / 2, under, { role: 'count' });
        x += boxWidth + (i < made - 1 ? gap : 0);
    }
    if (hint) {
        x += hintGap;
        out += tag('rect', { 'data-role': 'hint-box', x, y: top, width: boxWidth, height: boxHeight, rx: 28, fill: 'none', stroke: COLORS.main, 'stroke-width': 6, 'stroke-dasharray': '22 14' })
            + cluster(size, x + boxWidth / 2, middle, diameter, { 'data-role': 'dot', 'data-group': 'hint', 'data-shape': 'ring', fill: 'none', stroke: COLORS.main, 'stroke-width': 10 })
            + text(`yana ${size} ta`, x + boxWidth / 2, under, { role: 'more', fill: COLORS.main, weight: 700 });
        x += boxWidth;
    }
    if (loose > 0) {
        x += looseGap;
        const perLine = 2;
        const pitch = diameter * 1.3;
        const lines = Math.ceil(loose / perLine);
        assert(lines * pitch * (looseDown || 1) <= boxHeight, 'groups: the rest does not fit');
        for (let i = 0; i < loose; i += 1) {
            const inLine = Math.floor(i / perLine) === lines - 1 ? loose - (lines - 1) * perLine : perLine;
            out += tag('circle', {
                'data-role': 'dot',
                'data-group': 'rest',
                cx: x + looseWidth / 2 + ((i % perLine) - (inLine - 1) / 2) * pitch,
                cy: middle + (Math.floor(i / perLine) - (lines - 1) / 2) * pitch,
                r: diameter / 2,
                fill: COLORS.rest,
            });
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
        const last = rest > 0 && value === to;
        out += tag('line', { 'data-role': 'tick', 'data-value': value, x1: at(value), y1: line - (last ? 26 : half), x2: at(value), y2: line + (last ? (low ? 112 : 26) : half), stroke: last ? COLORS.rest : COLORS.axis, 'stroke-width': long || last ? 6 : 4 });
        if (long) {
            out += text(value, at(value), line + 96, { role: 'axis-label' });
        }
    }
    const span = Math.min(120, (step * unit) / 2);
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

function bars({ unit, step, max, bars: list, guide, compare }) {
    assert(whole(step, 1) && whole(max, step) && max % step === 0, 'bars: max must be a multiple of step');
    assert(Array.isArray(list) && list.length > 0 && list.every(({ value }) => value >= 0 && value <= max), 'bars: every value must lie between 0 and max');
    const find = (name) => {
        const index = list.findIndex((bar) => bar.name === name);
        assert(index >= 0, `bars: no bar named ${name}`);
        return index;
    };
    const left = 150;
    const right = WIDTH - 40;
    const top = 164;
    const bottom = 630;
    const slot = (right - left) / list.length;
    const width = Math.min(190, slot * 0.62);
    const y = (value) => bottom - (value / max) * (bottom - top);
    const x = (index) => left + slot * index + (slot - width) / 2;
    const guided = guide === undefined ? null : find(guide);
    let out = text(unit, 40, 90, { role: 'unit', anchor: 'start' });
    for (let value = 0; value <= max; value += step) {
        const marked = guided !== null && list[guided].value === value;
        out += tag('line', { 'data-role': 'grid', 'data-value': value, x1: left, y1: y(value), x2: right, y2: y(value), stroke: COLORS.grid, 'stroke-width': 3 })
            + text(value, left - 24, y(value) + 21, { role: 'axis-label', anchor: 'end', ...(marked ? { fill: COLORS.rest, weight: 700 } : {}) });
    }
    list.forEach(({ name, value }, i) => {
        out += tag('rect', { 'data-role': 'bar', 'data-name': escape(name), x: x(i), y: y(value), width, height: bottom - y(value), fill: COLORS.main })
            + text(name, x(i) + width / 2, bottom + 82, { role: 'name' });
    });
    out += tag('path', { 'data-role': 'axis', d: `M${left} ${top - 24}V${bottom}H${right}`, fill: 'none', stroke: COLORS.axis, 'stroke-width': 5 });
    const dashed = (role, x1, x2, level) => tag('line', { 'data-role': role, x1, y1: level, x2, y2: level, stroke: COLORS.rest, 'stroke-width': 8, 'stroke-dasharray': '22 14' });
    if (guided !== null) {
        out += dashed('guide', left, x(guided), y(list[guided].value));
    }
    if (compare !== undefined) {
        const [small, big] = compare.map(find);
        const from = list[small].value;
        const till = list[big].value;
        assert(from < till, 'bars: compare needs the lower bar first');
        out += tag('rect', { 'data-role': 'difference', x: x(big), y: y(till), width, height: y(from) - y(till), fill: COLORS.rest });
        for (let value = (Math.floor(from / step) + 1) * step; value < till; value += step) {
            out += tag('line', { 'data-role': 'division', 'data-value': value, x1: x(big), y1: y(value), x2: x(big) + width, y2: y(value), stroke: COLORS.ground, 'stroke-width': 6 });
        }
        out += dashed('across', small < big ? x(small) + width : x(small), small < big ? x(big) : x(big) + width, y(from));
    }
    return out;
}

const SCENES = { groups, jumps, bars };

export function svg(scene) {
    assert(Object.hasOwn(SCENES, scene?.type), `unknown scene type ${scene?.type}`);
    const height = HEIGHTS[scene.type];
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${WIDTH} ${height}" width="${WIDTH}" height="${height}"><rect width="${WIDTH}" height="${height}" fill="${COLORS.ground}"/>${SCENES[scene.type](scene)}</svg>`;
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
    const pictures = collect(documents).map(({ file, scene }) => {
        const markup = svg(scene);
        return { name: file, target: path.join(imagesDir, file), height: HEIGHTS[scene.type], markup, scene: sha(fontHash + markup) };
    });
    const manifest = existsSync(manifestFile) ? JSON.parse(readFileSync(manifestFile, 'utf8')) : {};
    const state = ({ name, target, height, scene }) => {
        if (!manifest[name] || !existsSync(target)) {
            return 'missing';
        }
        const entry = manifest[name];
        return entry.scene === scene && entry.width === WIDTH && entry.height === height && entry.file === sha(readFileSync(target)) ? null : 'outdated';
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
                await page.evaluate(async (html) => {
                    document.getElementById('s').innerHTML = html;
                    await new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done)));
                }, picture.markup);
                let contents;
                for (const quality of [82, 60, 40]) {
                    const { data } = await cdp.send('Page.captureScreenshot', { format: 'webp', quality, clip: { x: 0, y: 0, width: WIDTH, height: picture.height, scale: 1 } });
                    contents = Buffer.from(data, 'base64');
                    if (contents.length <= MOST_BYTES) {
                        break;
                    }
                }
                assert(contents.length <= MOST_BYTES, `${picture.name} is ${contents.length} bytes`);
                writeFileSync(picture.target, contents);
                manifest[picture.name] = { width: WIDTH, height: picture.height, scene: picture.scene, file: sha(contents) };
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
