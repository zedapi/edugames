import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { boxOf, markupOf, reachOf, touchOf } from '../../../resources/js/lessons/scenes/shapes.js';
import { shown as shownIn } from '../../../resources/js/lessons/scenes/notation.js';
import { MOST_ACTIONS, choicesOf, numeral, phrase, walkThrough } from '../../../resources/js/lessons/scenes/support.js';
import { TOOLS } from '../../../resources/js/lessons/scenes/tools/index.js';
import { sceneWords } from './support/words.mjs';

const LOCALES = ['uz', 'en', 'ru', 'de', 'es'];
const WORDS = Object.fromEntries(LOCALES.map((locale) => [locale, sceneWords(locale)]));
const SCHOOL = { soat: 'h' };
const SIGNS = {
    uz: { times: '·', divide: ':', times_first: false, units: {} },
    en: { times: '×', divide: '÷', times_first: true, units: SCHOOL },
    ru: { times: '·', divide: ':', times_first: false, units: { mm: 'мм', cm: 'см', dm: 'дм', m: 'м', km: 'км', g: 'г', kg: 'кг', min: 'мин', soat: 'ч', 'mm²': 'мм²', 'cm²': 'см²', 'dm²': 'дм²', 'm²': 'м²' } },
    de: { times: '·', divide: ':', times_first: true, units: SCHOOL },
    es: { times: '×', divide: '÷', times_first: true, units: SCHOOL },
};
const INLANGUAGE = Object.fromEntries(LOCALES.map((locale) => [locale, { ...WORDS[locale], signs: SIGNS[locale] }]));
const PIECES = ['counter', 'solid', 'bar', 'thing'];
const WRITING = ['text', 'pill'];
const ROUNDING = 0.6;
const numbers = (from, till, step = 1) => Array.from({ length: Math.floor((till - from) / step) + 1 }, (_, index) => from + index * step);
const overlap = (a, b, slack = ROUNDING) => a[0] < b[2] - slack && b[0] < a[2] - slack && a[1] < b[3] - slack && b[1] < a[3] - slack;
const pairs = (list) => list.flatMap((first, index) => list.slice(index + 1).map((second) => [first, second]));
const touching = (a, b) => (a.shape === 'counter' && b.shape === 'counter' ? Math.hypot(a.x - b.x, a.y - b.y) < (a.w + b.w) / 2 - ROUNDING : overlap(boxOf(a), boxOf(b)));
const frozen = (value) => {
    if (value !== null && typeof value === 'object') {
        Object.values(value).forEach(frozen);
        Object.freeze(value);
    }

    return value;
};

const frames = [
    ...numbers(1, 20).map((a) => ({ a })),
    ...numbers(1, 19).flatMap((a) => numbers(1, Math.min(10, 20 - a)).map((b) => ({ a, b, sign: '+' }))),
    ...numbers(1, 20).flatMap((a) => numbers(1, Math.min(10, a)).flatMap((b) => [{ a, b, sign: '−' }, ...(a > 10 ? [{ a, b, sign: '−', way: 'parts' }, { a, b, sign: '−', way: 'ten' }] : [])])),
].map((scene) => ({ type: 'frame', ...scene }));

const values = [1, 7, 9, 10, 11, 19, 20, 38, 45, 50, 55, 89, 90, 99, 100, 101, 109, 110, 190, 199, 205, 300, 302, 345, 400, 456, 499, 500, 505, 555, 600, 678, 700, 789, 899, 900, 909, 990, 998, 999];
const blocks = [
    ...values.map((a) => ({ a })),
    ...values.flatMap((a) => values.filter((b) => a + b <= 999).map((b) => ({ a, b, sign: '+' }))),
    ...values.flatMap((a) => values.filter((b) => b <= a).map((b) => ({ a, b, sign: '−' }))),
].map((scene) => ({ type: 'blocks', ...scene }));
const twoDigits = numbers(1, 99).flatMap((a) => numbers(1, 99).flatMap((b) => [{ type: 'blocks', a, b, sign: '+' }, ...(b <= a ? [{ type: 'blocks', a, b, sign: '−' }] : [])]));

const LINES = [[0, 10, 1, 1], [0, 20, 1, 5], [0, 20, 1, 1], [0, 30, 1, 10], [0, 40, 1, 10], [20, 60, 1, 10], [0, 100, 5, 10], [0, 100, 10, 10], [0, 100, 10, 50], [0, 1000, 50, 100], [0, 1000, 100, 100], [300, 700, 10, 100], [0, 10000, 1000, 1000], [0, 80000, 10000, 20000]];
const WALKS = [[1], [2, 3], [5, -2], [3, -1, -1], [2, 2, 2, 2], [1, 1, 1, 1, 1, 1, 1, 1], [4, -3, 4, -3], [10, -1, -1, -1], [-1, 3]];
const lines = LINES.flatMap(([min, max, tick, label]) => WALKS.flatMap((walk) => [0, 1, 4, 9, 17].flatMap((first) => {
    const jumps = walk.map((step) => step * tick);
    let here = min + first * tick;
    const inside = [0, ...jumps].every((jump) => (here += jump) >= min && here <= max);

    return inside ? [{ type: 'line', min, max, tick, label, from: min + first * tick, jumps }, { type: 'line', min, max, tick, label, from: min + first * tick, jumps, unit: 'sekund' }] : [];
})));

const NAMES = ['Oy', 'Olmaxonoy', 'Mahbubaxonim'];
const LONG = NAMES.map(() => 'Mahbubaxonim');
const bars = [
    ...[[12, 8], [1, 19], [300, 3], [45, 45], [5, 7, 3], [1, 1, 98], [2500, 800, 1700], [99999, 1]].flatMap((known) => [NAMES, LONG].map((names) => ({ model: 'parts', known, ask: 'whole', names: names.slice(0, known.length) }))),
    ...[[[12], 20], [[1], 100], [[99], 100], [[7, 5], 20], [[40, 59], 100], [[1, 1], 1000]].map(([known, whole]) => ({ model: 'parts', known, whole, ask: 'part', names: NAMES.slice(0, known.length + 1) })),
    ...[[12, 3], [3, 12], [5, 5], [100, 1], [1, 100], [4500, 1250], [99999, 99999]].flatMap(([a, by]) => ['second', 'both'].map((ask) => ({ model: 'more', a, by, ask, names: NAMES.slice(1) }))),
    ...[[12, 20], [20, 12], [1, 2], [99, 100], [5000, 12]].map(([a, b]) => ({ model: 'more', a, b, ask: 'by', names: NAMES.slice(0, 2) })),
    ...[[1, 2], [2, 2], [4, 3], [5, 10], [125, 8], [9999, 10]].flatMap(([one, times]) => ['second', 'both'].map((ask) => ({ model: 'times', one, times, ask, names: NAMES.slice(1) }))),
].map((scene) => ({ type: 'bar', ...scene }));

const everyBar = [
    ...bars,
    ...numbers(1, 30).flatMap((a) => numbers(1, 30).flatMap((b) => [
        { model: 'parts', known: [a, b], ask: 'whole' },
        { model: 'parts', known: [a], whole: a + b, ask: 'part' },
        ...numbers(1, 30, 7).flatMap((d) => [{ model: 'parts', known: [a, b, d], ask: 'whole' }, { model: 'parts', known: [a, b], whole: a + b + d, ask: 'part' }]),
        { model: 'more', a, by: b, ask: 'second' },
        { model: 'more', a, by: b, ask: 'both' },
        ...(a === b ? [] : [{ model: 'more', a, b, ask: 'by' }]),
        ...(b >= 2 && b <= 10 ? [{ model: 'times', one: a, times: b, ask: 'second' }, { model: 'times', one: a, times: b, ask: 'both' }] : []),
    ])).map((scene) => ({ type: 'bar', names: ['A', 'B', 'D'], ...scene })),
];

