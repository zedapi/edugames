import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const sets = path.resolve(here, '../database/official-sets/uz');
const target = path.resolve(here, '../public/images/home-cards');
const INK = '#101828';
const OBJECTS = { apple: [248, 300], bag: [480, 622], ball: [420, 408], banana: [420, 326], book: [279, 420], bus: [480, 224], notebook: [336, 420], pencil: [409, 420], pizza: [420, 415], scale: [480, 352] };

const questions = (name) => JSON.parse(readFileSync(path.join(sets, `math-uz-${name}.json`), 'utf8')).questions;
const rect = (x, y, w, h, fill, r = 24, more = '') => `<rect x="${x}" y="${y}" width="${w}" height="${h}" rx="${r}" fill="${fill}" ${more}/>`;
const text = (x, y, value, size, fill = INK) => `<text x="${x}" y="${y + size * 0.35}" text-anchor="middle" font-size="${size}" fill="${fill}">${value}</text>`;
const turned = (angle, x, y, inner) => `<g transform="rotate(${angle} ${x} ${y})">${inner}</g>`;
const thing = (name, x, y, height, angle = 0) => {
    const [w, h] = OBJECTS[name];
    const width = (w * height) / h;
    return turned(angle, x, y, `<image href="@${name}@" x="${x - width / 2}" y="${y - height / 2}" width="${width}" height="${height}"/>`);
};
const mark = (x, y, right) => `<circle cx="${x}" cy="${y}" r="52" fill="${right ? '#079455' : '#d92d20'}" stroke="#fff" stroke-width="8"/>`
    + `<path d="${right ? `M${x - 22} ${y + 2}l16 17 30-36` : `M${x - 18} ${y - 18}l36 36m0-36l-36 36`}" fill="none" stroke="#fff" stroke-width="12" stroke-linecap="round" stroke-linejoin="round"/>`;
const tag = (x, y, value, size, fill = '#fff', ink = INK) => {
    const w = [...value].reduce((sum, c) => sum + (/\s/.test(c) ? 0.27 : 0.61), 0) * size + 36;
    return rect(x - w / 2, y - size * 0.7, w, size * 1.4, fill, 16) + text(x, y, value, size, ink);
};

const equation = (ground, prompt, angle) => [ground,
    turned(angle, 400, 178, rect(90, 82, 620, 192, '#fff', 36, 'filter="url(#lift)"') + text(400, 178, prompt, prompt.length > 12 ? 80 : 94))
    + mark(330, 356, true) + mark(470, 356, false)];

const tiles = (ground, options) => [ground, options.map((option, i) => {
    const x = 62 + (i % 2) * 346;
    const y = 50 + Math.floor(i / 2) * 180;
    return rect(x, y, 330, 164, '#fff', 30, 'filter="url(#lift)"') + text(x + 165, y + 82, option, 62);
}).join('') + `<circle cx="400" cy="222" r="50" fill="#465fff" stroke="#fff" stroke-width="8"/>` + text(400, 222, '?', 64, '#fff')];

const board = (ground, tint, step) => [ground, ['+', '−', '×', '÷', '?'].map((sign, column) => {
    const x = 50 + column * 142;
    return rect(x, 32, 132, 80, tint, 18) + text(x + 66, 72, sign, 60, '#fff')
        + [1, 2, 3, 4].map((row) => rect(x, 48 + row * 74, 132, 66, '#fff', 16) + text(x + 66, 81 + row * 74, row * step, 38, tint)).join('');
}).join('')];

