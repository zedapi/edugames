const BLUE = '#2340e6';
const ORANGE = '#b54708';
const VIOLET = '#6d28d9';
const RED = '#d92d20';

export const GROUNDS = { 'cross-ten': '#dff1ff', times: '#e2f5dd', remainder: '#ffe9c9', corner: '#e6e9ff' };

export const topicScenes = ({ INK, OBJECTS, box, cross, text, thing }) => {
    const line = (d, colour = INK, width = 5, more = '') => `<path d="${d}" fill="none" stroke="${colour}" stroke-width="${width}" stroke-linecap="round" stroke-linejoin="round" ${more}/>`;
    const dot = (cx, cy, r, fill) => `<circle cx="${cx}" cy="${cy}" r="${r}" fill="${fill}"/>`;
    const wide = (value, size) => [...String(value)].reduce((all, c) => all + (/\s/.test(c) ? 0.27 : c === '·' ? 0.3 : /[+−?]/.test(c) ? 0.62 : 0.61), 0) * size;
    const slot = (name, content) => `<g data-slot="${name}">${content}</g>`;
    const hidden = (x, y, w, h, size) => box(x - w / 2, y - h / 2, w, h, VIOLET, 10) + text(x, y, '?', size, '#fff');

    const arc = (from, to, y, h, colour) => {
        const middle = (from + to) / 2;
        const bulge = Math.abs(to - from) < 30 ? 22 : 0;
        const [dx, dy] = bulge ? [-bulge, (4 * h) / 3] : [to - middle, 2 * h];
        const path = bulge ? `M${from} ${y}C${from - bulge} ${y - (4 * h) / 3} ${to + bulge} ${y - (4 * h) / 3} ${to} ${y}` : `M${from} ${y}Q${middle} ${y - 2 * h} ${to} ${y}`;
        const long = Math.hypot(dx, dy);
        const [ux, uy] = [dx / long, dy / long];
        const [bx, by] = [to - ux * 18, y - uy * 18];
        return line(path, colour, 6) + `<path d="M${to} ${y}L${bx - uy * 10} ${by + ux * 10}L${bx + uy * 10} ${by - ux * 10}Z" fill="${colour}" stroke="${colour}" stroke-width="3" stroke-linejoin="round"/>`;
    };
    const ruler = (at, lo, hi, y, long, minor) => line(`M${at(lo) - 12} ${y}H${at(hi) + 12}`, INK, 5)
        + Array.from({ length: hi - lo + 1 }, (_, i) => lo + i).map((value) => (long(value)
            ? line(`M${at(value)} ${y - 15}v30`, INK, 5)
            : line(`M${at(value)} ${y - 9}v18`, INK, minor))).join('');

    const fit = (name, all, room, height, each) => {
        const [w, h] = OBJECTS[name];
        let best;
        for (let cols = 1; cols <= all; cols += 1) {
            const rows = Math.ceil(all / cols);
            const last = all - (rows - 1) * cols;
            if (cols === each || last === each) {
                continue;
            }
            const scale = Math.min(room / cols / w, height / rows / h);
            const score = scale * (last === cols ? 1.12 : 1);
            if (!best || score > best.score) {
                best = { cols, rows, scale, score };
            }
        }
        return best;
    };

    const arrange = (name, made, each, rest) => {
        const [w, h] = OBJECTS[name];
        const [pad, between, apart] = [8, 10, 26];
        let best;
        for (let across = 1; across <= made; across += 1) {
            const down = Math.ceil(made / across);
            for (let cols = 1; cols <= each; cols += 1) {
                const rows = Math.ceil(each / cols);
                for (let side = rest ? 1 : 0; side <= rest; side += 1) {
                    const tall = side ? Math.ceil(rest / side) : 0;
                    const scale = Math.min(
                        (460 - across * 2 * pad - (across - 1) * between - (side ? apart : 0)) / (w * (across * cols + side)),
                        (280 - down * 2 * pad - (down - 1) * between) / (h * down * rows),
                        tall ? 280 / (h * tall) : Infinity,
                    );
                    if (!best || scale > best.scale * 1.001) {
                        best = { across, down, cols, rows, side, tall, scale };
                    }
                }
            }
        }
        const [cw, ch] = [w * best.scale, h * best.scale];
        return { ...best, cw, ch, pad, between, apart };
    };

    const division = (all, by, steps) => {
        const digits = String(all);
        let column = 0;
        while (Number(digits.slice(0, column + 1)) < by) {
            column += 1;
        }
        let part = Number(digits.slice(0, column + 1));
        const rows = [{ value: digits, end: digits.length - 1, name: 'dividend' }];
        const minus = [];
        const quotient = [];
        for (let i = 0; i < steps; i += 1) {
            const q = Math.floor(part / by);
            const rest = part - q * by;
            const more = column < digits.length - 1;
            const next = more ? `${rest === 0 ? '' : rest}${digits[column + 1]}` : String(rest);
            quotient.push(String(q));
            if (q > 0) {
                minus.push({ row: rows.length, from: column - String(q * by).length + 1, to: column });
                rows.push({ value: String(q * by), end: column, name: `m${i}` });
                column += more ? 1 : 0;
                rows.push({ value: next, end: column, name: `n${i}` });
            } else {
                column += more ? 1 : 0;
                Object.assign(rows.at(-1), { value: next, end: column, name: `n${i}` });
            }
            part = Number(next);
        }
        return { rows, minus, quotient };
    };

    return {
        frames: (first, second, gone) => {
            const total = first + second;
            const count = total <= 10 ? 1 : 2;
            const c = count === 1 ? 91 : 66;
            const x = 240 - 2.5 * c;
            const tops = count === 1 ? [150 - c] : [10, 158];
            return tops.map((y, f) => box(x, y, 5 * c, 2 * c, '#fff', 0) + Array.from({ length: 10 }, (_, i) => {
                const n = f * 10 + i;
                const [px, py] = [x + (i % 5) * c, y + Math.floor(i / 5) * c];
                const out = n >= total - gone && n < total;
                const colour = n < first ? (out ? '#c3ccfa' : BLUE) : ORANGE;
                return box(px, py, c, c, 'none', 0, 'stroke="#475467" stroke-width="3"') + (n < total ? dot(px + c / 2, py + c / 2, c * 0.38, colour) : '') + (out ? cross(px, py, c, c) : '');
            }).join('') + box(x, y, 5 * c, 2 * c, 'none', 0, `stroke="${INK}" stroke-width="5"`)).join('');
        },

        hop: (from, moves, hide) => {
            const values = moves.reduce((list, move) => [...list, list.at(-1) + move], [from]);
            const [lo, hi] = [Math.min(...values) - 1, Math.max(...values) + 1];
            const at = (value) => 34 + ((value - lo) * 412) / (hi - lo);
            const end = values.at(-1);
            const size = 46;
            const marks = [...new Set([from, 10, end])].filter((value) => value >= lo && value <= hi).sort((a, b) => a - b).map((value) => ({ value, x: at(value) }));
            marks.slice(1).forEach((mark, i) => {
                const short = (wide(marks[i].value, size) + wide(mark.value, size)) / 2 + 18 - (mark.x - marks[i].x);
                if (short > 0) {
                    marks[i].x -= short / 2;
                    mark.x += short / 2;
                }
            });
            const labels = marks.map(({ value, x }) => slot(value === end ? 'end' : value === from ? 'start' : 'ten', value === end && hide === 'end' ? hidden(x, 262, 52, 52, size) : text(x, 262, value, size))).join('');
            const arcs = moves.map((move, i) => {
                const [a, b] = [at(values[i]), at(values[i + 1])];
                const h = Math.min(108, 46 + Math.abs(b - a) * 0.3);
                const colour = i === 0 ? BLUE : ORANGE;
                const y = 198 - h - 32;
                return arc(a, b, 198, h, colour) + slot(`j${i}`, hide === `j${i}` ? hidden((a + b) / 2, y, 52, 52, size) : text((a + b) / 2, y, `${move < 0 ? '−' : '+'}${Math.abs(move)}`, size, colour));
            }).join('');
            return box(10, 14, 460, 276, '#ffffffd9') + ruler(at, lo, hi, 212, (value) => [from, 10, end].includes(value), 3) + arcs + labels;
        },

        array: (rows, each, split) => {
            if (!split) {
                const pitch = Math.min(360 / each, 222 / rows, 58);
                const across = Math.min(360 / each, pitch * 1.3);
                const [x, y] = [280 - (each * across) / 2, 178 - (rows * pitch) / 2];
                return box(x - 8, y - 6, each * across + 16, rows * pitch + 12, '#ffffffd9')
                    + Array.from({ length: rows * each }, (_, i) => dot(x + (i % each + 0.5) * across, y + (Math.floor(i / each) + 0.5) * pitch, pitch * 0.4, BLUE)).join('')
                    + text(x - 46, 178, rows, 50) + text(280, y - 34, each, 50);
            }
            const gap = 18;
            const pitch = Math.min(260 / rows, 44);
            const across = Math.min(304 / each, pitch * 1.4);
            const [x, y] = [170 - (each * across) / 2, 150 - (rows * pitch + gap) / 2];
            const part = (from, to, shift, colour) => {
                const [top, bottom] = [y + from * pitch + shift, y + to * pitch + shift];
                const edge = x + each * across + 12;
                return Array.from({ length: (to - from) * each }, (_, i) => dot(x + (i % each + 0.5) * across, top + (Math.floor(i / each) + 0.5) * pitch, Math.min(pitch, across) * 0.4, colour)).join('')
                    + line(`M${edge} ${top + 4}h9V${bottom - 4}h-9`, colour, 4) + text(edge + 68, (top + bottom) / 2, `${to - from} · ${each}`, 44, colour);
            };
            return box(10, 10, 460, 280, '#ffffffd9') + part(0, split, 0, BLUE) + part(split, rows, gap, ORANGE);
        },

        jumps: (step, count, rest, hide) => {
            const max = step * (count + 1);
            const right = (size) => 468 - wide(max, size) / 2;
            const spacing = (size) => ((right(size) - 30) * step) / max;
            const narrow = (size, gap) => spacing(size) < wide(max, size) + gap;
            let size = 58;
            while (size > 44 && narrow(size, rest ? 18 : 10)) {
                size -= 1;
            }
            while (size > 34 && narrow(size, rest ? 14 : 10)) {
                size -= 1;
            }
            const thin = size < 44;
            size = thin ? 46 : size;
            const at = (value) => 30 + (value * (right(size) - 30)) / max;
            const pitch = spacing(size);
            const over = pitch >= 72 ? Math.min(54, Math.floor((pitch - (rest ? 24 : 8)) / wide(`+${step}`, 1))) : 54;
            const y = rest ? 182 : 196;
            const last = step * count;
            const secret = hide === 'end' || hide === 'last';
            const place = (i) => at(i * step);
            const apart = (i, k) => Math.abs(place(i) - place(k)) >= (wide(i * step, size) + wide(k * step, size)) / 2 + 8;
            const shown = thin ? [0, 1, count] : Array.from({ length: count + 2 }, (_, i) => i);
            for (let i = 2; thin && i < count; i += 2) {
                if (shown.every((k) => apart(i, k))) {
                    shown.push(i);
                }
            }
            const labels = shown.sort((a, b) => a - b).map((i) => {
                const value = i * step;
                return slot(value === last ? 'end' : `at${value}`, value === last && secret
                    ? hidden(place(i), y + 42, size * 1.1, Math.min(size * 1.1, 50), size)
                    : text(place(i), y + 42, value, size));
            }).join('');
            const h = rest ? 56 : 80;
            const arcs = Array.from({ length: count }, (_, i) => {
                const [a, b] = [at(i * step), at((i + 1) * step)];
                const labelled = pitch >= 72 || i === 0 || i === count - 1;
                return arc(a, b, y - 10, h, BLUE) + (labelled ? text((a + b) / 2, y - 10 - h - 30, `+${step}`, over, BLUE) : '');
            }).join('');
            let extra = '';
            if (rest) {
                const end = last + rest;
                const room = wide(last + step, size) / 2 + 9;
                const [low, high] = [at(last) + room, at(last + step) - room];
                const x = low > high ? (low + high) / 2 : Math.min(high, Math.max(low, at(end)));
                const middle = (at(last) + at(end)) / 2;
                extra = arc(at(last), at(end), y - 10, 102, ORANGE)
                    + slot('rest', hide === 'rest' ? hidden(middle, y - 142, 56, 54, 50) : text(middle, y - 142, `+${rest}`, 54, ORANGE))
                    + line(`M${at(end)} ${y - 15}V${y + 16}L${x} ${y + 32}V${y + 64}`, ORANGE, 5)
                    + text(x, y + 86, end, 52, ORANGE);
            }
            return box(4, 10, 472, 280, '#ffffffd9') + ruler(at, 0, max, y, (value) => value % step === 0, max > 30 ? 2 : 3) + arcs + extra + labels;
        },

        packs: (name, made, each, rest) => {
            const { across, down, cols, rows, side, tall, cw, ch, pad, between, apart } = arrange(name, made, each, rest);
            const [bw, bh] = [cols * cw + 2 * pad, rows * ch + 2 * pad];
            const boxes = across * bw + (across - 1) * between;
            const loose = side ? side * cw : 0;
            const x = 240 - (boxes + (side ? apart + loose : 0)) / 2;
            const y = 150 - (down * bh + (down - 1) * between) / 2;
            const item = (px, py) => thing(name, px + cw * 0.04, py + ch * 0.04, cw * 0.92, ch * 0.92);
            const full = Array.from({ length: made }, (_, b) => {
                const line = Math.floor(b / across);
                const inLine = line === down - 1 ? made - line * across : across;
                const bx = x + ((across - inLine) * (bw + between)) / 2 + (b % across) * (bw + between);
                const by = y + line * (bh + between);
                return box(bx, by, bw, bh, '#fff', 14, 'stroke="#8a5a2b" stroke-width="5"')
                    + Array.from({ length: each }, (_, i) => item(bx + pad + (i % cols) * cw, by + pad + Math.floor(i / cols) * ch)).join('');
            }).join('');
            return full + Array.from({ length: rest }, (_, i) => item(x + boxes + apart + (i % side) * cw, 150 - (tall * ch) / 2 + Math.floor(i / side) * ch)).join('');
        },

        loose: (name, all, each) => {
            const [w, h] = OBJECTS[name];
            const { cols, rows, scale } = fit(name, all, 272, 270, each);
            const [cw, ch] = [w * scale, h * scale];
            const top = 150 - (rows * ch) / 2;
            const goods = Array.from({ length: all }, (_, i) => {
                const row = Math.floor(i / cols);
                const inRow = row === rows - 1 ? all - row * cols : cols;
                return thing(name, 150 - (inRow * cw) / 2 + (i % cols) * cw + cw * 0.06, top + row * ch + ch * 0.06, cw * 0.88, ch * 0.88);
            }).join('');
            return goods + box(302, 54, 164, 140, '#ffffffb8', 16, `stroke="${INK}" stroke-width="5" stroke-dasharray="14 11"`) + text(384, 238, `${each} tadan`, 44);
        },

        corner: (all, by, steps, hide) => {
            const { rows, minus, quotient } = division(all, by, steps);
            if (hide[0] === 'q') {
                quotient[Number(hide.slice(1))] = '?';
            }
            const lines = Math.max(2, rows.length);
            const pitch = Math.min(96, 290 / lines);
            const size = Math.min(74, Math.round(pitch * 1.14));
            const cw = size * 0.72;
            const tall = Math.min(size * 1.12, pitch - 4);
            const digits = String(all).length;
            const right = Math.max(String(by).length, String(Math.floor(all / by)).length) * cw;
            const width = (digits + 1) * cw + 28 + right;
            const x = 240 - width / 2;
            const column = (i) => x + (i + 1.5) * cw;
            const bar = x + (digits + 1) * cw + 12;
            const top = 150 - (lines * pitch) / 2;
            const middle = (row) => top + (row + 0.5) * pitch;
            const red = hide[0] === 'q' ? '' : hide;
            const numbers = rows.map(({ value, end, name }, row) => {
                const first = end - value.length + 1;
                return slot(name, name === red
                    ? hidden((column(first) + column(end)) / 2, middle(row), value.length * cw - 6, tall, size)
                    : [...value].map((digit, i) => text(column(first + i), middle(row), digit, size)).join(''));
            }).join('');
            const signs = minus.map(({ row, from, to }) => line(`M${column(from) - cw} ${middle(row)}h${cw * 0.34}`, INK, 4)
                + line(`M${column(from) - cw * 0.5} ${top + (row + 1) * pitch}H${column(to) + cw * 0.5}`, INK, 3.5)).join('');
            const place = (i) => bar + 16 + (i + 0.5) * cw;
            const divisor = [...String(by)].map((digit, i) => text(place(i), middle(0), digit, size)).join('');
            const answer = quotient.map((digit, i) => slot(`q${i}`, digit === '?' ? hidden(place(i), middle(1), cw, tall, size) : text(place(i), middle(1), digit, size))).join('');
            return box(x - 20, 6, width + 40, 288, '#fff') + line(`M${bar} ${top + 4}V${top + 2 * pitch - 4}M${bar} ${top + pitch}H${bar + 24 + right}`, INK, 4) + numbers + signs + divisor + answer;
        },
    };
};