const shares = numbers(2, 6).flatMap((plates) => numbers(2, 9).filter((each) => plates * each <= 36).flatMap((each) => ['apple', 'flower', 'walnut', 'candy'].map((item) => ({ type: 'share', total: plates * each, plates, item }))));
const rulers = numbers(6, 12).flatMap((max) => numbers(0, 10).flatMap((from) => numbers(from + 2, Math.min(max, from + 10)).flatMap((to) => ['zero', 'count'].filter((way) => way === 'count' || from > 0).map((way) => ({ type: 'ruler', from, to, max, way })))));
const WEIGHTS = [[1], [5], [9], [20], [8, 3], [10, 10], [19, 1], [1, 1], [6, 7, 7], [1, 1, 18], [10, 5, 5], [2, 1, 1]];
const total = (list) => list.reduce((sum, value) => sum + value, 0);
const scales = WEIGHTS.flatMap((one) => [
    ...WEIGHTS.map((other) => ({ left: one, right: other })),
    ...[[], [1], [7], [3, 4], [9, 9], [1, 10]].flatMap((known) => {
        const missing = total(one) - total(known);

        return missing < 1 || missing > 10 ? [] : [{ left: one, right: [...known, 'x'] }, { left: ['x', ...known], right: one }];
    }),
]).map((scene) => ({ type: 'scale', ...scene }));
const times = numbers(0, 715, 5).map((time) => `${Math.floor(time / 60) || 12}:${String(time % 60).padStart(2, '0')}`);
const clocks = times.flatMap((from, index) => [{ from }, ...[1, 2, 6, 9, 11, 12, 13, 24, 35, 36].filter((_, order) => (index + order) % 4 === 0).map((later) => ({ from, to: times[(index + later) % times.length] }))]).map((scene) => ({ type: 'clock', ...scene }));
const placed = ['kg g', 'km m', 't kg'].flatMap((units) => [1, 3, 9].flatMap((big) => [0, 1, 5, 10, 50, 55, 100, 105, 400, 450, 505, 999].map((small) => ({ type: 'places', big, small, units }))));

const SHAPES = ['strip', 'circle'];
const PIECES_IN = [2, 3, 4, 5, 7, 8, 11, 12];
const parts = SHAPES.flatMap((shape) => [
    ...numbers(2, 12).flatMap((n) => [
        ...numbers(1, n).map((k) => ({ rows: [{ n, k }], ask: 'shade' })),
        ...numbers(1, Math.min(9, Math.floor(36 / n))).flatMap((each) => [1, n - 1, n].map((k) => ({ rows: [{ n, k }], ask: 'shade', of: each * n }))),
        ...numbers(0, n - 1).flatMap((k) => [1, n - k].map((more) => ({ rows: [{ n, k, more }], ask: 'add' }))),
        ...numbers(1, n).flatMap((k) => [1, k].map((less) => ({ rows: [{ n, k, less }], ask: 'take' }))),
    ]),
    ...PIECES_IN.flatMap((n) => PIECES_IN.flatMap((m) => [[1, 1], [n, m], [0, 1], [n - 1, m - 1]].map(([k, l]) => ({ rows: [{ n, k }, { n: m, k: l }], ask: 'compare' })))),
    ...[[2, 4, 8], [3, 12, 12], [12, 12, 12]].flatMap((row) => [1, 2].map((k) => ({ rows: row.map((n) => ({ n, k })), ask: 'shade' }))),
    { rows: [{ n: 2, k: 1 }, { n: 12, k: 11 }], ask: 'shade' },
].map((scene) => ({ type: 'parts', shape, ...scene })));
const everyPart = numbers(2, 12).flatMap((n) => numbers(0, n).flatMap((k) => [
    ...numbers(1, n - k).map((more) => ({ rows: [{ n, k, more }], ask: 'add' })),
    ...numbers(1, k).map((less) => ({ rows: [{ n, k, less }], ask: 'take' })),
    ...(k === 0 ? [] : numbers(1, Math.min(9, Math.floor(36 / n))).map((each) => ({ rows: [{ n, k }], ask: 'shade', of: each * n }))),
    ...numbers(2, 12).flatMap((m) => numbers(0, m).map((l) => ({ rows: [{ n, k }, { n: m, k: l }], ask: 'compare' }))),
])).map((scene) => ({ type: 'parts', shape: 'strip', ...scene }));

const decimals = [...numbers(1, 9).map((tenth) => `0,${tenth}`), ...numbers(1, 99).map((cell) => `0,${String(cell).padStart(2, '0')}`)];
const someDecimals = ['0,1', '0,3', '0,9', '0,01', '0,09', '0,10', '0,25', '0,30', '0,89', '0,99'];
const hundreds = [...decimals.map((a) => ({ a })), ...someDecimals.flatMap((a) => someDecimals.map((b) => ({ a, b })))].map((scene) => ({ type: 'hundred', ...scene }));
const everyHundred = decimals.flatMap((a) => decimals.map((b) => ({ type: 'hundred', a, b })));

const grids = numbers(1, 12).flatMap((w) => numbers(1, 10).flatMap((h) => ['area', 'around'].flatMap((show) => [{}, { unit: 'dm' }].map((more) => ({ type: 'grid', w, h, show, ...more })))));

const divisions = [10, 11, 17, 99, 100, 101, 109, 110, 123, 306, 412, 420, 809, 824, 900, 999, 1000, 1001, 1008, 2016, 3600, 5005, 7007, 8191, 9000, 9009, 9801, 9999]
    .flatMap((a) => numbers(2, 9).map((b) => ({ type: 'division', a, b })));
const everyDivision = numbers(10, 9999, 7).flatMap((a) => numbers(2, 9).map((b) => ({ type: 'division', a, b })));

const rounds = [
    ...numbers(11, 99).map((n) => [n, 10]),
    ...[101, 105, 994, 999, 1005, 9999, 10001, 99994, 99999].map((n) => [n, 10]),
    ...[11, 50, 99, 101, 149, 150, 151, 430, 682, 699, 950, 999, 9999, 10050, 99901, 99999].map((n) => [n, 100]),
    ...[11, 499, 500, 501, 999, 1001, 1499, 1500, 9999, 36500, 36499, 98001, 99500, 99999].map((n) => [n, 1000]),
].filter(([n, to]) => n % to !== 0).map(([n, to]) => ({ type: 'round', n, to }));

const PART_TWO = ['parts', 'hundred', 'grid', 'division', 'round'];
const SCENES = { frame: frames, blocks, line: lines, bar: bars, share: shares, ruler: rulers, scale: scales, clock: clocks, places: placed, parts, hundred: hundreds, grid: grids, division: divisions, round: rounds };
const WALKED = { blocks: twoDigits, parts: everyPart, hundred: everyHundred, division: everyDivision };

