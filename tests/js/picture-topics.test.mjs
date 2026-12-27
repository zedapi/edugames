import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, it } from 'node:test';
import { topicScenes } from '../../scripts/picture-sets/topic-scenes.mjs';
import { TOPICS } from '../../scripts/picture-sets/topics.mjs';

const WORDS = { daftar: 'notebook', kitob: 'book', koptok: 'ball', qalam: 'pencil', olma: 'apple', banan: 'banana' };

const RUN_ON = /\d\s*\.\s*\d|\d(?::\s*|\s*:(?! ))\d/;

const numbers = (prompt) => prompt.match(/\d+/g).map(Number);
const pictured = (prompt, thing) => {
    const named = Object.keys(WORDS).filter((word) => prompt.toLowerCase().includes(word)).map((word) => WORDS[word]);
    assert.ok(named.length === 0 || (named.length === 1 && named[0] === thing), `${prompt} is drawn with ${thing}`);
};
const sums = (prompt) => [...prompt.matchAll(/(\d+) · (\d+) = (\d+)/g)].map(([, a, b, c]) => {
    assert.equal(Number(a) * Number(b), Number(c), prompt);
    return [Number(a), Number(b)];
});

const division = (all, by) => {
    const digits = [...String(all)].map(Number);
    const steps = [];
    let part = 0;
    digits.forEach((digit, i) => {
        part = part * 10 + digit;
        if (steps.length === 0 && part < by) {
            return;
        }
        const quotient = Math.floor(part / by);
        const rest = part - quotient * by;
        const down = digits[i + 1];
        steps.push({ part, q: quotient, m: quotient * by, down, n: down === undefined ? rest : rest * 10 + down });
        part = rest;
    });
    return steps;
};

