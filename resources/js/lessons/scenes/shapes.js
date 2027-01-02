import { fractionMarkup, hasFraction, runsOf } from './fraction.js';
import { lengthOf } from './support.js';

export const TONES = {
    blue: { main: '#2340e6', light: '#5b73ff', dark: '#1628a0', text: '#ffffff' },
    sun: { main: '#ffc21a', light: '#ffe08a', dark: '#cf8f00', text: '#14183a' },
    sky: { main: '#a9baff', light: '#d3dcff', dark: '#7389e6', text: '#14183a' },
    warm: { main: '#b54708', light: '#e07a3f', dark: '#7c2f04', text: '#ffffff' },
};

const INK = '#14183a';
const DIM = '#475069';
const GREY = '#98a2b3';
const MAIN = '#2340e6';
const TINT = '#e8ecff';
const COLOURS = { ink: INK, dim: DIM, main: MAIN, warm: '#b54708', white: '#ffffff', grey: '#667085' };
const DEPTH = 0.26;

const num = (value) => Number(value.toFixed(2));
const escape = (value) => String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const tag = (name, map) => `<${name}${Object.entries(map).filter(([, value]) => value !== undefined).map(([key, value]) => ` ${key}="${typeof value === 'number' ? num(value) : escape(value)}"`).join('')}/>`;
const box = (x, y, width, height, map) => tag('rect', { x, y, width, height, ...map });
const shade = (map) => ({ fill: INK, opacity: 0.13, ...map });

const HALO = ' stroke="#ffffff" stroke-width="12" stroke-linejoin="round" paint-order="stroke"';
const SPACE = 0.27;

function write(text, size, colour, { weight = 700, x = 0, y = 0, halo = false, anchor = 'middle' } = {}) {
    const edge = halo ? HALO : '';
    const line = (words, at, side) => `<text x="${num(at)}" y="${num(y + size * 0.355)}" font-size="${num(size)}" font-weight="${weight}" text-anchor="${side}" fill="${colour}"${edge}>${escape(words)}</text>`;

    if (!hasFraction(String(text))) {
        return line(text, x, anchor);
    }

    let from = anchor === 'start' ? x : x - lengthOf(text, size) / 2;

    return runsOf(text).map((run) => {
        const wide = lengthOf(typeof run === 'string' ? run : `${run.top}/${run.low}`, size);
        const middle = from + wide / 2;
        from += wide;

        if (typeof run !== 'string') {
            return fractionMarkup(run, { x: middle, y, size, colour, weight, halo: edge });
        }

        const lean = ((run.length - run.trimStart().length) - (run.length - run.trimEnd().length)) * SPACE * size / 2;

        return run.trim() === '' ? '' : line(run.trim(), middle + lean, 'middle');
    }).join('');
}

function counter({ w, tone }) {
    const r = w / 2;

    if (tone === 'seat') {
        return tag('circle', { r, fill: '#dfe5f8' }) + tag('circle', { cy: w * 0.03, r: r * 0.95, fill: '#eaeefb' });
    }

    if (tone === 'gone') {
        return tag('circle', { r: r - w * 0.04, fill: '#f2f4f7', stroke: GREY, 'stroke-width': w * 0.05, 'stroke-dasharray': `${num(w * 0.13)} ${num(w * 0.09)}` });
    }

    const { main, light, dark } = TONES[tone];

    return tag('circle', shade({ cx: w * 0.03, cy: w * 0.07, r }))
        + tag('circle', { r, fill: dark })
        + tag('circle', { cy: -w * 0.025, r: r - w * 0.025, fill: main })
        + tag('circle', { cy: -w * 0.025, r: r * 0.7, fill: 'none', stroke: light, 'stroke-width': w * 0.05 })
        + tag('path', { d: `M${num(-r * 0.76)} ${num(-r * 0.3)}A${num(r * 0.82)} ${num(r * 0.82)} 0 0 1 ${num(-r * 0.3)} ${num(-r * 0.78)}`, fill: 'none', stroke: '#ffffff', 'stroke-width': w * 0.07, 'stroke-linecap': 'round', opacity: 0.85 });
}