function checkView(scene, state, narrow, words) {
    const name = `${JSON.stringify(scene)} ${JSON.stringify(state)} ${narrow ? 'narrow' : 'wide'}`;
    const { width, height, parts, choices } = TOOLS[scene.type].view(scene, state, narrow, words);
    assert.equal(width, narrow ? 600 : 1200, name);
    assert.ok(height > 200 && height <= (narrow ? 1100 : 760), `${name}: is ${height} high`);
    assert.equal(new Set(parts.map(({ key }) => key)).size, parts.length, `${name}: a key stands twice`);

    parts.forEach((part) => {
        const [left, top, right, bottom] = part.press || part.grab ? touchOf(part) : reachOf(part);
        assert.ok(left >= -ROUNDING && top >= -ROUNDING && right <= width + ROUNDING && bottom <= height + ROUNDING, `${name}: ${part.key} leaves the view (${[left, top, right, bottom].map(Math.round)} of ${width} x ${Math.round(height)})`);
        assert.ok([part.x, part.y, part.w, part.h].every(Number.isFinite), `${name}: ${part.key} has no place`);
        const markup = markupOf(part.word ? { ...part, text: 'a' } : part);
        assert.ok(!/NaN|undefined/.test(markup), `${name}: ${part.key}: ${markup}`);

        if (part.press && !part.aside) {
            WORDS.uz && phrase(WORDS.uz, ...part.name);
        }

        if (narrow && part.press && !part.aside) {
            assert.ok(touchOf(part)[2] - touchOf(part)[0] >= 100 && touchOf(part)[3] - touchOf(part)[1] >= 100, `${name}: ${part.key} is too small to press`);
        }
    });

    const pieces = parts.filter(({ shape, tone, w, u }) => PIECES.includes(shape) && tone !== 'seat' && !(shape === 'solid' && w === u * 10));
    pairs(pieces.filter(({ key }) => !key.startsWith('store-') && key !== 'ball')).forEach(([a, b]) => assert.ok(!touching(a, b) || (a.shape === 'solid' && state.opening !== undefined), `${name}: ${a.key} lies on ${b.key}`));
    const written = parts.filter(({ shape }) => WRITING.includes(shape));
    pairs(written).forEach(([a, b]) => assert.ok(!overlap(boxOf(a), boxOf(b)), `${name}: ${a.key} is written on ${b.key}`));

    if (PART_TWO.includes(scene.type)) {
        written.filter(({ text }) => text !== '').map((part) => ({ ...part, size: part.size * (/\d\/\d/.test(part.text) ? 0.85 : 1) })).forEach((part) => assert.ok(narrow ? part.size >= 36 : part.size * Math.min(300 / height, 0.7) >= 30, `${name}: ${part.key} is written too small, ${part.size} in ${height}`));
    }

    written.forEach((text) => pieces.filter(({ key }) => key !== 'ball').forEach((piece) => assert.ok(!overlap(boxOf(text), reachOf(piece)), `${name}: ${text.key} is written on ${piece.key}`)));
    assert.ok(choices.length === 0 || (choices.length >= 2 && choices.length <= 10), name);
    assert.equal(new Set(choices.map(({ text, word }) => text ?? word)).size, choices.length, `${name}: a choice stands twice`);
}

function checkOrder(scene, before, after, narrow) {
    const keys = [before, after].map((state) => TOOLS[scene.type].view(scene, state, narrow).parts.map(({ key }) => key));
    const [first, second] = [keys[0].filter((key) => keys[1].includes(key)), keys[1].filter((key) => keys[0].includes(key))];
    assert.deepEqual(second, first, `${JSON.stringify(scene)}: the drawing order changes`);
}

for (const [type, scenes] of Object.entries(SCENES)) {
    describe(type, () => {
        const tool = TOOLS[type];

        it('reaches its end by its own next actions', () => {
            for (const scene of [...scenes, ...(WALKED[type] ?? [])]) {
                const states = walkThrough(tool, frozen(structuredClone(scene)));
                assert.ok(states.length > 1 && states.length <= MOST_ACTIONS + 1, JSON.stringify(scene));
                assert.equal(tool.next(scene, states.at(-1)), null);
                states.slice(0, -1).forEach((state) => assert.equal(tool.done(scene, state), false));
            }
        });

        it('draws every state inside its view, in both widths', () => {
            for (const scene of scenes) {
                const states = walkThrough(tool, scene);

                for (const narrow of [false, true]) {
                    const sizes = new Set();
                    states.forEach((state, index) => {
                        const passing = index === 0 || !tool.between ? [] : tool.between(scene, states[index - 1], state);
                        [...passing, state].forEach((each, order) => {
                            checkView(scene, each, narrow);
                            sizes.add(tool.view(scene, each, narrow).height);

                            if (index > 0) {
                                checkOrder(scene, order === 0 ? states[index - 1] : passing[order - 1], each, narrow);
                            }
                        });
                    });
                    assert.equal(sizes.size, 1, `${JSON.stringify(scene)}: the height changes`);
                }
            }
        });

        it('never changes what it is given and refuses wrong presses with a reason', () => {
            let refused = 0;

            for (const scene of scenes) {
                walkThrough(tool, scene).forEach((state) => {
                    frozen(state);
                    const { parts, choices, buttons } = tool.view(scene, state, false);
                    const actions = [...parts.filter(({ press }) => press).map(({ press }) => press), ...choices.map(({ action }) => action), ...buttons.map(({ action }) => action)];
                    const results = actions.map((action) => tool.act(scene, state, action));
                    results.forEach((outcome) => {
                        assert.ok(['right', 'wrong', 'free'].includes(outcome.result));

                        if (outcome.result === 'wrong') {
                            assert.equal(outcome.state, state, JSON.stringify(scene));
                        } else if (outcome.result === 'free' && outcome.state !== state) {
                            walkThrough(tool, scene, outcome.state);
                        }

                        if (outcome.result === 'wrong') {
                            refused += 1;
                            LOCALES.forEach((locale) => assert.doesNotMatch(phrase(WORDS[locale], ...outcome.reason), /(^|\s|«|“|„):\w/));
                        } else {
                            assert.equal(outcome.reason, null);
                        }
                    });

                    if (choices.length > 0) {
                        assert.equal(results.slice(-choices.length - buttons.length).filter(({ result }) => result === 'right').length, 1, `${JSON.stringify(scene)}: one choice must be right`);
                    }

                    if (!tool.done(scene, state)) {
                        assert.ok(results.some(({ result }) => result === 'right'), `${JSON.stringify(scene)}: nothing right can be pressed`);
                    } else {
                        assert.equal(actions.length, 0, `${JSON.stringify(scene)}: a finished scene is still pressed`);
                    }

                    LOCALES.forEach((locale) => {
                        const said = tool.told(scene, state, WORDS[locale]);
                        assert.ok(said.length > 5 && !/(^|\s|«|“|„):\w/.test(said), `${locale}: ${said}`);
                    });
                });
            }

            assert.ok(refused > 20, `${refused} wrong presses were met`);
        });
    });
}

describe('sentences', () => {
    it('puts a value in as it stands, whatever signs it holds', () => {
        const words = { lay: ':name has :count, :name_end stays', big: 'one :unit', unit: { kg: 'kilo' } };
        assert.equal(phrase(words, 'lay', { name: '$&:count', count: 0 }), '$&:count has 0, :name_end stays');
        assert.equal(phrase(words, 'big', { '@unit': 'unit.kg' }), 'one kilo');
    });
});