const SOLVERS = {
    frames(prompt) {
        const [a, b] = numbers(prompt);
        if (/tasi 10 ni to'ldirdi/.test(prompt)) {
            const [first, second, , moved] = numbers(prompt);
            assert.equal(moved, 10 - first, prompt);
            return { scene: [first, second, 0], answer: second - moved };
        }
        if (/nechtasini olamiz/.test(prompt)) {
            return { scene: [a, b, 0], answer: 10 - a };
        }
        if (/10 bo'ladi|10 ta bo'lishi|10 ga to'ldirish/.test(prompt)) {
            return { scene: [a, 0, 0], answer: 10 - a };
        }
        if (/ − |doiradan/.test(prompt)) {
            return { scene: [a, 0, b], answer: a - b };
        }
        assert.match(prompt, /\+|Jami/);
        return { scene: [a, b, 0], answer: a + b };
    },
    hop(prompt, [, drawn]) {
        const [a, b, c] = numbers(prompt);
        if (/yetish uchun/.test(prompt)) {
            const [from, first, ten, target] = numbers(prompt);
            assert.equal(from + first, ten, prompt);
            return { scene: [from, [first, target - ten], 'j1'], answer: target - ten };
        }
        if (/necha qadam/.test(prompt)) {
            assert.ok(drawn.length === 2 && drawn[1] > 0 && a + drawn[0] + drawn[1] <= 20, prompt);
            return { scene: [a, [b - a, drawn[1]], 'j0'], answer: b - a };
        }
        if (/10 ga keldik/.test(prompt)) {
            const [whole, taken, first, ten] = numbers(prompt);
            assert.equal(whole - first, ten, prompt);
            return { scene: [whole, [-first, first - taken], 'j1'], answer: taken - first };
        }
        const sign = /ayirdik|chapga|−/.test(prompt) ? -1 : 1;
        assert.match(prompt, /ayirdik|chapga|−|\+|o'ngga|qo'shdik/);
        return { scene: [a, [sign * b, sign * c], 'end'], answer: a + sign * (b + c) };
    },
    array(prompt) {
        const found = sums(prompt);
        const asked = prompt.match(/(\d+) · (\d+) nechaga/);
        if (asked) {
            const [rows, each] = [Number(asked[1]), Number(asked[2])];
            const [[split, width], second] = found;
            assert.equal(width, each, prompt);
            if (second) {
                assert.deepEqual(second, [rows - split, each], prompt);
            } else {
                assert.equal(rows - split, 1, prompt);
                assert.match(prompt, new RegExp(`Yana bitta ${each} `));
            }
            return { scene: [rows, each, split], answer: rows * each };
        }
        const [rows, each] = numbers(prompt);
        return { scene: [rows, each, 0], answer: rows * each };
    },
    jumps(prompt) {
        const long = prompt.match(/^(\d+) : (\d+)/) ?? prompt.match(/^(\d+) ichida nechta to'liq (\d+)/);
        if (long) {
            const [all, step] = [Number(long[1]), Number(long[2])];
            const [count, rest] = [Math.floor(all / step), all % step];
            const gap = prompt.match(/(\d+) dan (\d+) gacha/);
            if (gap) {
                assert.deepEqual([Number(gap[1]), Number(gap[2])], [step * count, all], prompt);
            }
            if (/qaysi songacha/.test(prompt)) {
                return { scene: [step, count, rest, 'last'], answer: step * count };
            }
            if (/to'liq/.test(prompt)) {
                return { scene: [step, count, rest, ''], answer: count };
            }
            assert.match(prompt, /qoldi|qoldig'i|Qoldiqni/);
            return { scene: [step, count, rest, 'rest'], answer: rest };
        }
        const times = prompt.match(/(\d+) tadan (\d+) marta/);
        if (times) {
            const [step, count] = [Number(times[1]), Number(times[2])];
            return { scene: [step, count, 0, 'end'], answer: step * count };
        }
        const [a, b] = numbers(prompt);
        if (/Necha marta/.test(prompt)) {
            return { scene: [a, b / a, 0, ''], answer: b / a };
        }
        if (/ichida nechta/.test(prompt)) {
            return { scene: [b, a / b, 0, ''], answer: a / b };
        }
        const count = /Uchinchi/.test(prompt) ? 3 : numbers(prompt).length;
        assert.ok(/Uchinchi/.test(prompt) || numbers(prompt).every((n) => n === a), prompt);
        return { scene: [a, count, 0, 'end'], answer: a * count };
    },
    packs(prompt, [thing, drawn]) {
        pictured(prompt, thing);
        const [a, b, c] = numbers(prompt);
        const scene = (made, each, rest, answer) => ({ scene: [thing, made, each, rest], answer });
        if (/Yana nechta to'liq/.test(prompt)) {
            return scene(drawn, a, b, Math.floor(b / a));
        }
        if (/qold\./.test(prompt)) {
            assert.equal(c, Math.floor(a / b), prompt);
            return scene(c, b, a % b, a % b);
        }
        if (/teng bo'lindi/.test(prompt)) {
            return scene(b, a / b, 0, a / b);
        }
        if (/qutiga solindi/.test(prompt)) {
            return scene(a / b, b, 0, a / b);
        }
        if (/solindi|ajratildi/.test(prompt)) {
            return scene(Math.floor(a / b), b, a % b, /ortdi/.test(prompt) ? a % b : Math.floor(a / b));
        }
        assert.match(prompt, /ta qutida .* Jami/);
        const rest = /ortib/.test(prompt) ? c : 0;
        return scene(a, b, rest, a * b + rest);
    },
    loose(prompt, [thing]) {
        pictured(prompt, thing);
        const [a, b] = numbers(prompt);
        const [all, each] = /sig'adi/.test(prompt) ? [b, a] : [a, b];
        const answer = /ortadi|ortib/.test(prompt) ? all % each : /to'liq/.test(prompt) ? Math.floor(all / each) : Math.ceil(all / each);
        return { scene: [thing, all, each], answer };
    },
    corner(prompt) {
        const [, all, by, told] = prompt.match(/^(\d+) : (\d+)(?: misolida| misolining| = \d+ \(qold\. \?\)\.) (.+)$/);
        const steps = division(Number(all), Number(by));
        const found = (test) => {
            const i = steps.findIndex(test);
            assert.ok(i >= 0, `${prompt} names a step the division does not have`);
            return i;
        };
        const slot = (kind, i, done = i + 1) => ({ scene: [Number(all), Number(by), done, `${kind}${i}`], answer: steps[i][kind] });
        if (/ikkinchi raqamini toping/.test(told)) {
            assert.equal(steps.length, 2, prompt);
            return slot('q', 1, steps.length);
        }
        if (/yozdik\./.test(told)) {
            const [digit, part] = numbers(told);
            return slot('m', found((step) => step.q === digit && step.part === part));
        }
        const taken = told.match(/(\d+) dan (\d+) ni ayirib, (\d+) ni tushirdik/);
        if (taken) {
            const [, part, product, down] = taken.map(Number);
            return slot('n', found((step) => step.part === part && step.m === product && step.down === down));
        }
        const last = told.match(/(\d+) dan (\d+) ni ayirdik/);
        if (last) {
            const [, part, product] = last.map(Number);
            const i = found((step) => step.part === part && step.m === product);
            assert.equal(i, steps.length - 1, prompt);
            return slot('n', i);
        }
        const [, small] = told.match(/^(\d+) soni \d+ dan kichik\. Bo'linmaga/) ?? [];
        const [, part] = told.match(/uchun (\d+) ni olamiz/) ?? told.match(/(\d+) ni \d+ ga/) ?? told.match(/(\d+) ichida/) ?? [];
        if (small !== undefined) {
            const i = steps.findIndex((step) => step.part === Number(small) && step.q === 0);
            assert.ok(i >= 0, prompt);
            return slot('q', i, i);
        }
        const i = found((step) => step.part === Number(part));
        return slot('q', i, i);
    },
};

const helpers = {
    INK: '#000',
    OBJECTS: Object.fromEntries(Object.values(WORDS).map((name) => [name, [1, 1]])),
    box: () => '',
    cross: () => '',
    thing: () => '',
    text: (x, y, value) => `<text>${value}</text>`,
};
const scenes = topicScenes(helpers);
const texts = (svg) => [...svg.matchAll(/<text>(.*?)<\/text>/g)].map(([, value]) => value);
const hiddenSlot = ([kind, ...args]) => {
    const hide = { hop: args[2], jumps: args[3], corner: args[3] }[kind];
    return hide === 'last' ? 'end' : hide;
};

describe('picture topic sets', () => {
    it('never lets punctuation run two numbers of a prompt together', () => {
        for (const merged of ['26 : 7. 21 dan', '9 + 6: 10 ni', '8 :2', '735 : 5.23']) {
            assert.match(merged, RUN_ON);
        }
        for (const clear of ['26 : 7 misolida 21 dan', '21 : 5 = 4 (qold. ?). 20 dan', '6 ni 10 ga']) {
            assert.doesNotMatch(clear, RUN_ON);
        }

        const prompts = TOPICS.flatMap(({ source }) => JSON.parse(readFileSync(resolve(`database/official-sets/uz/${source}.json`), 'utf8')).questions.map(({ prompt }) => prompt.replaceAll('\u00a0', ' ')));

        assert.equal(prompts.length, 80);
        assert.deepEqual(prompts.filter((prompt) => RUN_ON.test(prompt)), []);
    });

    it('answers every question as its text says and draws the same numbers', () => {
        let computed = 0;
        let hidden = 0;
        const mismatches = [];
        const unranked = [];

        for (const topic of TOPICS) {
            const set = JSON.parse(readFileSync(resolve(`database/official-sets/uz/${topic.source}.json`), 'utf8'));
            const ranks = [0, 0, 0, 0];

            assert.equal(set.questions.length, 20);

            for (const { prompt, options, correct_option: correct, image } of set.questions) {
                const text = prompt.replaceAll('\u00a0', ' ');
                const source = topic.questions.find(({ q }) => q === text);

                assert.ok(source && image, prompt);
                const [kind, ...args] = source.scene;
                const expected = SOLVERS[kind](text, args);
                computed += 1;

                if (String(expected.answer) !== options[correct]) {
                    mismatches.push(`${topic.source}: ${prompt} ${options[correct]} instead of ${expected.answer}`);
                }
                if (JSON.stringify(expected.scene) !== JSON.stringify(args)) {
                    mismatches.push(`${topic.source}: ${prompt} is drawn from ${JSON.stringify(args)} instead of ${JSON.stringify(expected.scene)}`);
                }

                assert.equal(new Set(options.map(Number)).size, 4, prompt);
                ranks[options.map(Number).sort((a, b) => a - b).indexOf(Number(options[correct]))] += 1;
                if (topic.grades.includes(1)) {
                    assert.ok(options.every((option) => Number(option) >= 0 && Number(option) <= 20), prompt);
                }

                const slot = hiddenSlot(source.scene);
                if (slot) {
                    hidden += 1;
                    const svg = scenes[kind](...args);
                    const inside = [...svg.matchAll(new RegExp(`<g data-slot="${slot}">(.*?)</g>`, 'g'))].map(([, content]) => content);

                    assert.equal(inside.length, 1, prompt);
                    assert.deepEqual(texts(inside[0]), ['?'], prompt);
                    assert.equal(texts(svg).filter((value) => value === '?').length, 1, prompt);
                    if (slot === 'end') {
                        assert.ok(!texts(svg).includes(String(expected.answer)), `${prompt} the picture prints ${expected.answer}`);
                    }
                }
            }

            if (ranks.some((count) => count !== 5)) {
                unranked.push(`${topic.source}: ${ranks.join(' ')}`);
            }
        }

        assert.deepEqual(mismatches, []);
        assert.deepEqual(unranked, []);
        assert.equal(computed, 80);
        assert.ok(hidden > 0);
    });
});
