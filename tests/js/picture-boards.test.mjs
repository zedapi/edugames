import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, it } from 'node:test';
import { BOARDS } from '../../scripts/picture-sets/boards.mjs';

const WORDS = { daftar: 'notebook', kitob: 'book', koptok: 'ball', sumka: 'bag', qalam: 'pencil', olma: 'apple', banan: 'banana', pitsa: 'pizza' };
const FIGURES = { 5: 'Beshburchak', 6: 'Oltiburchak', 8: 'Sakkizburchak' };
const WORD_ONLY = { rhombus: 'Romb', trapezium: 'Trapetsiya' };

const money = (n) => `${n.toLocaleString('en-US').replaceAll(',', '\u00a0')} so'm`;
const add = (list) => list.reduce((all, n) => all + n, 0);
const grams = (label) => Number.parseInt(label, 10) * (label.endsWith('kg') ? 1000 : 1);
const lowest = (top, bottom) => {
    for (let k = bottom; k > 1; k -= 1) {
        if (top % k === 0 && bottom % k === 0) {
            return `${top / k}/${bottom / k}`;
        }
    }
    return `${top}/${bottom}`;
};
const mentioned = (prompt) => Object.keys(WORDS)
    .map((word) => [prompt.toLowerCase().indexOf(word), WORDS[word]])
    .filter(([place]) => place >= 0)
    .sort(([a], [b]) => a - b)
    .map(([, thing]) => thing);
const duration = (minutes) => {
    const [hours, rest] = [(minutes - (minutes % 60)) / 60, minutes % 60];
    return [hours > 0 ? `${hours} soat` : '', rest > 0 ? `${rest} daqiqa` : ''].join(' ').trim();
};
const shift = (prompt) => {
    const hours = /yarim soat/.test(prompt) ? 0.5 : /bir soat/.test(prompt) ? 1 : Number(prompt.match(/(\d+) soat/)?.[1] ?? 0);
    const minutes = Number(prompt.match(/(\d+) daqiqa/)?.[1] ?? 0);
    return (hours * 60 + minutes) * (/oldin|hozir tugadi|shu vaqtda yetib keldi/.test(prompt) ? -1 : 1);
};
const value = (side, unknown) => add(side.replaceAll('−', '+ -').split('+').map((term) => {
    const [first, ...rest] = term.trim().replace(/^- /, '-').split(/ (?=[×÷])/);
    const read = (text) => {
        const sign = text.startsWith('-') ? -1 : 1;
        const bare = text.replace('-', '').trim();
        return sign * (bare === '?' ? unknown : /g$/.test(bare) ? grams(bare) : Number(bare));
    };
    return rest.reduce((all, step) => (step[0] === '×' ? all * read(step.slice(2)) : all / read(step.slice(2))), read(first));
}));

const outlinePoints = (width, height, topWidth, rightHeight) => [[0, 0], [topWidth, 0], [topWidth, height - rightHeight], [width, height - rightHeight], [width, height], [0, height]];
const pairs = (points) => points.map((point, i) => [point, points[(i + 1) % points.length]]);