describe('choices', () => {
    const valueOf = (text) => Function(`return ${text.replaceAll('\u202f', '').replaceAll('−', '-').replaceAll('·', '*')};`)();
    const rows = (scene) => walkThrough(TOOLS[scene.type], scene).map((state) => TOOLS[scene.type].view(scene, state, false).choices).filter(({ length }) => length > 0);

    it('offers three different numbers, whatever the wrong ones are', () => {
        assert.deepEqual(choicesOf(4, [4, 4], 'a').sort(), [3, 4, 5]);
        assert.deepEqual(choicesOf(0, [0, 7, 7], 'a').sort(), [0, 1, 7]);
        assert.deepEqual(choicesOf(0, [], 'a').sort(), [0, 1, 2]);
        assert.deepEqual(choicesOf(50, [], 'a', { step: 10 }).sort(), [40, 50, 60]);
    });

    it('offers three landings on a line and three answers under bars', () => {
        for (const scene of [...lines, ...everyBar]) {
            const wanted = rows(scene).filter((row) => row[0].action.type !== 'calc');
            wanted.forEach((row) => assert.equal(new Set(row.map(({ action }) => action.value)).size, 3, JSON.stringify(scene)));
            assert.ok(wanted.length > 0);
        }
    });

    it('never offers a wrong calculation with the right answer', () => {
        for (const scene of everyBar) {
            const [row] = rows(scene);
            const right = TOOLS.bar.next(scene, { laid: [0, 1, 2, 3], calc: false, answer: false }).text;
            const same = row.filter(({ text }) => valueOf(text) === valueOf(right));
            assert.deepEqual(same.map(({ text }) => text), [right], JSON.stringify(scene));
            assert.ok(row.length >= 2, JSON.stringify(scene));
        }
    });
});

describe('share', () => {
    const scene = { type: 'share', total: 12, plates: 4, item: 'candy' };
    const { act, next, start, view } = TOOLS.share;
    const partsOf = (given, state, narrow, name) => view(given, state, narrow).parts.filter(({ key }) => key.startsWith(name));

    it('lets a plate have one thing in the first round and deals whole rounds after it', () => {
        const one = act(scene, start(scene), { type: 'give', plate: 2 }).state;
        assert.deepEqual(act(scene, one, { type: 'give', plate: 2 }).reason, ['share.plate_has_one', {}]);
        assert.equal(act(scene, one, { type: 'round' }).result, 'free');
        const first = [0, 1, 3].reduce((state, plate) => act(scene, state, { type: 'give', plate }).state, one);
        assert.deepEqual(view(scene, first, true).buttons.map(({ word }) => word), ['share.round']);
        assert.equal(act(scene, first, { type: 'round' }).state.moves.length, 8);
    });

    it('gives the thing that was dragged', () => {
        assert.deepEqual(act(scene, start(scene), { type: 'give', which: 5, plate: 1 }).state.moves, [[5, 1]]);
    });

    it('explains what is left after the first round and the number of plates', () => {
        const last = walkThrough(TOOLS.share, scene).at(-2);
        assert.deepEqual([8, 4, 2].map((value) => act(scene, last, { type: 'answer', value }).reason[0]), ['share.after_round', 'share.plate_number', 'share.plate_look']);
        assert.deepEqual(view(scene, last, false).choices.map(({ text }) => Number(text)).sort((a, b) => a - b), [3, 4, 8]);
        assert.equal(next(scene, last).value, 3);
    });

    it('keeps every thing on its own plate and all of it in one phone screen', () => {
        for (const given of shares) {
            const state = walkThrough(TOOLS.share, given).at(-1);

            for (const narrow of [false, true]) {
                const dishes = partsOf(given, state, narrow, 'plate-');
                state.moves.forEach(([which, plate]) => {
                    const { x, y, w } = partsOf(given, state, narrow, 'thing-').find(({ key }) => key === `thing-${which}`);
                    const dish = dishes[plate];
                    assert.ok(Math.hypot(x - dish.x, y - dish.y) + w * 0.45 <= dish.w * 0.52, `${JSON.stringify(given)}: a thing lies beside its plate`);
                    assert.ok(w >= (narrow ? 33 : 36), `${JSON.stringify(given)}: a thing is ${w} wide`);
                });
                assert.ok(view(given, state, narrow).height <= (narrow ? 680 : 430), JSON.stringify(given));
            }
        }
    });
});

describe('ruler', () => {
    const { act, start, view } = TOOLS.ruler;
    const partOf = (scene, state, narrow, name) => view(scene, state, narrow).parts.find(({ key }) => key === name);

    it('brings 0 to the pencil and leaves room between its numbers', () => {
        for (const scene of rulers) {
            const states = walkThrough(TOOLS.ruler, scene);

            for (const narrow of [false, true]) {
                states.forEach((state) => {
                    const [ruler, pencil] = ['ruler', 'pencil'].map((name) => partOf(scene, state, narrow, name));
                    const startsAt = (pencil.x - pencil.w / 2 - (ruler.x - ruler.w / 2 + ruler.zero)) / ruler.unit;
                    assert.ok(Math.abs(startsAt - (state.pushed ? 0 : scene.from)) < 0.001, `${JSON.stringify(scene)}: the pencil starts at ${startsAt}`);
                    assert.ok(Math.abs(pencil.w - (scene.to - scene.from) * ruler.unit) < 0.001);
                    const wide = ruler.size * (scene.max > 10 ? 1.34 : 1.01);
                    assert.ok(ruler.unit >= wide, `${JSON.stringify(scene)}: numbers stand ${ruler.unit} apart and are ${wide} wide`);
                });
            }
        }
    });

    it('takes a drag that ends near the right place only', () => {
        const scene = { type: 'ruler', from: 3, to: 7, max: 10, way: 'zero' };
        const push = (by) => act(scene, start(scene), { type: 'push', by, unit: 80 }).result;
        assert.deepEqual([240, 215, 120, -240].map(push), ['right', 'right', 'wrong', 'wrong']);
        const other = { ...scene, from: 8, to: 12, max: 12 };
        assert.equal(act(other, start(other), { type: 'push', by: -640, unit: 80 }).result, 'right');
    });

    it('is one pressed part on a phone and one for each gap on a wide screen', () => {
        const scene = { type: 'ruler', from: 2, to: 7, max: 10, way: 'count' };
        const pressed = (narrow) => view(scene, start(scene), narrow).parts.filter(({ press }) => press).length;
        assert.deepEqual([pressed(true), pressed(false)], [1, 5]);
    });

    it('knows the end, the marks and the old place of the pencil', () => {
        const reasons = (way) => {
            const scene = { type: 'ruler', from: 2, to: 7, max: 10, way };
            const last = walkThrough(TOOLS.ruler, scene).at(-2);

            return [7, 6, 4].map((value) => act(scene, last, { type: 'answer', value }).reason[0]);
        };
        assert.deepEqual(reasons('count'), ['ruler.end', 'ruler.marks', 'ruler.look']);
        assert.deepEqual(reasons('zero'), ['ruler.read', 'ruler.read', 'ruler.read']);
    });
});