const trueFalse = [['#e6e9ff', 0, -3], ['#d5f3f0', 0, 2], ['#ffe9c9', 0, -2], ['#ffe0e6', 0, 3], ['#dff1ff', 0, -3]];
const oddOneOut = ['#ffe9c9', '#dff1ff', '#ffe0e6', '#d5f3f0', '#e6e9ff'];
const pictures = {
    ...Object.fromEntries(trueFalse.map(([ground, at, angle], i) => [`math-true-false-0${i + 1}`, equation(ground, questions(`true-false-0${i + 1}`)[at].prompt, angle)])),
    ...Object.fromEntries(oddOneOut.map((ground, i) => [`math-odd-one-out-0${i + 1}`, tiles(ground, questions(`odd-one-out-0${i + 1}`)[0].options)])),
    'math-arithmetic-board-01': board('#dff1ff', '#1570cd', 10),
    'math-arithmetic-board-02': board('#e6e9ff', '#465fff', 20),
    'math-arithmetic-board-03': board('#d5f3f0', '#0e7a70', 10),
    'math-picture-counting': ['#dff1ff', rect(40, 62, 300, 326, '#ffffffb8', 32) + rect(460, 62, 300, 326, '#ffffffb8', 32)
        + thing('apple', 124, 150, 132, -6) + thing('apple', 256, 150, 132, 6) + thing('apple', 190, 296, 132)
        + thing('apple', 544, 224, 132, -6) + thing('apple', 676, 224, 132, 6) + text(400, 224, '+', 110, '#465fff')],
    'math-picture-shop': ['#ffe0e6', thing('bag', 180, 196, 300, -4) + thing('book', 408, 190, 236, 5) + thing('ball', 632, 204, 224)
        + tag(180, 386, '120 000', 48) + tag(408, 386, '38 000', 48) + tag(632, 386, '45 000', 48)],
    'math-picture-scale': ['#e6e9ff', thing('scale', 400, 226, 408) + tag(224, 210, '? + 4', 62) + tag(576, 210, '11', 62)],
    'math-picture-bus-clock': ['#d5f3f0', rect(0, 356, 800, 94, '#8da3b5', 0) + '<path d="M0 406H800" stroke="#fff" stroke-width="8" stroke-dasharray="56 38"/>'
        + thing('bus', 262, 276, 204)
        + '<circle cx="664" cy="160" r="112" fill="#fff" stroke="#465fff" stroke-width="18"/>'
        + Array.from({ length: 12 }, (_, i) => turned(i * 30, 664, 160, `<path d="M664 68v${i % 3 ? 10 : 20}" stroke="${INK}" stroke-width="${i % 3 ? 6 : 9}" stroke-linecap="round"/>`)).join('')
        + turned(245, 664, 160, `<path d="M664 160V112" stroke="${INK}" stroke-width="16" stroke-linecap="round"/>`)
        + turned(60, 664, 160, '<path d="M664 160V88" stroke="#d92d20" stroke-width="10" stroke-linecap="round"/>') + `<circle cx="664" cy="160" r="13" fill="${INK}"/>`],
    'math-picture-pizza': ['#ffe9c9', `<clipPath id="slices"><path d="M270 225V20A205 205 0 1 1 65 225Z"/></clipPath><circle cx="270" cy="225" r="186" fill="none" stroke="#b9791f" stroke-width="6" stroke-dasharray="17 14"/><g clip-path="url(#slices)">${thing('pizza', 270, 225, 376)}</g>`
        + [0, 45, 90, 135, 180, 225, 270].map((turn) => turned(turn, 270, 225, '<path d="M270 225V38" stroke="#fff8ea" stroke-width="9" stroke-linecap="round"/>')).join('')
        + text(620, 142, '6', 150, INK) + '<path d="M548 225H692" stroke="#101828" stroke-width="14" stroke-linecap="round"/>' + text(620, 318, '8', 150, INK)],
};

const data = (file, type) => `data:${type};base64,${readFileSync(path.join(here, 'picture-sets', file)).toString('base64')}`;
const objects = Object.fromEntries(Object.keys(OBJECTS).map((name) => [name, data(`objects/${name}.webp`, 'image/webp')]));
const { chromium } = createRequire(path.join(process.env.PLAYWRIGHT_ROOT ?? path.resolve(here, '..'), 'package.json'))('playwright');
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 800, height: 450 } });
await page.setContent(`<style>@font-face{font-family:Outfit;src:url(${data('outfit.woff2', 'font/woff2')});font-weight:100 900}body{margin:0;font-family:Outfit;font-weight:700}</style><p>0</p>`);
await page.evaluate(() => document.fonts.load('700 40px Outfit'));
mkdirSync(target, { recursive: true });
let bytes = 0;

for (const [name, [ground, scene]] of Object.entries(pictures)) {
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="800" height="450" viewBox="0 0 800 450" style="display:block"><defs><filter id="lift" x="-10%" y="-20%" width="120%" height="150%"><feDropShadow dx="0" dy="8" stdDeviation="10" flood-color="#101828" flood-opacity=".14"/></filter></defs>${rect(0, 0, 800, 450, ground, 0)}${scene}</svg>`;
    const webp = await page.evaluate(async (markup) => {
        document.body.innerHTML = markup;
        await Promise.all([...document.querySelectorAll('image')].map((image) => { const copy = new Image(); copy.src = image.href.baseVal; return copy.decode(); }));
        return true;
    }, svg.replace(/@(\w+)@/g, (_, key) => objects[key])).then(() => page.screenshot({ type: 'png' }));
    const encoded = await page.evaluate(async (png) => {
        const image = new Image();
        image.src = `data:image/png;base64,${png}`;
        await image.decode();
        const canvas = Object.assign(document.createElement('canvas'), { width: 800, height: 450 });
        canvas.getContext('2d').drawImage(image, 0, 0);
        return canvas.toDataURL('image/webp', 0.86).split(',')[1];
    }, webp.toString('base64'));
    const file = Buffer.from(encoded, 'base64');
    bytes += file.length;
    writeFileSync(path.join(target, `${name}.webp`), file);
}

await browser.close();
console.log(`${Object.keys(pictures).length} pictures, ${Math.round(bytes / 1024)} KB`);
