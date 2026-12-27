const BLUE = '#465fff';
const DEEP = '#2a31d8';
const PALE = '#ffffffb8';
const RED = '#d92d20';
const VIOLET = '#6d28d9';
const TEAL = '#0e7a6b';

export const GROUNDS = { 'board-shop': '#ffe0e6', 'board-time': '#dff1ff', 'board-shapes': '#e2f5dd', 'board-fractions': '#ffe9c9', 'board-scale': '#e6e9ff', 'board-charts': '#d5f3f0' };

export const boardScenes = ({ INK, OBJECTS, box, cross, groups, kilo, polar, spread, tag, text, thing }) => {
    const line = (d, colour = INK, width = 6, more = '') => `<path d="${d}" fill="none" stroke="${colour}" stroke-width="${width}" stroke-linecap="round" stroke-linejoin="round" ${more}/>`;
    const area = (points, fill = '#b9c8ff', stroke = DEEP) => `<path d="M${points.map(([x, y]) => `${x.toFixed(1)} ${y.toFixed(1)}`).join('L')}Z" fill="${fill}" stroke="${stroke}" stroke-width="6" stroke-linejoin="round"/>`;
    const wide = (value, size) => [...String(value)].reduce((all, c) => all + (/\s/.test(c) ? 0.27 : /[+−=×÷?]/.test(c) ? 0.62 : 0.61), 0) * size;
    const fitted = (value, most, room) => Math.max(31, Math.min(most, Math.floor(room / wide(value, 1))));
    const chevron = (x, y) => line(`M${x - 6} ${y - 13}L${x + 7} ${y}L${x - 6} ${y + 13}`, INK, 7);

    const note = (x, y, w, h, value) => box(x, y, w, h, '#12834b', 12) + box(x + 7, y + 7, w - 14, h - 14, 'none', 8, 'stroke="#ffffff99" stroke-width="3"') + text(x + w / 2, y + h / 2, groups(value), fitted(groups(value), 36, w - 26), '#fff');
    const stone = (x, y, w, h, label) => `<path d="M${x + w / 2 - 13} ${y + 20}V${y + 8}a8 8 0 0 1 8-8h10a8 8 0 0 1 8 8v12Z" fill="#344054"/>` + box(x, y + 18, w, h - 18, label === '?' ? VIOLET : '#475467', 12) + text(x + w / 2, y + 18 + (h - 18) / 2, label, label === '?' ? 46 : 32, '#fff');

    const face = (cx, cy, r, size, under = '') => {
        const ticks = Array.from({ length: 60 }, (_, i) => {
            const [x1, y1] = polar(cx, cy, r * 0.91, i / 60);
            const [x2, y2] = polar(cx, cy, r * (i % 5 === 0 ? 0.845 : 0.875), i / 60);
            return `<path d="M${x1} ${y1}L${x2} ${y2}" stroke="#667085" stroke-width="${i % 5 === 0 ? 4 : 1.6}"/>`;
        }).join('');
        const digits = Array.from({ length: 12 }, (_, i) => {
            const [x, y] = polar(cx, cy, r * 0.7, (i + 1) / 12).map(Number);
            return text(x, y, i + 1, size);
        }).join('');
        return `<circle cx="${cx}" cy="${cy}" r="${r}" fill="${BLUE}"/><circle cx="${cx}" cy="${cy}" r="${r * 0.93}" fill="#fff"/>${under}${ticks}${digits}`;
    };
    const hands = (cx, cy, r, h, m) => {
        const [hx, hy] = polar(cx, cy, r * 0.38, (h + m / 60) / 12);
        const [mx, my] = polar(cx, cy, r * 0.55, m / 60);
        return line(`M${cx} ${cy}L${mx} ${my}`, RED, 7) + line(`M${cx} ${cy}L${hx} ${hy}`, INK, 11) + `<circle cx="${cx}" cy="${cy}" r="9" fill="${INK}"/>`;
    };
    const wedge = (cx, cy, r, from, to, fill) => {
        const [x1, y1] = polar(cx, cy, r, from);
        const [x2, y2] = polar(cx, cy, r, to);
        return to - from >= 1 ? `<circle cx="${cx}" cy="${cy}" r="${r}" fill="${fill}"/>` : `<path d="M${cx} ${cy}L${x1} ${y1}A${r} ${r} 0 ${to - from > 0.5 ? 1 : 0} 1 ${x2} ${y2}Z" fill="${fill}"/>`;
    };

    const strip = (x, y, w, h, n, painted, gone = 0) => {
        const cell = w / n;
        return Array.from({ length: n }, (_, i) => box(x + i * cell, y, cell, h, i < painted ? BLUE : '#fff', 0, `stroke="${INK}" stroke-width="4"`)
            + (i < painted && i >= painted - gone ? `<g>${line(`M${x + i * cell + cell * 0.22} ${y + h / 2 - cell * 0.28}l${cell * 0.56} ${cell * 0.56}m0 ${-cell * 0.56}l${-cell * 0.56} ${cell * 0.56}`, '#fff', 13)}${line(`M${x + i * cell + cell * 0.22} ${y + h / 2 - cell * 0.28}l${cell * 0.56} ${cell * 0.56}m0 ${-cell * 0.56}l${-cell * 0.56} ${cell * 0.56}`, RED, 7)}</g>` : '')).join('');
    };
    const disc = (cx, cy, r, painted, n) => `<circle cx="${cx}" cy="${cy}" r="${r}" fill="#fff"/>` + wedge(cx, cy, r, 0, painted / n, BLUE)
        + Array.from({ length: n }, (_, i) => {
            const [x, y] = polar(cx, cy, r, i / n);
            return `<path d="M${cx} ${cy}L${x} ${y}" stroke="${INK}" stroke-width="4"/>`;
        }).join('') + `<circle cx="${cx}" cy="${cy}" r="${r}" fill="none" stroke="${INK}" stroke-width="5"/>`;

    const shape = (name, cx, cy, s) => ({
        doira: `<circle cx="${cx}" cy="${cy}" r="${s}" fill="${RED}"/>`,
        kvadrat: box(cx - s * 0.92, cy - s * 0.92, s * 1.84, s * 1.84, BLUE, 5),
        uchburchak: `<path d="M${cx} ${cy - s}L${cx + s * 1.08} ${cy + s * 0.9}H${cx - s * 1.08}Z" fill="${TEAL}"/>`,
    })[name];

    return {
        purse: (items, notes) => {
            const room = notes.length === 0 ? 480 : items.length === 1 ? 270 : 296;
            const cell = room / items.length;
            const h = notes.length > 0 ? (notes.length === 1 ? 112 : 252 / notes.length - 10) : 0;
            const top = 150 - (notes.length * (h + 10) - 10) / 2;
            return items.map(([name, price], i) => {
                const x = (i + 0.5) * cell;
                const most = cell - 14;
                return thing(name, x - most / 2, 26, most, 176) + tag(x, 248, groups(price), { size: items.length === 1 ? 42 : 34, pad: items.length === 1 ? 16 : 5 }) + kilo(name, x);
            }).join('') + (notes.length === 0 ? '' : line(`M${room + 6} 34V266`, '#c0104866', 5, 'stroke-dasharray="12 11"')) + notes.map((value, i) => note(room + 16, top + i * (h + 10), 480 - room - 24, h, value)).join('');
        },
        bundles: (list) => list.map(([name, n, price], i) => box(8 + i * 236, 14, 228, 272, PALE) + spread(name, n, 18 + i * 236, 22, 208, 192, 2) + text(122 + i * 236, 250, `1 ta = ${groups(price)}`, 32)).join(''),
        clocks: ([one, two]) => [[116, one], [364, two]].map(([cx, [h, m]]) => face(cx, 150, 113, 31) + hands(cx, 150, 113, h, m)).join('') + chevron(240, 150),
        digital: ([one, two]) => {
            const panel = (cx, w, h, size, [hours, minutes]) => box(cx - w / 2, 150 - h / 2, w, h, '#1d2939', 22) + box(cx - w / 2 + 12, 150 - h / 2 + 12, w - 24, h - 24, '#0b1220', 12) + text(cx, 150, `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}`, size, '#7dffb3');
            return two ? panel(114, 212, 130, 66, one) + panel(366, 212, 130, 66, two) + chevron(240, 150) : panel(240, 400, 200, 126, one);
        },
        sector: (hours) => {
            const [x, y] = polar(240, 150, 78, hours / 12);
            return face(240, 150, 145, 34, wedge(240, 150, 134, 0, hours / 12, '#ffd34d')) + line('M240 150V72', '#d92d2077', 7, 'stroke-dasharray="9 11"') + line(`M240 150L${x} ${y}`, RED, 9) + `<circle cx="240" cy="150" r="11" fill="${INK}"/>`;
        },

        regular: (n) => area(Array.from({ length: n }, (_, i) => polar(240, 150, 128, (i + 0.5) / n).map(Number))),
        triangle: ([a, b, c]) => {
            const px = (a * a + c * c - b * b) / (2 * c);
            const py = Math.sqrt(a * a - px * px);
            const k = Math.min(330 / c, 176 / py);
            const x = 240 - (c * k) / 2;
            const y = 236;
            const [tx, ty] = [x + px * k, y - py * k];
            return area([[x, y], [tx, ty], [x + c * k, y]]) + text((x + tx) / 2 - 48, (y + ty) / 2 - 14, `${a} sm`, 36) + text((tx + x + c * k) / 2 + 58, (y + ty) / 2 - 16, `${b} sm`, 36) + text(240, y + 34, `${c} sm`, 36);
        },
        rhombus: () => {
            const points = [[80, 150], [240, 46], [400, 150], [240, 254]];
            return area(points) + points.map(([x1, y1], i) => {
                const [x2, y2] = points[(i + 1) % 4];
                const [mx, my, l] = [(x1 + x2) / 2, (y1 + y2) / 2, Math.hypot(x2 - x1, y2 - y1)];
                const [nx, ny] = [(-(y2 - y1) / l) * 15, ((x2 - x1) / l) * 15];
                return line(`M${mx - nx} ${my - ny}L${mx + nx} ${my + ny}`, RED, 7);
            }).join('');
        },
        trapezium: () => area([[70, 240], [150, 64], [330, 64], [420, 240]]) + line('M228 50l16 14-16 14M228 226l16 14-16 14', RED, 7),
        rect: (w, h, across, up, inside) => {
            const k = Math.min(290 / w, 196 / h);
            const [x, y] = [226 - (w * k) / 2, 160 - (h * k) / 2 + 16];
            return area([[x, y], [x + w * k, y], [x + w * k, y + h * k], [x, y + h * k]]) + text(x + (w * k) / 2, y - 30, across, 40) + (up ? text(x + w * k + 56, y + (h * k) / 2, up, 40) : '') + (inside ? text(x + (w * k) / 2, y + (h * k) / 2, inside, 36) : '');
        },
        corner: ({ width, height, top, right }) => {
            const [k, x, y] = [24, 92, 64];
            const [w, h, t, r] = [width * k, height * k, top * k, right * k];
            return area([[x, y], [x + t, y], [x + t, y + h - r], [x + w, y + h - r], [x + w, y + h], [x, y + h]])
                + text(x + t / 2, y - 28, `${top} sm`, 36) + text(x - 50, y + h / 2, `${height} sm`, 36) + text(x + w / 2, y + h + 32, `${width} sm`, 36) + text(x + w + 50, y + h - r / 2, `${right} sm`, 36);
        },
        hole: ({ width, height, cut: [cw, ch] }) => {
            const [k, x, y] = [28.5, 92, 64];
            const [w, h, a, b] = [width * k, height * k, cw * k, ch * k];
            return area([[x, y], [x + w - a, y], [x + w - a, y + b], [x + w, y + b], [x + w, y + h], [x, y + h]]) + line(`M${x + w - a} ${y}H${x + w}V${y + b}`, DEEP, 5, 'stroke-dasharray="4 11"')
                + text(x - 48, y + h / 2, `${height} sm`, 36) + text(x + w / 2, y + h + 31, `${width} sm`, 36) + text(x + w - a / 2, y - 28, `${cw} sm`, 36) + text(x + w + 50, y + b / 2, `${ch} sm`, 36);
        },
        angle: (whole, known) => {
            const [cx, cy, l] = whole === 180 ? [240, 238, 200] : [130, 250, 212];
            const end = (degrees, r) => [cx + r * Math.cos((degrees * Math.PI) / 180), cy - r * Math.sin((degrees * Math.PI) / 180)];
            const sweep = (from, to, r, fill) => {
                const [[x1, y1], [x2, y2]] = [end(from, r), end(to, r)];
                return `<path d="M${cx} ${cy}L${x1} ${y1}A${r} ${r} 0 0 0 ${x2} ${y2}Z" fill="${fill}"/>`;
            };
            const rays = [0, ...(known ? [known] : []), whole].map((degrees) => `M${cx} ${cy}L${end(degrees, l).join(' ')}`).join('');
            const middle = (from, to, r, value, size) => text(...end((from + to) / 2, r), value, size);
            if (!known) {
                return area([[cx, cy], [cx + 52, cy], [cx + 52, cy - 52], [cx, cy - 52]], '#ffd34d') + line(rays, DEEP, 9) + `<circle cx="${cx}" cy="${cy}" r="9" fill="${DEEP}"/>`;
            }
            return sweep(0, known, 84, '#b9c8ff') + sweep(known, whole, 84, '#ffd34d') + line(rays, DEEP, 8) + `<circle cx="${cx}" cy="${cy}" r="9" fill="${DEEP}"/>` + middle(0, known, 130, `${known}°`, 42) + middle(known, whole, 130, '?', 52);
        },
        corners: (one, two) => {
            const rad = (degrees) => (degrees * Math.PI) / 180;
            const h = 212;
            const [left, right] = [h / Math.tan(rad(one)), h / Math.tan(rad(two))];
            const x = 240 - (left + right) / 2;
            return area([[x, 262], [x + left, 262 - h], [x + left + right, 262]]) + text(x + 66, 236, `${one}°`, 36) + text(x + left + right - 82, 236, `${two}°`, 36) + text(x + left + 3, 262 - h + 66, '?', 44);
        },
        cells: (rows) => {
            const [across, down] = [rows[0].length + 2, rows.length + 2];
            const c = Math.min(440 / across, 280 / down);
            const [x, y] = [240 - (across * c) / 2, 150 - (down * c) / 2];
            const half = (px, py, char, left) => {
                const corner = { '/true': [1, 1], '\\true': [1, 0], '/false': [0, 0], '\\false': [0, 1] }[char + left];
                const ends = char === '/' ? [[0, 1], [1, 0]] : [[0, 0], [1, 1]];
                return `<path d="M${[...ends, corner].map(([a, b]) => `${px + a * c} ${py + b * c}`).join('L')}Z" fill="${BLUE}"/>`;
            };
            const filled = rows.map((row, r) => [...row].map((char, i) => {
                const [px, py] = [x + (i + 1) * c, y + (r + 1) * c];
                return char === '.' ? '' : char === '#' ? box(px, py, c, c, BLUE, 0) : half(px, py, char, i < row.length / 2);
            }).join('')).join('');
            const mesh = Array.from({ length: across + 1 }, (_, i) => `M${x + i * c} ${y}v${down * c}`).join('') + Array.from({ length: down + 1 }, (_, i) => `M${x} ${y + i * c}h${across * c}`).join('');
            return box(x, y, across * c, down * c, '#fff', 0) + filled + line(mesh, '#1d2939', 2.5);
        },

        strip: (n, painted, gone) => strip(20, 82, 440, 136, n, painted, gone),
        strips: (list, sign) => {
            const h = list.length === 3 ? 74 : 104;
            const x = sign ? 74 : 24;
            const step = 288 / list.length;
            return list.map(([a, n], i) => strip(x, 6 + step * i + (step - h) / 2, 456 - x, h, n, a)).join('') + (sign ? text(38, 150, sign, 66, '#9a3412') : '');
        },
        discs: (list, sign) => (list.length === 1
            ? disc(240, 150, 134, ...list[0])
            : disc(114, 150, 102, ...list[0]) + disc(366, 150, 102, ...list[1]) + (sign ? text(240, 150, sign, 58, '#9a3412') : '')),
        mixed: (one, a, two, b) => [[one, a, 12], [two, b, 154]].map(([name, n, y]) => Array.from({ length: n }, (_, i) => thing(name, 240 - n * 57 + i * 114 + 4, y, 106, 134)).join('')).join(''),
        ribbon: (n, painted, label, which) => {
            const w = which === 'all' ? 440 : (440 / n) * painted;
            return strip(20, 132, 440, 112, n, painted) + line(`M22 118v-16H${18 + w}v16`, INK, 6) + tag(20 + w / 2, 58, label, { size: 44 });
        },

        balance: (left, right) => thing('scale', 40, 3, 400, 293.3) + [[110, left], [370, right]].map(([x, value]) => tag(x, 152, value, { size: fitted(value, 46, 190), pad: 11 })).join(''),
        stones: (list, whole) => {
            const w = Math.min(130, 456 / list.length - 10);
            const h = whole ? 128 : 170;
            const from = 240 - (list.length * (w + 10) - 10) / 2;
            return list.map((label, i) => stone(from + i * (w + 10), whole ? 30 : 60, w, h, label)).join('') + (whole ? text(166, 232, '=', 60) + tag(270, 232, whole, { size: 50 }) : '');
        },
        need: (name, n, each, small, whole) => {
            if (!small) {
                return thing(name, 24, 24, 168, 170) + tag(108, 248, `${each} g`) + text(234, 150, '× ?', 54, VIOLET) + text(294, 150, '=', 54) + tag(398, 150, whole, { size: 46, fill: '#475467', ink: '#fff', pad: 14 });
            }
            const [w, h] = OBJECTS[name];
            const size = n === 1 ? 150 : 92;
            const tall = Math.min(170, (size * h) / w);
            const goods = Array.from({ length: n }, (_, i) => thing(name, 14 + i * (size + 14), 22, size, tall) + tag(14 + i * (size + 14) + size / 2, 22 + tall + 34, `${each} g`, { size: n === 1 ? 42 : 32, pad: n === 1 ? 8 : 5 })).join('');
            return goods + text(n === 1 ? 206 : 250, 110, whole ? '+' : '=', 56) + text(n === 1 ? 282 : 312, 110, '? ×', 50, VIOLET) + stone(n === 1 ? 346 : 366, 44, 104, 118, `${small} g`) + (whole ? text(272, 246, '=', 56) + tag(368, 246, whole, { size: 46 }) : '');
        },

        chart: (bars, unit, every) => {
            const top = Math.ceil(Math.max(...bars.map(([, value]) => value)) / every) * every;
            const named = OBJECTS[bars[0][0]] === undefined;
            const [x, base, head] = [66, named ? 252 : 236, 22];
            const y = (value) => base - ((base - head) * value) / top;
            const cell = (466 - x) / bars.length;
            const lines = Array.from({ length: top / unit + 1 }, (_, i) => i * unit).map((value) => (value % every === 0
                ? `<path d="M${x - 8} ${y(value)}H466" stroke="#475467" stroke-width="3"/>` + `<text x="${x - 14}" y="${y(value) + 11}" text-anchor="end" font-size="32" fill="${INK}">${value}</text>`
                : `<path d="M${x} ${y(value)}H466" stroke="#98a2b3" stroke-width="1.6"/>`)).join('');
            const colours = [BLUE, '#c4320a', TEAL, VIOLET];
            return box(x, head, 466 - x, base - head, '#fff', 0) + lines + bars.map(([name, value], i) => {
                const cx = x + (i + 0.5) * cell;
                const w = Math.min(62, cell * 0.6);
                return `<rect x="${cx - w / 2}" y="${y(value)}" width="${w}" height="${base - y(value)}" fill="${colours[i]}"/>` + (named ? text(cx, base + 26, name, 34) : thing(name, cx - 32, base + 6, 64, 54));
            }).join('') + line(`M${x} ${head}V${base}H466`, INK, 5);
        },
        table: (rows) => {
            const h = Math.min(74, 284 / rows.length);
            const w = 440 / rows[0].length;
            const top = 150 - (h * rows.length) / 2;
            return rows.map((row, r) => row.map((value, i) => box(20 + i * w, top + r * h, w, h, r === 0 ? '#2a31d8' : value === '?' ? '#ffd34d' : '#fff', 0, `stroke="${INK}" stroke-width="3"`) + text(20 + (i + 0.5) * w, top + (r + 0.5) * h, value, 36, r === 0 ? '#fff' : INK)).join('')).join('');
        },
        numbers: (list) => list.map((value, i) => box(10 + i * 93, 96, 88, 108, value === '?' ? '#ffd34d' : '#fff', 16, `stroke="${value === '?' ? VIOLET : BLUE}" stroke-width="4"`) + text(54 + i * 93, 150, value, 48)).join(''),
        cycle: (names, count) => Array.from({ length: count }, (_, i) => shape(names[i % names.length], 44 + i * 78, 150, 32)).join('') + box(400, 112, 74, 76, '#ffd34d', 12, `stroke="${VIOLET}" stroke-width="4"`) + text(437, 150, '?', 48),
        growth: (kind, list) => list.map((k, i) => {
            const cx = 82 + i * 158;
            const dots = () => Array.from({ length: k }, (_, d) => {
                const long = Math.ceil(k / 2);
                const [row, column] = d < long ? [1, d] : [0, d - long];
                return `<circle cx="${cx + (column - (long - 1) / 2 + (row === 0 ? 0.5 : 0)) * 34}" cy="${row === 0 ? 100 : 138}" r="14" fill="${BLUE}"/>`;
            }).join('');
            const squares = () => Array.from({ length: k * k }, (_, s) => box(cx - (k * 40) / 2 + (s % k) * 40, 118 - (k * 40) / 2 + Math.floor(s / k) * 40, 40, 40, BLUE, 0, 'stroke="#fff" stroke-width="4"')).join('');
            const sticks = () => {
                const [s, from, up, end] = [40, cx - (k * 40) / 2, 100, 6];
                return line(Array.from({ length: k }, (_, q) => `M${from + q * s + end} ${up}h${s - 2 * end}M${from + q * s + end} ${up + s}h${s - 2 * end}`).join('') + Array.from({ length: k + 1 }, (_, q) => `M${from + q * s} ${up + end}v${s - 2 * end}`).join(''), '#9a3412', 7);
            };
            return box(8 + i * 158, 30, 148, 186, '#fff', 14) + { dots, squares, sticks }[kind]() + text(cx, 250, `${i + 1}-rasm`, 34);
        }).join(''),
    };
};