describe('scale', () => {
    const { act, between, start, told, view } = TOOLS.scale;
    const partOf = (scene, state, name, narrow = false) => view(scene, state, narrow).parts.find(({ key }) => key === name);
    const line = (scene, state) => view(scene, state, false).parts.filter(({ key }) => /^(chip|plus|sign)/.test(key)).map(({ text }) => text).join(' ');

    it('leans to the heavier side, at most 12 degrees, and ends level', () => {
        for (const scene of scales) {
            const weigh = (side, put) => total(scene[side].map((value) => (value === 'x' ? put : value)));

            walkThrough(TOOLS.scale, scene).forEach((state) => {
                const difference = weigh('right', state.put ?? 0) - weigh('left', state.put ?? 0);
                const { turn } = partOf(scene, state, 'beam');
                assert.equal(Math.sign(turn), Math.sign(difference), JSON.stringify(scene));
                assert.ok(Math.abs(turn) <= 12);
                const [left, right] = ['pan-left', 'pan-right'].map((name) => partOf(scene, state, name).y);
                assert.equal(Math.sign(Math.round(right - left)), Math.sign(difference));
            });
        }
    });

    it('carries every cube over its pan', () => {
        for (const scene of scales) {
            for (const narrow of [false, true]) {
                const { parts } = view(scene, walkThrough(TOOLS.scale, scene).at(-1), narrow);
                parts.filter(({ key }) => key.startsWith('cube-')).forEach(({ key, x, w }) => {
                    const pan = parts.find((part) => part.key === `pan-${key.split('-')[1]}`);
                    assert.ok(Math.abs(x - pan.x) + w / 2 <= pan.w / 2, `${JSON.stringify(scene)}: ${key} hangs over`);
                });
            }
        }
    });

    it('writes what lies in the pans after each cube', () => {
        const scene = { type: 'scale', left: [8, 3], right: [7, 'x'] };
        const states = walkThrough(TOOLS.scale, scene);
        assert.deepEqual(states.map((state) => line(scene, state)), ['8 + 3 = 7 + ?', '8 + 3 > 7 + 1', '8 + 3 > 7 + 2', '8 + 3 > 7 + 3', '8 + 3 = 7 + 4']);
        assert.match(told(scene, states.at(-1), WORDS.uz), /8 \+ 3 = 7 \+ 4/);
        assert.deepEqual(act(scene, states[1], { type: 'put', side: 'left' }).reason, ['scale.left_heavy', {}]);
        const [landing] = between(scene, states[0], states[1]);
        assert.equal(partOf(scene, landing, 'beam').turn, partOf(scene, states[0], 'beam').turn);
    });

    it('asks for the sign when nothing is missing', () => {
        const scene = { type: 'scale', left: [4, 4], right: [9] };
        assert.deepEqual(view(scene, start(scene), true).choices.map(({ text }) => text), ['<', '=', '>']);
        assert.equal(act(scene, start(scene), { type: 'sign', value: '<' }).result, 'right');
        assert.deepEqual(act(scene, start(scene), { type: 'sign', value: '>' }).reason, ['scale.right_down', {}]);
    });
});

describe('clock', () => {
    const { act, next, start, view } = TOOLS.clock;
    const turnOf = (scene, state, name) => view(scene, state, false).parts.find(({ key }) => key === name).turn;
    const offered = (from) => view({ type: 'clock', from }, { answer: false }, false).choices.map(({ text }) => text);

    it('moves the hour hand with the minutes and both of them forward', () => {
        for (const scene of clocks) {
            const states = walkThrough(TOOLS.clock, scene);
            states.forEach((state, index) => {
                assert.equal(turnOf(scene, state, 'minute') / turnOf(scene, state, 'hour') || 12, 12);

                if (index > 0 && scene.to) {
                    assert.ok(turnOf(scene, state, 'minute') > turnOf(scene, states[index - 1], 'minute'));
                }
            });
            const shown = view(scene, states.at(-1), true).parts.find(({ key }) => key === 'now').text;
            assert.equal(shown, scene.to ?? scene.from);
        }
    });

    it('turns past 12 as past any other hour', () => {
        const scene = { type: 'clock', from: '11:50', to: '12:10' };
        const states = walkThrough(TOOLS.clock, scene);
        assert.deepEqual(states.map((state) => view(scene, state, false).parts.find(({ key }) => key === 'now').text), ['11:50', '11:55', '12:00', '12:05', '12:10']);
        assert.equal(walkThrough(TOOLS.clock, { type: 'clock', from: '12:30', to: '1:45' }).length, 1 + 1 + 3);
    });

    it('offers the hour that has not come and the exchanged hands', () => {
        assert.deepEqual(offered('8:30').sort(), ['6:40', '8:30', '9:30']);
        assert.deepEqual(offered('12:30').sort(), ['12:30', '1:30', '6:00'].sort());
        assert.equal(offered('12:00').length, 3);
        const scene = { type: 'clock', from: '8:30' };
        const say = (value) => act(scene, start(scene), { type: 'answer', value }).reason;
        assert.deepEqual([say(570), say(400)[0], say(515)[0]], [['clock.not_yet', { hour: 8, next: 9 }], 'clock.hands', 'clock.minutes']);
    });

    it('lets the class go past the time and come back', () => {
        const scene = { type: 'clock', from: '8:30', to: '9:15' };
        const past = act(scene, start(scene), { type: 'turn', by: 60 });
        assert.equal(past.result, 'free');
        assert.deepEqual(next(scene, past.state), { type: 'turn', by: -5 });
        assert.deepEqual(act(scene, past.state, { type: 'turn', by: 60 }).reason, ['clock.too_far', { to: '9:15' }]);
        assert.deepEqual(act(scene, start(scene), { type: 'turn', by: -5 }).reason, ['clock.forward', {}]);
    });

    it('hides the end of a task that asks for it, and offers an hour only while one is left', () => {
        const scene = { type: 'clock', from: '8:30', to: '9:45', ask: 'end' };
        const state = (passed) => ({ passed });
        const shown = (passed) => JSON.stringify([TOOLS.clock.view(scene, state(passed), false), TOOLS.clock.told(scene, state(passed), WORDS.uz)]);
        [0, 30, 90].forEach((passed) => assert.doesNotMatch(shown(passed), /9:45/));
        assert.match(shown(75), /8:30 → 9:45/);
        assert.equal(TOOLS.clock.told(scene, state(30), WORDS.uz), 'Hozir 9:00. Yana 45 minut buring.');
        assert.deepEqual(act(scene, state(90), { type: 'turn', by: 60 }).reason, ['clock.too_long', { minutes: 75 }]);
        assert.deepEqual([0, 20].map((passed) => TOOLS.clock.view(scene, state(passed), false).buttons.length), [3, 2]);
    });

    it('draws the figures over the hands', () => {
        const keys = TOOLS.clock.view({ type: 'clock', from: '10:15' }, { answer: false }, false).parts.map(({ key }) => key);
        assert.ok(keys.indexOf('numerals') > keys.indexOf('minute'));
    });

    it('snaps a turned hand to the nearest five minutes', () => {
        const scene = { type: 'clock', from: '3:00', to: '3:30' };
        const drag = (by) => act(scene, start(scene), { type: 'drag', by });
        assert.equal(TOOLS.clock.done(scene, drag(171).state), true);
        assert.equal(drag(8).state.passed, 0);
        assert.equal(drag(-90).result, 'wrong');
    });
});

describe('frame', () => {
    it('takes the ones first, and only then opens the ten', () => {
        const scene = { type: 'frame', a: 13, b: 5, sign: '−' };
        const fresh = TOOLS.frame.start(scene);
        assert.deepEqual(TOOLS.frame.act(scene, fresh, { type: 'take', which: 4 }).reason?.[0], 'frame.ones_first');
        const after = [10, 11, 12].reduce((state, which) => TOOLS.frame.act(scene, state, { type: 'take', which }).state, fresh);
        assert.deepEqual(TOOLS.frame.act(scene, after, { type: 'take', which: 4 }).state.moved, [10, 11, 12, 4]);
    });

    it('takes from the ten when the lesson goes that way', () => {
        const scene = { type: 'frame', a: 13, b: 5, sign: '−', way: 'ten' };
        assert.deepEqual(TOOLS.frame.act(scene, TOOLS.frame.start(scene), { type: 'take', which: 11 }).reason?.[0], 'frame.ten_only');
    });
});