function solid({ u, tone, w, h }) {
    const across = Math.round(w / u);
    const down = Math.round(h / u);
    const depth = u * DEPTH;
    const left = -w / 2;
    const top = -h / 2;
    const lines = (step) => [
        ...Array.from({ length: across - 1 }, (_, i) => `M${num(left + (i + 1) * u + step)} ${num(top)}V${num(top + h)}`),
        ...Array.from({ length: down - 1 }, (_, i) => `M${num(left)} ${num(top + (i + 1) * u + step)}H${num(left + w)}`),
    ].join('');
    const edges = [
        ...Array.from({ length: across - 1 }, (_, i) => `M${num(left + (i + 1) * u)} ${num(top)}l${num(depth)} ${num(-depth)}`),
        ...Array.from({ length: down - 1 }, (_, i) => `M${num(left + w)} ${num(top + (i + 1) * u)}l${num(depth)} ${num(-depth)}`),
    ].join('');
    const roof = `M${num(left)} ${num(top)}l${num(depth)} ${num(-depth)}h${num(w)}l${num(-depth)} ${num(depth)}z`;
    const side = `M${num(left + w)} ${num(top)}l${num(depth)} ${num(-depth)}v${num(h)}l${num(-depth)} ${num(depth)}z`;

    if (tone === 'gone') {
        return box(left + 1.5, top + 1.5, w - 3, h - 3, { rx: u * 0.14, fill: across > 1 ? 'none' : '#f2f4f7', stroke: GREY, 'stroke-width': Math.max(2.5, u * 0.09), 'stroke-dasharray': `${num(u * 0.28)} ${num(u * 0.2)}` });
    }

    const { main, light, dark } = TONES[tone];
    const stroke = Math.max(1.4, u * 0.055);

    return tag('path', { d: `${roof}${side}`, fill: dark, stroke: dark, 'stroke-width': stroke, 'stroke-linejoin': 'round' })
        + tag('path', { d: roof, fill: light })
        + box(left, top, w, h, { fill: main, stroke: dark, 'stroke-width': stroke, 'stroke-linejoin': 'round' })
        + tag('path', { d: `M${num(left + u * 0.16)} ${num(top + h - u * 0.14)}V${num(top + u * 0.16)}H${num(left + w - u * 0.14)}`, fill: 'none', stroke: light, 'stroke-width': u * 0.1, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' })
        + (across * down > 1 ? tag('path', { d: lines(0) + edges, fill: 'none', stroke: dark, 'stroke-width': stroke, opacity: 0.75 })
            + tag('path', { d: lines(u * 0.09), fill: 'none', stroke: light, 'stroke-width': u * 0.07, opacity: 0.55 }) : '');
}

function tray({ w, h, cell, drop, full }) {
    const holes = Array.from({ length: 10 }, (_, i) => {
        const x = ((i % 5) - 2) * cell;
        const y = drop + (Math.floor(i / 5) - 0.5) * cell;

        return tag('circle', { cx: x, cy: y, r: cell * 0.43, fill: '#dbe2fb' }) + tag('circle', { cx: x, cy: y + cell * 0.025, r: cell * 0.41, fill: '#eef1ff' });
    }).join('');

    return box(-w / 2, -h / 2 + 8, w, h, shade({ rx: 34, opacity: 0.1 }))
        + box(-w / 2 + 3, -h / 2 + 3, w - 6, h - 6, { rx: 32, fill: '#ffffff', stroke: full ? MAIN : '#8fa0ee', 'stroke-width': 6 })
        + holes;
}

const ground = ({ w, h, tone }) => {
    const looks = {
        shelf: { fill: '#f4f6fd' },
        lane: { fill: '#f4f6fd', stroke: '#b9c5f6', 'stroke-width': 4, 'stroke-dasharray': '16 11' },
        column: { fill: '#f6f8ff', stroke: '#d5ddfb', 'stroke-width': 4 },
        ready: { fill: '#eef2ff', stroke: '#8fa0ee', 'stroke-width': 5 },
        ten: { fill: '#fff3cf', stroke: '#ffc21a', 'stroke-width': 5 },
    };

    return box(-w / 2 + 3, -h / 2 + 3, w - 6, h - 6, { rx: Math.min(26, h / 3, w / 3), ...looks[tone] });
};

const pill = ({ w, h, text, size, tone }) => {
    const looks = {
        blue: [{ fill: MAIN }, '#ffffff'],
        warm: [{ fill: '#b54708' }, '#ffffff'],
        tint: [{ fill: TINT }, MAIN],
        sun: [{ fill: '#ffc21a' }, INK],
        asked: [{ fill: '#ffffff', stroke: MAIN, 'stroke-width': 5, 'stroke-dasharray': '15 10' }, MAIN],
    };
    const [look, colour] = looks[tone];

    return box(-w / 2 + 2.5, -h / 2 + 2.5, w - 5, h - 5, { rx: h / 2 - 2.5, ...look }) + write(text, size, colour);
};

function bar({ w, h, tone, text, size = 48, cuts = 1 }) {
    const radius = Math.min(14, w / 2);

    if (tone === 'asked') {
        return box(-w / 2 + 3, -h / 2 + 3, Math.max(1, w - 6), h - 6, { rx: radius, fill: '#ffffff', stroke: MAIN, 'stroke-width': 5, 'stroke-dasharray': '15 10' })
            + (text ? write(text, size, MAIN) : '');
    }

    const { main, light, dark, text: colour } = TONES[tone];
    const cut = Array.from({ length: cuts - 1 }, (_, i) => `M${num(-w / 2 + ((i + 1) * w) / cuts)} ${num(-h / 2)}V${num(h / 2)}`).join('');

    return box(-w / 2 + 2, -h / 2 + 7, w, h, shade({ rx: radius }))
        + box(-w / 2, -h / 2, w, h, { rx: radius, fill: dark })
        + box(-w / 2, -h / 2, w, h - Math.min(9, h * 0.1), { rx: radius, fill: main })
        + (w > 36 ? box(-w / 2 + 12, -h / 2 + 8, w - 24, Math.max(5, h * 0.08), { rx: 4, fill: light }) : '')
        + (cut ? tag('path', { d: cut, stroke: '#ffffff', 'stroke-width': 5 }) : '')
        + (text ? cuts > 1 ? Array.from({ length: cuts }, (_, i) => write(text, size, colour, { x: -w / 2 + ((i + 0.5) * w) / cuts })).join('') : write(text, size, colour) : '');
}

function axis({ w, h, ticks }) {
    const marks = (strong) => ticks.filter(([, long]) => long === strong).map(([x, long]) => `M${num(x)} ${long ? -h / 2 : -h / 4}V${long ? h / 2 : h / 4}`).join('');

    return tag('path', { d: `M${num(-w / 2)} 0H${num(w / 2)}`, stroke: '#667085', 'stroke-width': 7, 'stroke-linecap': 'round' })
        + tag('path', { d: marks(false), stroke: GREY, 'stroke-width': 4, 'stroke-linecap': 'round' })
        + tag('path', { d: marks(true), stroke: '#667085', 'stroke-width': 6, 'stroke-linecap': 'round' });
}

const arc = ({ w, h, back, tone }) => tag('path', {
    class: 'sc-draw',
    pathLength: 1,
    d: `M${num(back ? w / 2 : -w / 2)} ${num(h / 2)}A${num(w / 2)} ${num(h)} 0 0 ${back ? 0 : 1} ${num(back ? -w / 2 : w / 2)} ${num(h / 2)}`,
    fill: 'none',
    stroke: TONES[tone].main,
    'stroke-width': 9,
    'stroke-linecap': 'round',
});

const petals = (count, far, map) => Array.from({ length: count }, (_, i) => {
    const angle = (i * 2 * Math.PI) / count - Math.PI / 2;

    return tag('circle', { cx: Math.cos(angle) * far, cy: Math.sin(angle) * far, ...map });
}).join('');

const THINGS = {
    apple: (w) => tag('path', { d: `M0 ${num(-w * 0.2)}C${num(-w * 0.16)} ${num(-w * 0.36)} ${num(-w * 0.47)} ${num(-w * 0.32)} ${num(-w * 0.46)} ${num(w * 0.06)}C${num(-w * 0.45)} ${num(w * 0.34)} ${num(-w * 0.24)} ${num(w * 0.56)} 0 ${num(w * 0.44)}C${num(w * 0.24)} ${num(w * 0.56)} ${num(w * 0.45)} ${num(w * 0.34)} ${num(w * 0.46)} ${num(w * 0.06)}C${num(w * 0.47)} ${num(-w * 0.32)} ${num(w * 0.16)} ${num(-w * 0.36)} 0 ${num(-w * 0.2)}z`, fill: '#e5383b', stroke: '#a4161a', 'stroke-width': w * 0.05, 'stroke-linejoin': 'round' })
        + tag('path', { d: `M${num(w * 0.4)} ${num(w * 0.08)}C${num(w * 0.38)} ${num(w * 0.32)} ${num(w * 0.2)} ${num(w * 0.46)} ${num(w * 0.02)} ${num(w * 0.4)}C${num(w * 0.2)} ${num(w * 0.36)} ${num(w * 0.32)} ${num(w * 0.24)} ${num(w * 0.4)} ${num(w * 0.08)}z`, fill: '#a4161a', opacity: 0.55 })
        + tag('path', { d: `M0 ${num(-w * 0.18)}C0 ${num(-w * 0.3)} ${num(w * 0.02)} ${num(-w * 0.38)} ${num(w * 0.08)} ${num(-w * 0.44)}`, fill: 'none', stroke: '#6f4518', 'stroke-width': w * 0.07, 'stroke-linecap': 'round' })
        + tag('path', { d: `M${num(w * 0.07)} ${num(-w * 0.28)}C${num(w * 0.12)} ${num(-w * 0.48)} ${num(w * 0.28)} ${num(-w * 0.5)} ${num(w * 0.4)} ${num(-w * 0.44)}C${num(w * 0.34)} ${num(-w * 0.28)} ${num(w * 0.2)} ${num(-w * 0.24)} ${num(w * 0.07)} ${num(-w * 0.28)}z`, fill: '#2f9e44' })
        + tag('path', { d: `M${num(-w * 0.34)} ${num(w * 0.04)}C${num(-w * 0.34)} ${num(-w * 0.1)} ${num(-w * 0.28)} ${num(-w * 0.16)} ${num(-w * 0.2)} ${num(-w * 0.18)}`, fill: 'none', stroke: '#ffffff', 'stroke-width': w * 0.07, 'stroke-linecap': 'round', opacity: 0.85 }),
    flower: (w) => petals(6, w * 0.29, { r: w * 0.2, fill: '#c2185b' })
        + petals(6, w * 0.28, { r: w * 0.165, fill: '#f06292' })
        + petals(6, w * 0.34, { r: w * 0.06, fill: '#f8bbd0' })
        + tag('circle', { r: w * 0.17, fill: TONES.sun.dark })
        + tag('circle', { cy: -w * 0.015, r: w * 0.145, fill: TONES.sun.main })
        + tag('circle', { cx: -w * 0.045, cy: -w * 0.06, r: w * 0.045, fill: '#ffffff', opacity: 0.85 }),
    walnut: (w) => tag('ellipse', { rx: w * 0.45, ry: w * 0.41, fill: '#8a5a2b' })
        + tag('ellipse', { cy: -w * 0.02, rx: w * 0.415, ry: w * 0.365, fill: '#c68642' })
        + tag('path', { d: `M${num(-w * 0.41)} ${num(w * 0.02)}C${num(-w * 0.2)} ${num(w * 0.1)} ${num(w * 0.2)} ${num(w * 0.1)} ${num(w * 0.41)} ${num(w * 0.02)}`, fill: 'none', stroke: '#8a5a2b', 'stroke-width': w * 0.05 })
        + tag('path', { d: `M${num(-w * 0.1)} ${num(-w * 0.3)}C${num(-w * 0.02)} ${num(-w * 0.2)} ${num(-w * 0.14)} ${num(-w * 0.12)} ${num(-w * 0.04)} ${num(-w * 0.02)}M${num(w * 0.14)} ${num(-w * 0.28)}C${num(w * 0.24)} ${num(-w * 0.18)} ${num(w * 0.1)} ${num(-w * 0.1)} ${num(w * 0.22)} ${num(-w * 0.03)}M${num(-w * 0.16)} ${num(w * 0.16)}C${num(-w * 0.1)} ${num(w * 0.22)} ${num(-w * 0.16)} ${num(w * 0.24)} ${num(-w * 0.08)} ${num(w * 0.28)}M${num(w * 0.1)} ${num(w * 0.15)}C${num(w * 0.16)} ${num(w * 0.2)} ${num(w * 0.08)} ${num(w * 0.24)} ${num(w * 0.14)} ${num(w * 0.27)}`, fill: 'none', stroke: '#8a5a2b', 'stroke-width': w * 0.04, 'stroke-linecap': 'round', opacity: 0.8 })
        + tag('path', { d: `M${num(-w * 0.33)} ${num(-w * 0.08)}C${num(-w * 0.31)} ${num(-w * 0.17)} ${num(-w * 0.26)} ${num(-w * 0.23)} ${num(-w * 0.2)} ${num(-w * 0.26)}`, fill: 'none', stroke: '#ffe8cc', 'stroke-width': w * 0.065, 'stroke-linecap': 'round' }),
    candy: (w) => [-1, 1].map((side) => tag('path', { d: `M${num(side * w * 0.2)} 0L${num(side * w * 0.48)} ${num(-w * 0.2)}L${num(side * w * 0.42)} 0L${num(side * w * 0.48)} ${num(w * 0.2)}z`, fill: '#0ca678', stroke: '#087f5b', 'stroke-width': w * 0.04, 'stroke-linejoin': 'round' })).join('')
        + tag('circle', { r: w * 0.29, fill: '#087f5b' })
        + tag('circle', { cy: -w * 0.015, r: w * 0.26, fill: '#20c997' })
        + tag('path', { d: `M${num(-w * 0.09)} ${num(-w * 0.25)}C${num(w * 0.03)} ${num(-w * 0.09)} ${num(w * 0.03)} ${num(w * 0.07)} ${num(-w * 0.09)} ${num(w * 0.22)}M${num(w * 0.09)} ${num(-w * 0.25)}C${num(w * 0.21)} ${num(-w * 0.09)} ${num(w * 0.21)} ${num(w * 0.07)} ${num(w * 0.09)} ${num(w * 0.22)}`, fill: 'none', stroke: '#e6fcf5', 'stroke-width': w * 0.06 })
        + tag('path', { d: `M${num(-w * 0.19)} ${num(-w * 0.03)}C${num(-w * 0.18)} ${num(-w * 0.1)} ${num(-w * 0.16)} ${num(-w * 0.13)} ${num(-w * 0.12)} ${num(-w * 0.16)}`, fill: 'none', stroke: '#ffffff', 'stroke-width': w * 0.06, 'stroke-linecap': 'round' }),
};

const thing = ({ w, item }) => (item === 'flower' ? '' : tag('ellipse', shade({ cx: w * 0.03, cy: w * 0.42, rx: w * 0.36, ry: w * 0.1 }))) + THINGS[item](w);

const plate = ({ w }) => tag('circle', shade({ cx: w * 0.015, cy: w * 0.03, r: w * 0.48, opacity: 0.16 }))
    + tag('circle', { r: w * 0.48, fill: '#7389e6' })
    + tag('circle', { cy: -w * 0.012, r: w * 0.468, fill: '#ffffff' })
    + tag('circle', { cy: -w * 0.012, r: w * 0.44, fill: 'none', stroke: '#a9baff', 'stroke-width': w * 0.018 })
    + tag('circle', { r: w * 0.395, fill: '#e3e9fb' })
    + tag('circle', { cy: w * 0.01, r: w * 0.385, fill: '#f4f6fd' });

function vase({ w }) {
    const leaf = (side) => {
        const at = (x, y) => `${num(side * x * w)} ${num(y * w)}`;

        return tag('path', { d: `M${at(0.14, 0.2)}C${at(0.2, 0.02)} ${at(0.3, -0.16)} ${at(0.42, -0.26)}C${at(0.46, -0.06)} ${at(0.36, 0.1)} ${at(0.14, 0.2)}z`, fill: '#69b578', stroke: '#2f9e44', 'stroke-width': w * 0.01 })
            + tag('path', { d: `M${at(0.16, 0.18)}C${at(0.26, 0.06)} ${at(0.32, -0.04)} ${at(0.39, -0.17)}`, fill: 'none', stroke: '#2f9e44', 'stroke-width': w * 0.01 });
    };
    const pot = (inset) => `M${num(-w * 0.3 + inset)} ${num(w * 0.14 + inset)}H${num(w * 0.3 - inset)}L${num(w * 0.22 - inset)} ${num(w * 0.46 - inset)}Q${num(w * 0.21 - inset)} ${num(w * 0.48 - inset)} ${num(w * 0.18 - inset)} ${num(w * 0.48 - inset)}H${num(-w * 0.18 + inset)}Q${num(-w * 0.21 + inset)} ${num(w * 0.48 - inset)} ${num(-w * 0.22 + inset)} ${num(w * 0.46 - inset)}z`;

    return tag('ellipse', shade({ cx: w * 0.02, cy: w * 0.475, rx: w * 0.24, ry: w * 0.03 }))
        + leaf(-1) + leaf(1)
        + tag('path', { d: pot(0), fill: '#7389e6' })
        + tag('path', { d: pot(w * 0.014), fill: '#a9baff' })
        + tag('path', { d: `M${num(-w * 0.22)} ${num(w * 0.24)}L${num(-w * 0.175)} ${num(w * 0.42)}`, stroke: '#ffffff', 'stroke-width': w * 0.025, 'stroke-linecap': 'round', opacity: 0.8 })
        + box(-w * 0.33, w * 0.11, w * 0.66, w * 0.08, { rx: w * 0.03, fill: '#7389e6' })
        + box(-w * 0.32, w * 0.115, w * 0.64, w * 0.055, { rx: w * 0.025, fill: '#d3dcff' });
}

function ruler({ w, h, unit, max, size, zero: edge }) {
    const zero = edge - w / 2;
    const top = -h / 2;
    const fine = unit >= 70;
    const marks = (long, which) => Array.from({ length: max * 10 + 1 }, (_, i) => i).filter(which).map((i) => `M${num(zero + (i * unit) / 10)} ${num(top + 5)}v${num(long)}`).join('');

    return box(-w / 2, top + 9, w, h - 9, shade({ rx: 14 }))
        + box(-w / 2, top, w, h - 4, { rx: 14, fill: TONES.sun.dark })
        + box(-w / 2, top, w, h - 13, { rx: 12, fill: '#ffd766' })
        + box(-w / 2 + 2, top + 2, w - 4, h * 0.2, { rx: 10, fill: '#ffedb8' })
        + (fine ? tag('path', { d: marks(h * 0.15, (i) => i % 5 !== 0), stroke: '#7a5200', 'stroke-width': 2.5 }) : '')
        + tag('path', { d: marks(h * 0.23, (i) => i % 10 === 5), stroke: '#7a5200', 'stroke-width': 3.5 })
        + tag('path', { d: marks(h * 0.34, (i) => i % 10 === 0), stroke: INK, 'stroke-width': 6, 'stroke-linecap': 'round' })
        + Array.from({ length: max + 1 }, (_, i) => write(i, size, INK, { x: zero + i * unit, y: top + h * 0.34 + size * 0.72 })).join('');
}

function pencil({ w, h }) {
    const tip = Math.min(h * 1.15, w * 0.36);
    const cap = Math.min(h * 0.42, w * 0.13);
    const [left, right] = [-w / 2, w / 2];
    const neck = right - tip;
    const band = left + cap;

    return tag('path', shade({ d: `M${num(left + 8)} ${num(-h / 2 + 9)}H${num(neck)}L${num(right)} 9L${num(neck)} ${num(h / 2 + 7)}H${num(left + 8)}z` }))
        + tag('path', { d: `M${num(neck)} ${num(-h / 2)}L${num(right)} 0L${num(neck)} ${num(h / 2)}z`, fill: '#f3cf9f' })
        + tag('path', { d: `M${num(neck)} ${num(h / 6)}L${num(right)} 0L${num(neck)} ${num(h / 2)}z`, fill: '#dba66a' })
        + tag('path', { d: `M${num(right - tip * 0.32)} ${num(-h * 0.16)}L${num(right)} 0L${num(right - tip * 0.32)} ${num(h * 0.16)}z`, fill: INK })
        + box(band, -h / 2, neck - band, h, { fill: TONES.blue.main })
        + box(band, -h / 2, neck - band, h / 3, { fill: TONES.blue.light })
        + box(band, h / 6, neck - band, h / 3, { fill: TONES.blue.dark })
        + box(left, -h / 2, cap * 1.3, h, { rx: Math.min(12, cap / 2), fill: '#f06292' })
        + box(left + cap * 0.62, -h / 2, cap * 0.72, h, { fill: '#c9d1e6' })
        + tag('path', { d: `M${num(left + cap * 0.86)} ${num(-h / 2)}V${num(h / 2)}M${num(left + cap * 1.1)} ${num(-h / 2)}V${num(h / 2)}`, stroke: '#8a94b5', 'stroke-width': 3 });
}

const beam = ({ w, h, needle }) => tag('path', { d: `M-7 0H7L0 ${num(needle)}z`, fill: TONES.warm.main })
    + box(-w / 2, -h / 2 + 5, w, h, shade({ rx: h / 2 }))
    + box(-w / 2, -h / 2, w, h, { rx: h / 2, fill: TONES.blue.dark })
    + box(-w / 2, -h / 2, w, h - 6, { rx: (h - 6) / 2, fill: TONES.blue.main })
    + box(-w / 2 + 12, -h / 2 + 4, w - 24, 4, { rx: 2, fill: TONES.blue.light })
    + tag('circle', { r: h * 0.8, fill: TONES.blue.dark })
    + tag('circle', { cy: -2, r: h * 0.66, fill: TONES.sun.main })
    + tag('circle', { cx: -h * 0.2, cy: -h * 0.28, r: h * 0.16, fill: '#ffffff', opacity: 0.85 });

const pan = ({ w, h, rim }) => tag('path', { d: `M0 ${num(-h / 2 + rim)}V${num(h / 2)}`, stroke: '#8a94b5', 'stroke-width': 14, 'stroke-linecap': 'round' })
    + tag('circle', { cy: h / 2, r: 11, fill: TONES.sun.main, stroke: TONES.sun.dark, 'stroke-width': 4 })
    + tag('path', { d: `M${num(-w / 2)} ${num(-h / 2)}H${num(w / 2)}Q${num(w / 2 - 6)} ${num(-h / 2 + rim)} ${num(w / 2 - 34)} ${num(-h / 2 + rim)}H${num(-w / 2 + 34)}Q${num(-w / 2 + 6)} ${num(-h / 2 + rim)} ${num(-w / 2)} ${num(-h / 2)}z`, fill: '#8a94b5' })
    + box(-w / 2, -h / 2, w, rim * 0.42, { rx: rim * 0.21, fill: '#c9d1e6' });

const stand = ({ w, h }) => tag('ellipse', shade({ cy: h / 2 - 4, rx: w / 2, ry: 9 }))
    + tag('path', { d: `M-13 ${num(-h / 2)}H13L30 ${num(h / 2 - 16)}H-30z`, fill: '#5b6b9e' })
    + tag('path', { d: `M-13 ${num(-h / 2)}H-3L-12 ${num(h / 2 - 16)}H-30z`, fill: '#8a94b5' })
    + box(-w / 2 + 6, h / 2 - 24, w - 12, 20, { rx: 10, fill: '#5b6b9e' })
    + box(-w / 2 + 6, h / 2 - 24, w - 12, 9, { rx: 4.5, fill: '#8a94b5' });

const around = (r, angle) => `${num(Math.sin((angle * Math.PI) / 180) * r)} ${num(-Math.cos((angle * Math.PI) / 180) * r)}`;

const face = ({ w }) => tag('circle', shade({ cx: w * 0.01, cy: w * 0.02, r: w * 0.49 }))
    + tag('circle', { r: w * 0.49, fill: TONES.blue.dark })
    + tag('circle', { cy: -w * 0.006, r: w * 0.484, fill: MAIN })
    + tag('path', { d: `M${around(w * 0.47, -72)}A${num(w * 0.47)} ${num(w * 0.47)} 0 0 1 ${around(w * 0.47, -18)}`, fill: 'none', stroke: TONES.blue.light, 'stroke-width': w * 0.014, 'stroke-linecap': 'round' })
    + tag('circle', { r: w * 0.452, fill: '#ffffff' })
    + tag('circle', { r: w * 0.415, fill: 'none', stroke: '#eef1ff', 'stroke-width': w * 0.058 });

const pass = ({ w, start, tone }) => tag('path', { d: `M${around(w * 0.415, start)}A${num(w * 0.415)} ${num(w * 0.415)} 0 0 1 ${around(w * 0.415, start + 30)}`, fill: 'none', stroke: TONES[tone].main, 'stroke-width': w * 0.058 });

const marks = ({ w }) => [[(i) => i % 5 !== 0, 0.4, 0.43, 3], [(i) => i % 5 === 0, 0.383, 0.44, 7]].map(([which, near, far, stroke]) => tag('path', { d: Array.from({ length: 60 }, (_, i) => i).filter(which).map((i) => `M${around(w * near, i * 6)}L${around(w * far, i * 6)}`).join(''), stroke: INK, 'stroke-width': stroke, 'stroke-linecap': 'round' })).join('');

const numerals = ({ w, size, far }) => Array.from({ length: 12 }, (_, i) => {
    const [x, y] = around(far, (i + 1) * 30).split(' ').map(Number);

    return write(i + 1, size, INK, { x, y, halo: true });
}).join('');

const needle = ({ tone, long, thick }) => {
    const tail = long * 0.16;
    const line = (from, till, width, stroke) => tag('path', { d: `M0 ${num(from)}V${num(till)}`, stroke, 'stroke-width': width, 'stroke-linecap': 'round' });

    return line(tail + 4, -long + thick / 2 + 4, thick, '#c6cde4')
        + line(tail, -long + thick / 2, thick, COLOURS[tone])
        + tag('circle', { r: thick * 0.95, fill: COLOURS[tone] })
        + tag('circle', { r: thick * 0.4, fill: '#ffffff' });
};

const plain = {
    empty: { fill: '#f6f8ff', stroke: '#8fa0ee', 'stroke-width': 4 },
    gone: { fill: '#f2f4f7', stroke: GREY, 'stroke-width': 4, 'stroke-dasharray': '12 9' },
};

function slice({ w, h, tone }) {
    const radius = Math.min(12, w / 5);

    if (plain[tone]) {
        return box(-w / 2 + 4, -h / 2 + 4, w - 8, h - 8, { rx: radius, ...plain[tone] });
    }

    const { main, light, dark } = TONES[tone];

    return box(-w / 2 + 2, -h / 2 + 2, w - 4, h - 4, { rx: radius, fill: dark })
        + box(-w / 2 + 2, -h / 2 + 2, w - 4, h - 12, { rx: radius, fill: main })
        + box(-w / 2 + 10, -h / 2 + 10, w - 20, 8, { rx: 4, fill: light });
}

function sectorPath({ w, begin, till }, inset = 0) {
    const r = w / 2 - inset;
    const middle = (begin + till) / 2;
    const shift = inset / Math.sin((till - begin) / 2);
    const [cx, cy] = [Math.cos(middle) * shift, Math.sin(middle) * shift];
    const lean = Math.asin(inset / r);
    const at = (angle) => `${num(Math.cos(angle) * r)} ${num(Math.sin(angle) * r)}`;

    return `M${num(cx)} ${num(cy)}L${at(begin + lean)}A${num(r)} ${num(r)} 0 ${till - begin - lean * 2 > Math.PI ? 1 : 0} 1 ${at(till - lean)}z`;
}

function sector(part) {
    const { w, begin, till, tone } = part;

    if (plain[tone]) {
        return tag('path', { d: sectorPath(part, 4), 'stroke-linejoin': 'round', ...plain[tone] });
    }

    const { main, light, dark } = TONES[tone];
    const r = w / 2 - 15;
    const edge = Math.min(0.16, (till - begin) / 5);
    const at = (angle) => `${num(Math.cos(angle) * r)} ${num(Math.sin(angle) * r)}`;

    return tag('path', { d: sectorPath(part, 4), fill: main, stroke: dark, 'stroke-width': 5, 'stroke-linejoin': 'round' })
        + tag('path', { d: `M${at(begin + edge)}A${num(r)} ${num(r)} 0 ${till - begin - edge * 2 > Math.PI ? 1 : 0} 1 ${at(till - edge)}`, fill: 'none', stroke: light, 'stroke-width': 7, 'stroke-linecap': 'round' });
}

function board({ w, h, u, bold }) {
    const [across, down] = [Math.round(w / u), Math.round(h / u)];
    const lines = (strong) => [
        ...Array.from({ length: across - 1 }, (_, i) => [i + 1, `M${num(-w / 2 + (i + 1) * u)} ${num(-h / 2)}v${num(h)}`]),
        ...Array.from({ length: down - 1 }, (_, i) => [i + 1, `M${num(-w / 2)} ${num(-h / 2 + (i + 1) * u)}h${num(w)}`]),
    ].filter(([order]) => (bold !== undefined && order % bold === 0) === strong).map(([, path]) => path).join('');

    return box(-w / 2, -h / 2, w, h, { fill: '#ffffff' })
        + tag('path', { d: lines(false), stroke: '#c3cdf3', 'stroke-width': 2.5 })
        + tag('path', { d: lines(true), stroke: '#8fa0ee', 'stroke-width': 4 })
        + box(-w / 2, -h / 2, w, h, { rx: 3, fill: 'none', stroke: '#667085', 'stroke-width': 5 });
}

function cells({ w, h, u, tone }) {
    const { main, light, dark } = TONES[tone];
    const [across, down] = [Math.round(w / u), Math.round(h / u)];
    const corners = Array.from({ length: across * down }, (_, i) => [-w / 2 + (i % across) * u, -h / 2 + Math.floor(i / across) * u]);

    return tag('path', { d: corners.map(([x, y]) => `M${num(x + 2)} ${num(y + 2)}h${num(u - 4)}v${num(u - 4)}h${num(4 - u)}z`).join(''), fill: main, stroke: dark, 'stroke-width': Math.max(2, u * 0.05), 'stroke-linejoin': 'round' })
        + tag('path', { d: corners.map(([x, y]) => `M${num(x + u * 0.2)} ${num(y + u * 0.5)}V${num(y + u * 0.2)}H${num(x + u * 0.5)}`).join(''), fill: 'none', stroke: light, 'stroke-width': u * 0.09, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' });
}

const rule = ({ w, h, tone = 'ink', back = false, dash }) => {
    const [thick, long, upright] = [Math.min(w, h), Math.max(w, h), h > w];
    const end = num((back ? -1 : 1) * (long - thick) / 2);

    return tag('path', {
        class: dash ? undefined : 'sc-draw',
        pathLength: dash ? undefined : 1,
        d: upright ? `M0 ${-end}V${end}` : `M${-end} 0H${end}`,
        stroke: TONES[tone]?.main ?? COLOURS[tone],
        'stroke-width': thick,
        'stroke-linecap': 'round',
        'stroke-dasharray': dash,
    });
};

const SHAPES = {
    thing,
    plate,
    vase,
    ruler,
    pencil,
    beam,
    pan,
    stand,
    face,
    pass,
    marks,
    numerals,
    needle,
    counter,
    solid,
    tray,
    ground,
    pill,
    bar,
    axis,
    arc,
    slice,
    sector,
    board,
    cells,
    rule,
    wedge: (part) => tag('path', { class: 'sc-edge', d: sectorPath(part, 4), 'stroke-linejoin': 'round' }),
    pad: () => '',
    stem: ({ h, lean }) => tag('path', { d: `M${num(-lean / 2)} ${num(-h / 2)}L${num(lean / 2)} ${num(h / 2)}`, stroke: '#8fa0ee', 'stroke-width': 4, 'stroke-linecap': 'round' }),
    dot: ({ w }) => tag('circle', { r: w / 2, fill: '#ffffff', stroke: '#667085', 'stroke-width': 6 }),
    text: ({ text, size, tone = 'ink', weight, halo, align, w }) => write(text, size, COLOURS[tone], { weight, halo, ...(align === 'start' ? { anchor: 'start', x: -w / 2 } : {}) }),
};

export const RESIZED = ['counter'];
export const PIECES = ['counter', 'solid', 'bar', 'thing'];

export function markupOf(part) {
    if (!Object.hasOwn(SHAPES, part.shape)) {
        throw new Error(`${part.shape}: there is no such shape`);
    }

    return SHAPES[part.shape](part);
}

export const boxOf = ({ x, y, w, h }) => [x - w / 2, y - h / 2, x + w / 2, y + h / 2];

export const touchOf = (part) => boxOf({ ...part, w: Math.max(part.w, part.ground?.[0] ?? 0), h: Math.max(part.h, part.ground?.[1] ?? 0) });

export function reachOf(part) {
    const [left, top, right, bottom] = boxOf(part);
    const depth = part.shape === 'solid' ? part.u * DEPTH : 0;

    return [left, top - depth, right + depth, bottom];
}
