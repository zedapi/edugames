import { createHash } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { boardScenes, GROUNDS as BOARD_GROUNDS } from './picture-sets/board-scenes.mjs';
import { BOARDS } from './picture-sets/boards.mjs';
import { SETS } from './picture-sets/questions.mjs';
import { topicScenes, GROUNDS as TOPIC_GROUNDS } from './picture-sets/topic-scenes.mjs';
import { TOPICS } from './picture-sets/topics.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '../database/official-sets');
const check = process.argv.includes('--check');
const draw = process.argv.find((arg) => /^--draw(=|$)/.test(arg));
const only = draw?.includes('=') ? draw.slice('--draw='.length).split(',') : null;
const manifestFile = path.join(here, 'picture-sets/drawn.json');

const OBJECTS = { apple: [248, 300], bag: [480, 622], ball: [420, 408], banana: [420, 326], book: [279, 420], bus: [480, 224], notebook: [336, 420], pencil: [409, 420], pizza: [420, 415], scale: [480, 352] };
const INK = '#101828';
const GROUNDS = { count: '#dff1ff', shop: '#ffe0e6', scale: '#e6e9ff', trip: '#d5f3f0', pizza: '#ffe9c9', ...BOARD_GROUNDS, ...TOPIC_GROUNDS };

function seeded(seed) {
    let state = seed >>> 0;
    return () => {
        state = (state + 0x6d2b79f5) >>> 0;
        let t = state;
        t = Math.imul(t ^ (t >>> 15), t | 1);
        t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
}

function shuffled(list, random) {
    const copy = [...list];
    for (let i = copy.length - 1; i > 0; i -= 1) {
        const j = Math.floor(random() * (i + 1));
        [copy[i], copy[j]] = [copy[j], copy[i]];
    }
    return copy;
}

function positions(random) {
    for (;;) {
        const list = shuffled(Array.from({ length: 20 }, (_, i) => i % 4), random);
        if (!list.some((p, i) => i > 1 && p === list[i - 1] && p === list[i - 2])) {
            return list;
        }
    }
}

const thing = (name, x, y, w, h, more = '') => `<image href="@${name}@" x="${x.toFixed(1)}" y="${y.toFixed(1)}" width="${w.toFixed(1)}" height="${h.toFixed(1)}" ${more}/>`;
const text = (x, y, value, size, fill = INK) => `<text x="${x}" y="${y + size * 0.35}" text-anchor="middle" font-size="${size}" fill="${fill}">${value}</text>`;
const box = (x, y, w, h, fill, r = 16, more = '') => `<rect x="${x}" y="${y}" width="${w}" height="${h}" rx="${r}" fill="${fill}" ${more}/>`;
const tag = (x, y, value, { size = 42, fill = '#fff', ink = INK, pad = 16 } = {}) => {
    const w = [...String(value)].reduce((sum, c) => sum + (/[\s]/.test(c) ? 0.27 : /[+−=×?]/.test(c) ? 0.62 : 0.61), 0) * size + pad * 2;
    return box(x - w / 2, y - size * 0.68, w, size * 1.36, fill, 12) + text(x, y, value, size, ink);
};
const kilo = (name, x) => (['apple', 'banana'].includes(name) ? tag(x, 34, '1 kg', { size: 34, fill: INK, ink: '#fff', pad: 10 }) : '');
const groups = (value) => String(value).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');
const polar = (cx, cy, r, turn) => [cx + r * Math.sin(turn * 2 * Math.PI), cy - r * Math.cos(turn * 2 * Math.PI)].map((v) => v.toFixed(2));

function spread(name, n, x, y, w, h, cols, draw = () => '', most = n) {
    const lines = Math.ceil(n / cols);
    const cw = w / cols;
    const ch = h / Math.ceil(most / cols);
    const top = y + (h - lines * ch) / 2;
    let out = '';
    for (let i = 0; i < n; i += 1) {
        const line = Math.floor(i / cols);
        const inLine = line === lines - 1 ? n - line * cols : cols;
        const cx = x + (w - inLine * cw) / 2 + (i % cols) * cw;
        const cy = top + line * ch;
        const extra = draw(i, cx, cy, cw, ch);
        out += thing(name, cx + cw * 0.05, cy + ch * 0.05, cw * 0.9, ch * 0.9, extra ? 'opacity=".38"' : '') + extra;
    }
    return out;
}

const cross = (cx, cy, w, h) => {
    const s = Math.min(w, h) * 0.36;
    const x = cx + w / 2;
    const y = cy + h / 2;
    return `<path d="M${x - s} ${y - s}L${x + s} ${y + s}M${x + s} ${y - s}L${x - s} ${y + s}" stroke="#d92d20" stroke-width="9" stroke-linecap="round"/>`;
};

function pizza(cx, cy, r, slices, kept, id) {
    let out = `<circle cx="${cx}" cy="${cy}" r="${r - 2}" fill="none" stroke="#b9791f" stroke-width="4" stroke-dasharray="11 9"/>`;
    const [w, h] = OBJECTS.pizza;
    const d = r * 2.02;
    const image = thing('pizza', cx - d / 2, cy - (d * h) / w / 2, d, (d * h) / w);
    if (kept === slices) {
        out += image;
    } else {
        const from = (slices - kept) / slices;
        const [x1, y1] = polar(cx, cy, r + 4, from);
        const [x2, y2] = polar(cx, cy, r + 4, 1);
        out += `<clipPath id="${id}"><path d="M${cx} ${cy}L${x1} ${y1}A${r + 4} ${r + 4} 0 ${kept / slices > 0.5 ? 1 : 0} 1 ${x2} ${y2}Z"/></clipPath><g clip-path="url(#${id})">${image}</g>`;
    }
    if (slices > 1) {
        for (let i = slices - kept; i <= slices; i += 1) {
            const [x, y] = polar(cx, cy, r + 1, i / slices);
            out += `<path d="M${cx} ${cy}L${x} ${y}" stroke="#fff8ea" stroke-width="6" stroke-linecap="round"/>`;
        }
    }
    return out;
}

const SCENES = {
    plus: (name, a, b) => {
        const most = Math.max(a, b);
        const cols = most <= 4 ? 2 : 3;
        return box(12, 24, 200, 252, '#ffffffb8') + box(268, 24, 200, 252, '#ffffffb8') + text(240, 150, '+', 72, '#465fff')
            + spread(name, a, 20, 34, 184, 232, cols, undefined, most) + spread(name, b, 276, 34, 184, 232, cols, undefined, most);
    },
    less: (name, all, gone) => box(12, 24, 456, 252, '#ffffffb8') + spread(name, all, 22, 36, 436, 228, 5, (i, x, y, w, h) => (i >= all - gone ? cross(x, y, w, h) : '')),
    rows: (one, a, two, b) => {
        const cell = 448 / Math.max(a, b, 7);
        const line = (name, n, y) => box(10, y, 460, 128, '#ffffffb8') + Array.from({ length: n }, (_, i) => thing(name, 16 + i * cell + 2, y + 14, cell - 4, 100)).join('');
        return line(one, a, 14) + line(two, b, 158);
    },
    grid: (name, lines, each) => Array.from({ length: lines }, (_, i) => {
        const h = 272 / lines;
        return box(20, 14 + i * h + 4, 440, h - 8, '#ffffffb8') + spread(name, each, 34, 14 + i * h + 8, 412, h - 16, each);
    }).join(''),
    ten: (name, n) => Array.from({ length: 10 }, (_, i) => {
        const x = 17 + (i % 5) * 90;
        const y = 58 + Math.floor(i / 5) * 94;
        return i < n
            ? box(x, y, 84, 88, '#fff', 12, 'stroke="#465fff" stroke-width="4"') + thing(name, x + 11, y + 11, 62, 66)
            : box(x, y, 84, 88, '#ffffff66', 12, 'stroke="#465fff" stroke-width="4" stroke-dasharray="10 8"');
    }).join(''),
    change: (name, price, paid) => thing(name, 22, 14, 190, 196) + tag(117, 254, groups(price)) + kilo(name, 56)
        + `<path d="M226 142h26m-11-11l11 11-11 11" fill="none" stroke="${INK}" stroke-width="7" stroke-linecap="round" stroke-linejoin="round" transform="rotate(180 239 142)"/>`
        + box(262, 74, 206, 136, '#12834b', 14) + box(272, 84, 186, 116, 'none', 10, 'stroke="#ffffff99" stroke-width="3"') + `<circle cx="365" cy="142" r="47" fill="#ffffff24"/>` + text(365, 142, groups(paid), paid >= 100000 ? 39 : 45, '#fff'),
    prices: (one, p1, two, p2, sign) => thing(one, 16, 14, 192, 196) + tag(112, 254, groups(p1)) + kilo(one, 56) + thing(two, 272, 14, 192, 196) + tag(368, 254, groups(p2)) + kilo(two, 424) + (sign ? text(240, 130, sign, 72, '#c01048') : `<path d="M240 40V214" stroke="#c0104866" stroke-width="5" stroke-dasharray="12 11" stroke-linecap="round"/>`),
    many: (name, n, price, kind) => spread(name, n, 20, 14, 440, 180, n)
        + (kind === 'all'
            ? `<path d="M30 200v14h420v-14" fill="none" stroke="${INK}" stroke-width="6" stroke-linecap="round" stroke-linejoin="round"/>` + tag(240, 256, groups(price))
            : tag(240, 250, `1 ta = ${groups(price)}`)),
    scale: (left, right) => thing('scale', 40, 3, 400, 293.3) + tag(110, 152, left, { size: left.length > 7 ? 38 : 44, pad: 12 }) + tag(370, 152, right, { size: 44, pad: 12 }),
    weigh: (name, n, label, extra) => {
        const [w, h] = OBJECTS[name];
        const plate = n > 1 ? 98 : 86;
        const size = Math.min(88, (h * Math.min((extra ? (n > 1 ? 56 : 62) : 150 / n), 92)) / w);
        const each = (size * w) / h;
        const total = each * n + (extra ? plate + 2 : 0);
        const from = 112 - total / 2;
        return thing('scale', 40, 3, 400, 293.3)
            + Array.from({ length: n }, (_, i) => thing(name, from + i * each, 158 - size, each - 3, size)).join('')
            + (extra ? box(from + each * n + 2, 106, plate, 52, '#475467', 10) + text(from + each * n + 2 + plate / 2, 132, extra, 31, '#fff') : '')
            + tag(368, 134, label, { size: 42, fill: '#475467', ink: '#fff', pad: 14 });
    },
    bus: (tags) => {
        const colour = (t) => (t.startsWith('−') ? '#c4320a' : t.startsWith('+') ? '#0e7a45' : INK);
        const step = 480 / tags.length;
        return '<rect y="236" width="480" height="64" fill="#8da3b5"/><path d="M0 272H480" stroke="#fff" stroke-width="6" stroke-dasharray="38 26"/>'
            + thing('bus', 76, 96, 328, 153) + tags.map((t, i) => tag(step * (i + 0.5), 48, t, { size: 50, fill: colour(t), ink: '#fff' })).join('');
    },
    buses: (n, label) => '<rect y="196" width="480" height="104" fill="#8da3b5"/><path d="M0 262H480" stroke="#fff" stroke-width="6" stroke-dasharray="38 26"/>'
        + Array.from({ length: n }, (_, i) => thing('bus', 6 + i * 158, 138, 152, 71) + tag(82 + i * 158, 84, label, { size: 50, fill: INK, ink: '#fff' })).join(''),
    clock: (h, m) => {
        const [hx, hy] = polar(240, 150, 54, (h + m / 60) / 12);
        const [mx, my] = polar(240, 150, 80, m / 60);
        const ticks = Array.from({ length: 60 }, (_, i) => {
            const [x1, y1] = polar(240, 150, 128, i / 60);
            const [x2, y2] = polar(240, 150, i % 5 === 0 ? 119 : 123, i / 60);
            return `<path d="M${x1} ${y1}L${x2} ${y2}" stroke="#667085" stroke-width="${i % 5 === 0 ? 5 : 2}"/>`;
        }).join('');
        const digits = Array.from({ length: 12 }, (_, i) => {
            const [x, y] = polar(240, 150, 100, (i + 1) / 12).map(Number);
            return text(x, y, i + 1, 32);
        }).join('');
        return `<circle cx="240" cy="150" r="146" fill="#465fff"/><circle cx="240" cy="150" r="131" fill="#fff"/>${ticks}${digits}<path d="M240 150L${mx} ${my}" stroke="#d92d20" stroke-width="8" stroke-linecap="round"/><path d="M240 150L${hx} ${hy}" stroke="${INK}" stroke-width="13" stroke-linecap="round"/><circle cx="240" cy="150" r="12" fill="${INK}"/>`;
    },
    pizza: (slices, kept) => pizza(240, 150, 140, slices, kept, 'a'),
    pizzas: (n1, a, n2, b, sign) => pizza(118, 150, 104, n1, a, 'a') + pizza(362, 150, 104, n2, b, 'b') + (sign ? text(240, 150, sign, 60, '#9a3412') : ''),
};
Object.assign(SCENES, boardScenes({ INK, OBJECTS, box, cross, groups, kilo, polar, spread, tag, text, thing }));
const TOPIC_SCENES = { ...SCENES, ...topicScenes({ INK, OBJECTS, box, cross, groups, kilo, polar, spread, tag, text, thing }) };

const image = (set, scene, w, h) => {
    const [kind, ...args] = scene;
    const ground = kind === 'clock' ? '#fff3bf' : GROUNDS[set.slug];
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 480 300" width="${w}" height="${h}"><rect width="480" height="300" fill="${ground}"/>${(TOPICS.includes(set) ? TOPIC_SCENES : SCENES)[kind](...args)}</svg>`;
};

const spaced = (value) => value.replace(/(\d) (?=\d{3})/g, '$1\u00a0');

const sets = [...SETS, ...TOPICS].map((set, index) => {
    const random = seeded(20261226 + index);
    const places = positions(random);
    const questions = shuffled(set.questions, random).map((question, i) => {
        const wrong = shuffled(question.wrong.map(String), random);
        const options = [...wrong.slice(0, places[i]), String(question.a), ...wrong.slice(places[i])];
        if (options.length !== 4 || new Set(options).size !== 4) {
            throw new Error(`${set.source}: ${question.q} has unusable options ${options.join(' | ')}`);
        }
        if (question.q.length > 100) {
            throw new Error(`${set.source}: ${question.q} is ${question.q.length} characters`);
        }
        return { scene: question.scene, name: `math-uz-${set.slug}-${String(i + 1).padStart(2, '0')}.webp`, prompt: spaced(question.q), options, correct: places[i] };
    });
    if (questions.length !== 20 || new Set(questions.map((q) => q.prompt.toLowerCase())).size !== 20) {
        throw new Error(`${set.source}: needs 20 different questions`);
    }
    const json = `${JSON.stringify({
        source: set.source,
        game_key: 'tug_of_war',
        title: set.title,
        description: set.description,
        language: 'uz',
        subject_code: 'matematika',
        grades: set.grades,
        level: set.level,
        questions: questions.map((q) => ({ prompt: q.prompt, image: `pictures/${q.name}`, options: q.options, correct_option: q.correct })),
    }, null, 2)}\n`;
    return { set, questions, json, file: path.join(root, 'uz', `${set.source}.json`) };
});

const boards = BOARDS.map((set) => {
    const categories = Object.keys(set.categories);
    const questions = categories.flatMap((category) => set.categories[category].map((question, i) => ({ ...question, category, points: (i + 1) * 100 })))
        .map(({ scene, category, points, q, a }, i) => ({ scene, name: scene && `math-uz-${set.slug}-${String(i + 1).padStart(2, '0')}.webp`, category, points, prompt: spaced(q), answer: String(a) }));
    if (categories.length !== 5 || questions.length !== 20 || questions.filter((q) => q.scene).length < 14) {
        throw new Error(`${set.source}: needs 5 categories of 4 questions, 14 of them with a picture`);
    }
    for (const key of ['prompt', 'answer']) {
        const most = key === 'prompt' ? 110 : 60;
        const long = questions.find((q) => q[key].length > most);
        if (long || new Set(questions.map((q) => q[key].toLowerCase())).size !== 20) {
            throw new Error(`${set.source}: every ${key} must be different and at most ${most} characters${long ? `: ${long[key]}` : ''}`);
        }
    }
    const json = `${JSON.stringify({
        source: set.source,
        game_key: 'jeopardy',
        title: set.title,
        description: set.description,
        language: 'uz',
        subject_code: 'matematika',
        grades: set.grades,
        level: set.level,
        cover: set.cover,
        board_rows: 4,
        point_step: 100,
        categories,
        questions: questions.map((q) => ({ category: q.category, points: q.points, prompt: q.prompt, ...(q.name ? { image: `pictures/${q.name}` } : {}), answer: q.answer })),
    }, null, 2)}\n`;
    return { set, questions, json, file: path.join(root, 'uz', `${set.source}.json`) };
});
const built = [...sets, ...boards];

const sha = (contents) => createHash('sha256').update(contents).digest('hex');
const artHashes = Object.fromEntries(Object.keys(OBJECTS).map((name) => [name, sha(readFileSync(path.join(here, 'picture-sets/objects', `${name}.webp`)))]));
const fontHash = sha(readFileSync(path.join(here, 'picture-sets/outfit.woff2')));
const pictures = built.flatMap(({ set, questions }) => questions.filter(({ scene }) => scene).map(({ name, scene }) => {
    const svg = image(set, scene, 960, 600);
    return { set, name, svg, file: path.join(root, 'pictures', name), scene: sha(fontHash + svg.replace(/@(\w+)@/g, (_, art) => artHashes[art])) };
}));
const drawn = existsSync(manifestFile) ? JSON.parse(readFileSync(manifestFile, 'utf8')) : {};
const isDrawn = ({ name, file, scene }) => drawn[name]?.scene === scene && existsSync(file) && drawn[name].file === sha(readFileSync(file));
const unknown = (only ?? []).filter((source) => !built.some(({ set }) => set.source === source));

if (unknown.length > 0) {
    throw new Error(`--draw knows no set named ${unknown.join(', ')}`);
}

if (check) {
    const stale = built.filter(({ file, json }) => {
        try {
            return readFileSync(file, 'utf8') !== json;
        } catch {
            return true;
        }
    });
    const named = new Set(pictures.map(({ name }) => name));
    const wrong = [
        ...stale.map(({ file }) => file),
        ...pictures.filter((picture) => !isDrawn(picture)).map(({ file }) => file),
        ...Object.keys(drawn).filter((name) => !named.has(name)).map((name) => path.join(root, 'pictures', name)),
    ];
    wrong.forEach((file) => console.log(`differs: ${path.relative(process.cwd(), file)}`));
    process.exit(wrong.length === 0 ? 0 : 1);
}

mkdirSync(path.join(root, 'uz'), { recursive: true });
built.forEach(({ file, json }) => writeFileSync(file, json));

const due = draw ? pictures.filter((picture) => (only === null || only.includes(picture.set.source)) && !isDrawn(picture)) : [];

if (due.length > 0) {
    const app = process.env.PLAYWRIGHT_ROOT ?? path.resolve(here, '..');
    const { chromium } = createRequire(path.join(app, 'package.json'))('playwright');
    const inline = (file, type) => `data:${type};base64,${readFileSync(path.join(here, 'picture-sets', file)).toString('base64')}`;
    const art = Object.fromEntries(Object.keys(OBJECTS).map((name) => [name, inline(`objects/${name}.webp`, 'image/webp')]));
    const font = inline('outfit.woff2', 'font/woff2');
    const browser = await chromium.launch();
    const context = await browser.newContext({ viewport: { width: 960, height: 600 } });
    await Promise.all(built.map(async ({ set }) => {
        const page = await context.newPage();
        const cdp = await context.newCDPSession(page);
        await page.setContent(`<style>@font-face{font-family:Outfit;src:url(${font});font-weight:100 900}body{margin:0;font:700 20px Outfit}svg{display:block}svg text{font-family:Outfit;font-weight:700}</style><div id="s">0</div>`);
        await page.evaluate(() => document.fonts.load('700 20px Outfit'));
        for (const picture of due.filter((one) => one.set === set)) {
            const svg = picture.svg.replace(/@(\w+)@/g, (_, name) => art[name]);
            await page.evaluate(async (html) => {
                document.getElementById('s').innerHTML = html;
                await Promise.all([...document.querySelectorAll('image')].map((node) => {
                    const probe = new Image();
                    probe.src = node.getAttribute('href');
                    return probe.decode();
                }));
                await new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done)));
            }, svg);
            let contents;
            for (const quality of set.cover || TOPICS.includes(set) ? [82, 60, 40] : [82]) {
                const { data } = await cdp.send('Page.captureScreenshot', { format: 'webp', quality, clip: { x: 0, y: 0, width: 960, height: 600, scale: 1 } });
                contents = Buffer.from(data, 'base64');
                if (contents.length <= 40000) {
                    break;
                }
            }
            writeFileSync(picture.file, contents);
            drawn[picture.name] = { scene: picture.scene, file: sha(contents) };
        }
    }));
    await browser.close();
}

if (draw) {
    console.log(`${due.length} pictures drawn`);
    const kept = pictures.map(({ name }) => name).filter((name) => drawn[name]).sort();
    writeFileSync(manifestFile, `${JSON.stringify(Object.fromEntries(kept.map((name) => [name, drawn[name]])), null, 2)}\n`);
}

console.log(built.map(({ set, questions }) => `${set.source}: ${questions.length}`).join('\n'));