describe('blocks', () => {
    it('joins the ones before the tens', () => {
        const scene = { type: 'blocks', a: 47, b: 25, sign: '+' };
        const fresh = TOOLS.blocks.start(scene);
        const first = TOOLS.blocks.next(scene, fresh);
        assert.equal(TOOLS.blocks.act(scene, fresh, { ...first, place: first.place + 1 }).reason?.[0], 'blocks.right_first');
        assert.equal(TOOLS.blocks.act(scene, fresh, first).result, 'right');
    });
});

describe('bars', () => {
    it('names the sum a wrong number came from', () => {
        const scene = { type: 'bar', model: 'more', a: 5, b: 3, ask: 'by', names: ['olma', 'nok'] };
        const ready = walkThrough(TOOLS.bar, scene).at(-2);
        assert.deepEqual(TOOLS.bar.act(scene, ready, { type: 'answer', value: 8 }).reason, ['bar.other', { calc: '5 − 3', other: '5 + 3' }]);
        assert.equal(TOOLS.bar.act(scene, ready, { type: 'answer', value: 1 }).reason[0], 'bar.count');
    });
});

describe('places', () => {
    const { act, view } = TOOLS.places;

    it('always shows the ten figures in order and ends with the whole number', () => {
        for (const scene of placed) {
            const states = walkThrough(TOOLS.places, scene);
            states.slice(0, -1).forEach((state) => assert.equal(view(scene, state, true).choices.map(({ text }) => text).join(''), '0123456789'));
            const figures = view(scene, states.at(-1), false).parts.filter(({ key }) => key.startsWith('figure-')).map(({ text }) => text).join('');
            assert.equal(Number(figures), scene.big * 1000 + scene.small);
        }
    });

    it('explains a figure that stands one place too early', () => {
        const scene = { type: 'places', big: 3, small: 50, units: 'kg g' };
        const { reason } = act(scene, { put: 1 }, { type: 'figure', value: 5 });
        assert.equal(phrase(WORDS.uz, ...reason), "50 g da yuzlik yo'q. 5 bu o'nlik, uning xonasi keyin keladi.");
        assert.equal(act(scene, { put: 1 }, { type: 'figure', value: 3 }).reason[0], 'places.none');
        assert.equal(act(scene, { put: 2 }, { type: 'figure', value: 0 }).reason[0], 'places.look');
        assert.equal(act(scene, { put: 0 }, { type: 'figure', value: 5 }).reason[0], 'places.look_big');
    });
});

describe('numbers', () => {
    it('writes five digits and more in groups', () => {
        assert.deepEqual([7, 9999, 10000, 123456, 1000000].map(numeral), ['7', '9999', '10\u202f000', '123\u202f456', '1\u202f000\u202f000']);
    });
});

const after = (scene, count) => walkThrough(TOOLS[scene.type], scene)[count];
const last = (scene) => walkThrough(TOOLS[scene.type], scene).at(-1);
const refusal = (scene, state, action) => {
    const { result, reason, state: same } = TOOLS[scene.type].act(scene, state, action);
    assert.equal(result, 'wrong', `${JSON.stringify(scene)} ${JSON.stringify(action)}`);
    assert.equal(same, state);

    return reason[0];
};
const shown = (scene, state, start, narrow = false) => TOOLS[scene.type].view(scene, state, narrow).parts.filter(({ key }) => key.startsWith(start));
const choicesAt = (scene, state) => TOOLS[scene.type].view(scene, state, false).choices.map(({ action }) => action.value);

describe('fractions', () => {
    const strip = (row, ask, more = {}) => ({ type: 'parts', shape: 'strip', rows: [].concat(row), ask, ...more });
    const value = (text) => text.split('/').map(Number).reduce((top, bottom) => top / bottom);

    it('refuses a piece more than asked, in every way of asking', () => {
        const pair = strip([{ n: 4, k: 1 }, { n: 5, k: 2 }], 'compare');
        assert.equal(refusal(pair, after(pair, 1), { type: 'piece', row: 0, piece: 3 }), 'parts.enough');
        assert.equal(refusal(pair, after(pair, 1), { type: 'piece', row: 0 }), 'parts.enough');
        assert.equal(refusal(strip({ n: 6, k: 2, more: 1 }, 'add'), after(strip({ n: 6, k: 2, more: 1 }, 'add'), 3), { type: 'piece', row: 0, piece: 5 }), 'parts.enough');
        assert.equal(refusal(strip({ n: 6, k: 4, less: 1 }, 'take'), after(strip({ n: 6, k: 4, less: 1 }, 'take'), 1), { type: 'piece', row: 0, piece: 0 }), 'parts.enough_taken');
    });

    it('colours the very piece that was pressed, blue first and then yellow', () => {
        const scene = strip({ n: 6, k: 1, more: 2 }, 'add');
        const state = [4, 0, 2].reduce((now, piece) => TOOLS.parts.act(scene, now, { type: 'piece', row: 0, piece }).state, TOOLS.parts.start(scene));
        assert.deepEqual(shown(scene, state, 'fill-').map(({ key, tone }) => [key, tone]), [['fill-0-0', 'sun'], ['fill-0-2', 'sun'], ['fill-0-4', 'blue']]);
    });

    it('says what is wrong with a wrong answer', () => {
        const ready = (scene) => walkThrough(TOOLS.parts, scene).at(-2);
        const say = (scene, wrong) => refusal(scene, ready(scene), { type: 'answer', value: wrong });
        assert.equal(say(strip({ n: 6, k: 1, more: 3 }, 'add'), '4/12'), 'parts.bottom_added');
        assert.equal(say(strip({ n: 6, k: 1, more: 3 }, 'add'), '5/6'), 'parts.count');
        assert.equal(say(strip({ n: 9, k: 7, less: 3 }, 'take'), '4'), 'parts.bottom_lost');
        assert.equal(say(strip([{ n: 3, k: 1 }, { n: 5, k: 1 }], 'compare'), '<'), 'parts.more_pieces');
        assert.equal(say(strip([{ n: 3, k: 1 }, { n: 5, k: 1 }], 'compare'), '='), 'parts.look');
        assert.equal(say(strip({ n: 4, k: 1 }, 'shade', { of: 20 }), 16), 'parts.not_minus');
        assert.equal(say(strip({ n: 4, k: 1 }, 'shade', { of: 20 }), 4), 'parts.not_pieces');
    });

    it('offers three sums and never a wrong one that equals the right one', () => {
        for (const scene of everyPart) {
            const state = walkThrough(TOOLS.parts, scene).at(-2);
            const offered = choicesAt(scene, state);
            assert.equal(offered.length, 3, JSON.stringify(scene));

            if (['add', 'take'].includes(scene.ask)) {
                const right = TOOLS.parts.next(scene, state).value;
                assert.deepEqual(offered.filter((text) => value(text) === value(right)), [right], JSON.stringify(scene));
            }
        }
    });

    it('offers the classical mistake of each way', () => {
        const offered = (scene) => choicesAt(scene, walkThrough(TOOLS.parts, scene).at(-2));
        assert.ok(offered(strip({ n: 6, k: 1, more: 3 }, 'add')).includes('4/12'));
        assert.ok(offered(strip({ n: 9, k: 7, less: 3 }, 'take')).includes('4'));
        assert.deepEqual(offered(strip([{ n: 3, k: 1 }, { n: 5, k: 1 }], 'compare')), ['<', '=', '>']);
        assert.deepEqual(new Set(offered(strip({ n: 4, k: 1 }, 'shade', { of: 20 }))), new Set([5, 16, 4]));
    });

    it('deals one thing into each piece at a press and keeps it inside its piece', () => {
        for (const scene of parts.filter(({ of }) => of)) {
            const [{ n }] = scene.rows;

            for (const narrow of [false, true]) {
                const [home] = shown(scene, last(scene), 'piece-', narrow);
                const things = shown(scene, after(scene, scene.of / n), 'thing-', narrow);
                const counts = new Map();
                things.forEach(({ x, y, w }) => {
                    const [far, high] = [x - home.x, y - home.y];
                    const turn = (Math.atan2(high, far) + Math.PI * 2.5) % (Math.PI * 2);
                    const piece = scene.shape === 'circle' ? Math.floor((turn / (Math.PI * 2)) * n) : Math.floor((far + home.w / 2) / home.w);
                    counts.set(piece, (counts.get(piece) ?? 0) + 1);

                    if (scene.shape === 'circle') {
                        const reach = Math.hypot(far, high);
                        const edge = Math.min(...[0, 1].map((side) => Math.abs(Math.sin(turn - ((piece + side) * Math.PI * 2) / n)) * reach));
                        assert.ok(reach + w / 2 <= home.w / 2 && (edge >= w / 2), `${JSON.stringify(scene)}: a thing leaves its piece`);
                    } else {
                        assert.ok(far - piece * home.w - w / 2 >= -home.w / 2 && far - piece * home.w + w / 2 <= home.w / 2 && Math.abs(high) + w / 2 <= home.h / 2, `${JSON.stringify(scene)}: a thing leaves its piece`);
                    }
                });
                assert.deepEqual([...counts.values()], Array(n).fill(scene.of / n), JSON.stringify(scene));
            }
        }
    });

    it('cuts a circle into pieces that meet and never turns one', () => {
        for (const scene of parts.filter(({ shape }) => shape === 'circle')) {
            for (const narrow of [false, true]) {
                scene.rows.forEach(({ n }, row) => {
                    const pieces = shown(scene, last(scene), `piece-${row}-`, narrow);
                    assert.equal(pieces.length, n, JSON.stringify(scene));
                    pieces.forEach((piece, index) => {
                        const next = pieces[(index + 1) % n];
                        assert.equal(piece.turn, undefined, `${JSON.stringify(scene)}: a piece is turned`);
                        assert.ok(Math.abs(((next.begin - piece.till) / (Math.PI * 2)) % 1) < 1e-9, `${JSON.stringify(scene)}: two pieces do not meet`);
                    });
                });
            }
        }
    });

    it('is one pressed part on a phone', () => {
        const scene = strip({ n: 12, k: 5 }, 'shade');
        assert.equal(TOOLS.parts.view(scene, TOOLS.parts.start(scene), true).parts.filter(({ press }) => press).length, 1);
        assert.equal(TOOLS.parts.view(scene, TOOLS.parts.start(scene), false).parts.filter(({ press }) => press).length, 12);
    });
});