const SOLVERS = {
    purse([items, notes], prompt) {
        assert.deepEqual(mentioned(prompt), items.map(([name]) => name), prompt);
        const prices = items.map(([, price]) => price);
        if (notes.length === 0) {
            return money(/ko'p\?$/.test(prompt) ? prices[0] - add(prices.slice(1)) : add(prices));
        }
        const rest = add(notes) - add(prices);
        if (/yetadimi/.test(prompt)) {
            return rest >= 0 ? `Ha, ${money(rest)} ortadi` : `Yo'q, ${money(Math.abs(rest))} yetmaydi`;
        }
        assert.ok(rest > 0, prompt);
        return money(rest);
    },
    prices([one, first, two, second], prompt) {
        const cost = { [one]: first, [two]: second };
        const [left, right] = mentioned(prompt);
        assert.deepEqual([left, right].sort(), [one, two].sort(), prompt);
        const difference = cost[left] - cost[right];
        if (/arzon|qimmat/.test(prompt)) {
            assert.equal(difference < 0, /arzon/.test(prompt), prompt);
            return money(Math.abs(difference));
        }
        return money(first + second);
    },
    many([name, n, price, kind], prompt) {
        assert.deepEqual(mentioned(prompt), [name], prompt);
        return money(kind === 'all' ? price / n : price * n);
    },
    bundles: ([list]) => money(add(list.map(([, n, price]) => n * price))),
    clock([hours, minutes], prompt) {
        const total = (((hours * 60 + minutes + shift(prompt)) % 720) + 720) % 720;
        return `${Math.floor(total / 60) || 12}:${String(total % 60).padStart(2, '0')}`;
    },
    clocks: ([[from, to]]) => duration(to[0] * 60 + to[1] - (from[0] * 60 + from[1])),
    digital([times], prompt) {
        if (times.length === 2) {
            return SOLVERS.clocks([times], prompt);
        }
        const [[hours, minutes]] = times;
        const total = hours * 60 + minutes + shift(prompt);
        const shown = Math.floor(total / 60);
        return `${/Milli soat/.test(prompt) ? shown - 12 : shown}:${String(total % 60).padStart(2, '0')}`;
    },
    sector: ([number]) => `${(60 / 12) * number} daqiqa`,
    regular: ([sides]) => FIGURES[sides],
    triangle([sides], prompt) {
        if (/perimetr/i.test(prompt)) {
            return `${add(sides)} sm`;
        }
        return { 1: 'Teng tomonli uchburchak', 2: 'Teng yonli uchburchak', 3: 'Turli tomonli uchburchak' }[new Set(sides).size];
    },
    rect([, , across, up, inside], prompt) {
        const known = [across, up].filter((label) => /^\d/.test(label)).map((label) => Number.parseInt(label, 10));
        if (inside) {
            const given = Number(inside.match(/\d+/)[0]);
            return `${inside.startsWith('P') ? given / 4 : given / known[0]} sm`;
        }
        const [a, b = a] = known;
        assert.equal(known.length === 1, /^Kvadrat/.test(prompt), prompt);
        return /perimetr/i.test(prompt) ? `${a + b + a + b} sm` : `${a * b} sm²`;
    },
    corner: ([{ width, height, top, right }]) => `${add(pairs(outlinePoints(width, height, top, right)).map(([[a, b], [c, d]]) => Math.abs(a - c) + Math.abs(b - d)))} sm`,
    hole: ([{ width, height, cut: [w, h] }]) => `${Math.abs(add(pairs(outlinePoints(width, height, width - w, height - h)).map(([[a, b], [c, d]]) => a * d - c * b))) / 2} sm²`,
    angle([whole, known], prompt) {
        assert.equal(whole, /^Yoyiq/.test(prompt) ? 180 : 90, prompt);
        return `${whole - known}°`;
    },
    corners: ([one, two]) => `${180 - (one + two)}°`,
    cells([rows], prompt) {
        const marks = rows.join('');
        if (/yuza/.test(prompt)) {
            return `${(2 * marks.split('#').length - 2 + marks.replace(/[#.]/g, '').length) / 2} sm²`;
        }
        const columns = [...rows[0]].map((_, x) => rows.map((row) => row[x]).join(''));
        const joined = add([...rows, ...columns].map((run) => run.match(/#(?=#)/g)?.length ?? 0));
        return `${4 * (marks.split('#').length - 1) - 2 * joined} sm`;
    },
    strip([n, painted, gone], prompt) {
        const top = painted - gone;
        assert.equal(gone > 0, /X belgili/.test(prompt), prompt);
        return /qisqartiring/.test(prompt) ? lowest(top, n) : `${top}/${n}`;
    },
    strips([list, sign], prompt) {
        const size = ([top, bottom]) => top / bottom;
        const sorted = [...list].sort((a, b) => a[0] * b[1] - b[0] * a[1]);
        if (list.length === 1) {
            const [[painted, n]] = list;
            return /bo'yalmagan/.test(prompt) ? `${n - painted}/${n}` : `${painted}/${n}`;
        }
        if (sign === '') {
            assert.equal(new Set(list.map(size)).size, list.length, prompt);
            return (/ko'proq/.test(prompt) ? sorted.slice(-1) : /kamroq/.test(prompt) ? sorted.slice(0, 1) : sorted).map((f) => f.join('/')).join(', ');
        }
        const common = list[0][1] * list[1][1];
        const answer = lowest(Math.round((size(list[0]) + (sign === '−' ? -1 : 1) * size(list[1])) * common), common);
        assert.equal(/ayir/.test(prompt), sign === '−', prompt);
        const denominators = list.map(([, bottom]) => bottom);
        const usual = denominators[0] === denominators[1] ? denominators[0] : Array.from({ length: common }, (_, i) => i + 1).find((n) => denominators.every((bottom) => n % bottom === 0));
        assert.equal(answer.endsWith(`/${usual}`), !/qisqartiring/.test(prompt), `${prompt} must say that ${answer} is reduced`);
        return answer;
    },
    discs: (args, prompt) => SOLVERS.strips(args, prompt),
    mixed([one, a, , b], prompt) {
        assert.equal(mentioned(prompt)[0], one, prompt);
        return `${a}/${a + b}`;
    },
    grid([name, lines, each], prompt) {
        assert.deepEqual(mentioned(prompt), [name], prompt);
        const [, top, bottom] = prompt.match(/(\d)\/(\d)/).map(Number);
        return `${(lines * each * top) / bottom} ta`;
    },
    ribbon: ([n, painted, label, which]) => `${which === 'all' ? (Number.parseInt(label, 10) * painted) / n : (Number.parseInt(label, 10) * n) / painted} m`,
    balance([left, right]) {
        const fits = Array.from({ length: 1001 }, (_, n) => n).filter((n) => value(left, n) === value(right, n));
        assert.equal(fits.length, 1, `${left} = ${right}`);
        return `${fits[0]}${/g/.test(left + right) ? ' g' : ''}`;
    },
    weigh([name, n, label, extra], prompt) {
        assert.equal(mentioned(prompt)[0], name, prompt);
        return `${(grams(label) - (extra ? grams(extra) : 0)) / n} g`;
    },
    stones([list, whole]) {
        const known = add(list.filter((label) => label !== '?').map(grams));
        return `${whole ? grams(whole) - known : known} g`;
    },
    need([name, n, each, small, whole], prompt) {
        assert.equal(mentioned(prompt)[0], name, prompt);
        const target = whole ? grams(whole) : each * n;
        const start = small && whole ? each * n : 0;
        const fits = Array.from({ length: 30 }, (_, k) => k).filter((k) => start + k * (small || each) === target);
        assert.equal(fits.length, 1, prompt);
        return `${fits[0]} ta`;
    },
    chart([bars], prompt) {
        const by = Object.fromEntries(bars);
        const sizes = Object.values(by);
        const people = Object.keys(by).filter((name) => prompt.includes(name)).sort((a, b) => prompt.indexOf(a) - prompt.indexOf(b));
        const answer = /Hamma ustun/.test(prompt) ? add(sizes)
            : /eng kamidan/.test(prompt) ? Math.max(...sizes) - Math.min(...sizes)
                : /Eng ko'p sotilgan/.test(prompt) ? Math.max(...sizes)
                    : /Payshanba .* dushanbadagidan/.test(prompt) ? by.Pa - by.Du
                        : people.length === 3 ? by[people[0]] + by[people[1]] - by[people[2]]
                            : people.length === 2 ? by[people[0]] - by[people[1]]
                                : by[mentioned(prompt)[0]];
        assert.ok(answer > 0, prompt);
        return `${answer} ${/ball/.test(prompt) ? 'ball' : 'ta'}`;
    },
    table([[heads, ...rows]], prompt) {
        const row = Object.fromEntries(rows.map(([name, ...cells]) => [name, cells]));
        if (heads.includes('Narxi')) {
            return money(add(rows.map(([, n, price]) => n * Number(price.replace(/\D/g, '')))));
        }
        if (row.Jami) {
            return `${row.Jami[0] - add(rows.filter(([name, n]) => name !== 'Jami' && n !== '?').map(([, n]) => n))} ta`;
        }
        const asked = Object.keys(row).filter((name) => prompt.includes(name));
        return `${add(asked.flatMap((name) => row[name]))} ${/nafar/.test(prompt) ? 'nafar' : 'ta'}`;
    },
    numbers([list], prompt) {
        const rule = /ikki marta/.test(prompt) ? (seen) => seen.at(-1) * 2
            : /har safar 2 ga/.test(prompt) ? (seen) => seen.at(-1) + (seen.at(-1) - seen.at(-2)) + 2
                : (seen) => seen.at(-1) + (seen[1] - seen[0]);
        const full = list.slice(0, 2);
        while (full.length < list.length) {
            full.push(rule(full));
        }
        list.forEach((n, i) => assert.ok(n === '?' || n === full[i], prompt));
        return String(full[list.indexOf('?')]);
    },
    cycle([names, count]) {
        const name = Array.from({ length: count + 1 }, (_, i) => names[i % names.length]).at(-1);
        return name[0].toUpperCase() + name.slice(1);
    },
    growth([kind, list], prompt) {
        const asked = Number(prompt.match(/(\d+)(?:-rasmda| ta kvadratga)/)[1]);
        if (kind === 'dots') {
            assert.equal(list[1] - list[0], list[2] - list[1]);
            return `${list[0] + (asked - 1) * (list[1] - list[0])} ta`;
        }
        if (kind === 'squares') {
            return `${add(Array.from({ length: asked }, () => asked))} ta`;
        }
        const sticks = new Set(Array.from({ length: asked }, (_, i) => [`top${i}`, `bottom${i}`, `side${i}`, `side${i + 1}`]).flat());
        return `${sticks.size} ta`;
    },
};

const spoken = (prompt) => {
    const [, hours, minutes] = prompt.match(/^(\d+) soat (\d+) daqiqa jami/) ?? [];
    if (hours) {
        return `${hours * 60 + Number(minutes)} daqiqa`;
    }
    if (/^\d+ daqiqa necha soat/.test(prompt)) {
        return duration(Number.parseInt(prompt, 10));
    }
    return { 'Bir soatda necha daqiqa bor?': '60 daqiqa', '1 kilogrammda necha gramm bor?': '1\u00a0000 g' }[prompt];
};

const printed = ([kind, ...args]) => (kind === 'chart'
    ? args[0].map(([name]) => name).concat(Array.from({ length: 1 + Math.ceil(Math.max(...args[0].map(([, n]) => n)) / args[2]) }, (_, i) => i * args[2]))
    : ['strip', 'strips', 'discs', 'cells', 'growth', 'clock', 'clocks', 'sector', 'cycle', 'mixed', 'grid', 'regular'].includes(kind) ? []
        : args.slice({ rect: 2, angle: 1 }[kind] ?? 0).flat(3).flatMap((part) => (part !== null && typeof part === 'object' ? Object.values(part).flat() : [part]))).map(String);

describe('picture boards', () => {
    it('answers every question as its picture and its text say', () => {
        let computed = 0;
        let words = 0;
        const mismatches = [];

        for (const board of BOARDS) {
            const set = JSON.parse(readFileSync(resolve(`database/official-sets/uz/${board.source}.json`), 'utf8'));
            const drawn = Object.values(board.categories).flat();

            assert.equal(set.questions.length, 20);
            assert.ok(set.questions.filter(({ image }) => image).length >= 14, board.source);

            set.questions.forEach(({ prompt, answer, image }, i) => {
                const { scene } = drawn[i];
                const text = prompt.replaceAll('\u00a0', ' ');

                assert.equal(Boolean(image), Boolean(scene), prompt);
                assert.ok(prompt.length <= 110 && answer.length <= 60, prompt);

                if (scene && WORD_ONLY[scene[0]]) {
                    words += 1;
                    assert.equal(answer, WORD_ONLY[scene[0]]);
                    return;
                }

                const expected = scene ? SOLVERS[scene[0]](scene.slice(1), text) : spoken(text);
                computed += 1;

                if (expected !== answer) {
                    mismatches.push(`${board.source}: ${prompt} ${answer} instead of ${expected}`);
                }
                if (scene) {
                    const number = answer.replace(/\D+$/, '').replaceAll('\u00a0', '');
                    assert.ok(number === '' || !printed(scene).map((part) => part.replaceAll('\u00a0', '').replace(/ ?(sm²?|k?g|m)$/, '')).includes(number), `${prompt} the picture prints ${answer}`);
                }
            });
        }

        assert.deepEqual(mismatches, []);
        assert.deepEqual([computed, words], [118, 2]);
    });
});