describe('decimals', () => {
    const scene = { type: 'hundred', a: '0,3', b: '0,25' };
    const painted = (name, state) => [...shown(scene, state, `column-${name}-`), ...shown(scene, state, `cell-${name}-`)].reduce((total, { w, h, u }) => total + Math.round((w * h) / u ** 2), 0);

    it('shows as many cells as the number has hundredths', () => {
        assert.deepEqual(['a', 'b'].map((name) => painted(name, last(scene))), [30, 25]);
    });

    it('refuses a column and a cell that are not in the number', () => {
        assert.equal(refusal(scene, after(scene, 0), { type: 'fill', place: 1 }), 'hundred.only_columns');
        assert.equal(refusal(scene, after(scene, 5), { type: 'fill', place: 0 }), 'hundred.no_column');
        assert.equal(refusal({ type: 'hundred', a: '0,05' }, { a: [0, 0], sign: null }, { type: 'fill', place: 0 }), 'hundred.only_cells');
        assert.equal(refusal({ type: 'hundred', a: '0,25' }, { a: [0, 5], sign: null }, { type: 'fill', place: 1 }), 'hundred.no_cell');
    });

    it('lets the cells come before the columns', () => {
        const state = [1, 1, 0, 1, 0, 1, 1].reduce((now, place) => TOOLS.hundred.act(scene, now, { type: 'fill', place }).state, after(scene, 3));
        assert.deepEqual(state.b, [2, 5]);
    });

    it('refuses the sign of the longer number with its own reason', () => {
        const ready = walkThrough(TOOLS.hundred, scene).at(-2);
        assert.equal(refusal(scene, ready, { type: 'sign', value: '<' }), 'hundred.longer');
        assert.equal(refusal(scene, ready, { type: 'sign', value: '=' }), 'hundred.look');
        const equal = { type: 'hundred', a: '0,5', b: '0,50' };
        assert.equal(TOOLS.hundred.next(equal, walkThrough(TOOLS.hundred, equal).at(-2)).value, '=');
    });
});

describe('squares', () => {
    const ready = (scene) => walkThrough(TOOLS.grid, scene).at(-2);

    it('knows the other measure and half the way round', () => {
        const area = { type: 'grid', w: 7, h: 4, show: 'area' };
        const around = { ...area, show: 'around' };
        assert.deepEqual([...choicesAt(area, ready(area))].sort((a, b) => a - b), [22, 28, 29]);
        assert.deepEqual([...choicesAt(around, ready(around))].sort((a, b) => a - b), [11, 22, 28]);
        assert.equal(refusal(area, ready(area), { type: 'answer', value: 22 }), 'grid.not_around');
        assert.equal(refusal(around, ready(around), { type: 'answer', value: 28 }), 'grid.not_area');
        assert.equal(refusal(around, ready(around), { type: 'answer', value: 11 }), 'grid.half');
    });

    it('offers three different numbers and writes the right unit', () => {
        for (const scene of grids) {
            assert.equal(new Set(choicesAt(scene, ready(scene))).size, 3, JSON.stringify(scene));
        }

        const texts = (show) => shown({ type: 'grid', w: 3, h: 2, show, unit: 'm' }, last({ type: 'grid', w: 3, h: 2, show, unit: 'm' }), 'calc-').map(({ text }) => text).join(' ');
        assert.equal(texts('area'), '3 · 2 = 6 m²');
        assert.equal(texts('around'), '3 + 2 + 3 + 2 = 10 m');
    });
});

describe('division', () => {
    const line = (scene, state, start) => shown(scene, state, start).sort((a, b) => a.x - b.x).map(({ text }) => text).join('');

    it('writes the quotient and the rest of every division', () => {
        for (const scene of [...divisions, ...everyDivision]) {
            const end = last(scene);
            const { parts: all, choices } = TOOLS.division.view(scene, end, false);
            assert.equal(line(scene, end, 'quotient-'), String(Math.floor(scene.a / scene.b)), JSON.stringify(scene));
            const low = Math.max(...all.filter(({ key, shape }) => shape === 'text' && !/^(digit|quotient|by|minus)/.test(key)).map(({ y }) => y));
            const rest = Number(all.filter(({ key, shape, y }) => shape === 'text' && key !== 'by' && !key.startsWith('quotient') && Math.abs(y - low) < 1).sort((a, b) => a.x - b.x).map(({ text }) => text).join(''));
            assert.equal(rest, scene.a % scene.b, JSON.stringify(scene));
            assert.equal(choices.length, 0);
        }
    });

    it('offers all ten figures and a dot for each figure still to come', () => {
        const scene = { type: 'division', a: 824, b: 8 };
        assert.deepEqual(choicesAt(scene, after(scene, 1)), [0, 1, 2, 3, 4, 5, 6, 7, 8, 9]);
        assert.deepEqual([0, 1, 2, 3].map((count) => shown(scene, after(scene, count), 'dot-').length), [3, 2, 1, 0]);
    });

    it('refuses every figure that leaves the zero out', () => {
        for (const [a, b, made] of [[306, 3, 1], [824, 8, 1], [412, 4, 1], [1008, 2, 1], [840, 4, 2]]) {
            const scene = { type: 'division', a, b };
            numbers(1, 9).forEach((value) => assert.equal(refusal(scene, after(scene, made), { type: 'figure', value }), 'division.zero'));
            assert.equal(TOOLS.division.act(scene, after(scene, made), { type: 'figure', value: 0 }).result, 'right');
        }
    });

    it('tells a figure too small from one too large', () => {
        const scene = { type: 'division', a: 738, b: 3 };
        assert.deepEqual(TOOLS.division.act(scene, after(scene, 0), { type: 'figure', value: 1 }).reason, ['division.small', { by: 3, rest: 4 }]);
        assert.deepEqual(TOOLS.division.act(scene, after(scene, 0), { type: 'figure', value: 3 }).reason, ['division.large', { figure: 3, by: 3, product: 9, part: 7 }]);
    });
});

describe('rounding', () => {
    it('ends at the nearer number and shows both distances', () => {
        for (const scene of rounds) {
            const { n, to } = scene;
            const low = n - (n % to);
            const state = walkThrough(TOOLS.round, scene).at(-2);
            assert.equal(TOOLS.round.next(scene, state).value, n - low < to / 2 ? low : low + to, JSON.stringify(scene));
            assert.deepEqual(shown(scene, state, 'far-').map(({ text }) => text), [n - low, low + to - n].map(numeral));
            assert.equal(new Set(choicesAt(scene, state)).size, 3, JSON.stringify(scene));
        }
    });

    it('knows the farther neighbour, the cut end and the agreement', () => {
        const scene = { type: 'round', n: 682, to: 100 };
        const ready = after(scene, 2);
        assert.deepEqual(new Set(choicesAt(scene, ready)), new Set([600, 700, 6]));
        assert.equal(refusal(scene, ready, { type: 'nearest', value: 600 }), 'round.farther');
        assert.equal(refusal(scene, ready, { type: 'nearest', value: 6 }), 'round.cut');
        const middle = { type: 'round', n: 650, to: 100 };
        assert.equal(walkThrough(TOOLS.round, middle).length, 3);
        assert.equal(refusal(middle, after(middle, 1), { type: 'nearest', value: 600 }), 'round.agreed');
        assert.match(TOOLS.round.told(middle, after(middle, 1), WORDS.uz), /Kelishilgan/);
    });
});

describe('the notation of a language', () => {
    const TIMES = { type: 'bar', model: 'times', one: 4, times: 3, ask: 'both', names: ['A', 'B'] };
    const writtenIn = (locale, scene) => walkThrough(TOOLS[scene.type], scene).flatMap((state) => [false, true].flatMap((narrow) => {
        const { parts, choices } = TOOLS[scene.type].view(scene, state, narrow, INLANGUAGE[locale]);

        return [...parts, ...choices].map(({ text }) => text).filter(Boolean);
    }).concat(TOOLS[scene.type].told(scene, state, INLANGUAGE[locale])));

    it('writes a calculation with its signs, its order and its units', () => {
        const calculation = (text) => LOCALES.map((locale) => shownIn(text, INLANGUAGE[locale]));

        assert.deepEqual(calculation('5 · 3 = 15 cm²'), ['5 · 3 = 15 cm²', '3 × 5 = 15 cm²', '5 · 3 = 15 см²', '3 · 5 = 15 cm²', '3 × 5 = 15 cm²']);
        assert.deepEqual(calculation('12 : 4 · 3'), ['12 : 4 · 3', '12 ÷ 4 × 3', '12 : 4 · 3', '12 : 4 · 3', '12 ÷ 4 × 3']);
        assert.deepEqual(calculation('3 kg 200 g'), ['3 kg 200 g', '3 kg 200 g', '3 кг 200 г', '3 kg 200 g', '3 kg 200 g']);
        assert.deepEqual(calculation('km'), ['km', 'km', 'км', 'km', 'km']);
        assert.equal(shownIn('3:30'), '3:30');
    });

    for (const [name, scene, expected] of [
        ['an area', { type: 'grid', w: 5, h: 3, show: 'area', unit: 'm' }, { uz: '5 · 3 = 15 m²', en: '3 × 5 = 15 m²', ru: '5 · 3 = 15 м²', de: '3 · 5 = 15 m²', es: '3 × 5 = 15 m²' }],
        ['an area that grows', { type: 'grid', w: 5, h: 3, show: 'area' }, { uz: '5 · 2 = 10', en: '2 × 5 = 10', ru: '5 · 2 = 10', de: '2 · 5 = 10', es: '2 × 5 = 10' }],
        ['a way around', { type: 'grid', w: 5, h: 3, show: 'around', unit: 'cm' }, { uz: '5 cm', en: '5 cm', ru: '5 см', de: '5 cm', es: '5 cm' }],
        ['bars', TIMES, { uz: '4 · 3 + 4', en: '3 × 4 + 4', ru: '4 · 3 + 4', de: '3 · 4 + 4', es: '3 × 4 + 4' }],
        ['a fraction of things', { type: 'parts', shape: 'strip', rows: [{ n: 4, k: 3 }], ask: 'shade', of: 12 }, { uz: '12 : 4 · 3 = 9', en: '12 ÷ 4 × 3 = 9', ru: '12 : 4 · 3 = 9', de: '12 : 4 · 3 = 9', es: '12 ÷ 4 × 3 = 9' }],
        ['places', { type: 'places', big: 3, small: 200, units: 'kg g' }, { uz: '3 kg', en: '3 kg', ru: '3 кг', de: '3 kg', es: '3 kg' }],
        ['a line', { type: 'line', min: 0, max: 100, tick: 10, label: 10, from: 10, jumps: [30], unit: 'kg' }, { uz: '40 kg', en: '40 kg', ru: '40 кг', de: '40 kg', es: '40 kg' }],
        ['a long division', { type: 'division', a: 84, b: 4 }, {}],
        ['a clock', { type: 'clock', from: '3:00', to: '4:30' }, {}],
    ]) {
        it(`writes ${name} in every language and keeps it in its place`, () => {
            LOCALES.forEach((locale) => {
                const texts = writtenIn(locale, scene);
                const foreign = { en: /·| : |\d:(?!\d\d)|soat/, es: /·| : |soat/, de: /×|÷|soat/, ru: /×|÷|[a-zA-Z](?<![AB])/, uz: /×|÷|\p{Script=Cyrillic}/u }[locale];
                assert.deepEqual(texts.filter((text) => foreign.test(text)), [], locale);
                assert.ok(expected[locale] === undefined || texts.includes(expected[locale]), `${locale}: ${[...new Set(texts)].join(' | ')}`);
                walkThrough(TOOLS[scene.type], scene).forEach((state) => [false, true].forEach((narrow) => checkView(scene, state, narrow, INLANGUAGE[locale])));
            });
        });
    }

    it('takes a calculation that was chosen in any language', () => {
        LOCALES.forEach((locale) => {
            const state = walkThrough(TOOLS.bar, TIMES).find((each) => each.laid.length === 2 && !each.calc);
            const { choices } = TOOLS.bar.view(TIMES, state, false, INLANGUAGE[locale]);
            const right = choices.find(({ action }) => TOOLS.bar.act(TIMES, state, action).result === 'right');

            assert.equal(right.text, shownIn('4 · 3 + 4', INLANGUAGE[locale]));
        });
    });
});
