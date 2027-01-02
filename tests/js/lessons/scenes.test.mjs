import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { HEIGHTS, SIZE, WIDTH, drawing, widthOf } from '../../../resources/js/lessons/scenes/drawing.js';
import { pile, trays } from '../../../resources/js/lessons/scenes/table.js';
import { sceneWords } from './support/words.mjs';

const LOCALES = ['uz', 'en', 'ru', 'de', 'es'];
const WORDS = Object.fromEntries(LOCALES.map((locale) => [locale, sceneWords(locale).groups]));

const RATIO = { apple: 216 / 180, flower: 242 / 320, walnut: 278 / 320, dot: 1 };
const ROUNDING = 0.1;
const numbers = (from, till) => Array.from({ length: till - from + 1 }, (_, index) => from + index);

const groupScenes = numbers(1, 10).flatMap((size) => numbers(1, 4).flatMap((made) => numbers(0, 2 * size - 1).flatMap((rest) => {
    const roomy = [2, 4, 6].includes(size);
    const hint = rest >= size;
    const loose = hint ? rest - size : rest;
    const most = (hint ? 2 : 3) + (roomy ? 1 : 0);

    return loose <= 6 && made <= most && made * size + rest <= 40 ? [{ type: 'groups', total: made * size + rest, size, made, ...(hint ? { hint } : {}) }] : [];
})));
const jumpScenes = numbers(1, 40).flatMap((max) => numbers(1, 10).filter((step) => (step * 1040) / max >= 80)
    .flatMap((step) => numbers(1, max).map((to) => ({ type: 'jumps', to, step, max }))));

const elements = (markup) => [...markup.matchAll(/<(rect|circle|line|path|text|image)\b([^>]*?)(?:\/>|>([^<]*)<\/text>)/g)].map(([, name, raw, content]) => ({
    name,
    content,
    ...Object.fromEntries([...raw.matchAll(/([\w-]+)="([^"]*)"/g)].map(([, key, value]) => [key, value])),
}));
const role = (list, name) => list.filter((element) => element['data-role'] === name);
const overlap = (a, b, slack = 0) => a[0] < b[2] - slack && b[0] < a[2] - slack && a[1] < b[3] - slack && b[1] < a[3] - slack;
const pairs = (list) => list.flatMap((first, index) => list.slice(index + 1).map((second) => [first, second]));

function bounds(element) {
    const value = (key) => Number(element[key]);

    if (element.name === 'rect' || element.name === 'image') {
        return [value('x'), value('y'), value('x') + value('width'), value('y') + value('height')];
    }

    if (element.name === 'circle') {
        return [value('cx') - value('r'), value('cy') - value('r'), value('cx') + value('r'), value('cy') + value('r')];
    }

    if (element.name === 'line') {
        return [value('x1'), Math.min(value('y1'), value('y2')), value('x2'), Math.max(value('y1'), value('y2'))];
    }

    if (element.name === 'text') {
        const wide = widthOf(element.content);

        return [value('x') - wide / 2, value('y') - SIZE * 0.73, value('x') + wide / 2, value('y') + (/[gjpqy]/.test(element.content) ? SIZE * 0.22 : 0)];
    }

    const [, from, floor, height, till] = element.d.match(/^M([\d.]+) ([\d.]+)A[\d.]+ ([\d.]+) 0 0 1 ([\d.]+) [\d.]+$/).map(Number);

    return [from, floor - height, till, floor];
}

function checkFrame(list, scene) {
    const name = JSON.stringify(scene);

    list.forEach((element) => {
        const [left, top, right, bottom] = bounds(element);
        assert.ok(left >= 0 && top >= 0 && right <= WIDTH && bottom <= HEIGHTS[scene.type], `${name}: ${element['data-role'] ?? element.name} leaves the frame`);
    });
    pairs(list.filter((element) => element.name === 'text')).forEach(([a, b]) => {
        assert.ok(!overlap(bounds(a), bounds(b)), `${name}: ${a.content} lies on ${b.content}`);
    });
}

const thingBox = ([left, top, size], ratio) => {
    const wide = size * 16;
    const high = wide * ratio;

    return [left * 16 - wide / 2, top * 9 - high * 0.54, left * 16 + wide / 2, top * 9 + high * 0.46];
};

describe('drawings on the card', () => {
    it('covers every scene the importer accepts', () => {
        assert.ok(groupScenes.length > 100);
        assert.ok(jumpScenes.length > 1000);
    });

    for (const [thing, locale] of [...LOCALES.map((each) => ['', each]), ['/images/lessons/apple.webp', 'uz']]) {
        it(`draws every group scene inside its frame ${thing ? 'with things' : 'with dots'}, ${locale}`, () => {
            for (const scene of groupScenes) {
                const list = elements(drawing(scene, thing, WORDS[locale]));
                const dots = role(list, 'dot');
                const boxes = [...role(list, 'box'), ...role(list, 'hint-box')].map(bounds);
                checkFrame(list, scene);
                assert.equal(dots.length, scene.total, JSON.stringify(scene));
                numbers(0, scene.made - 1).forEach((group) => {
                    const inside = dots.filter((dot) => dot['data-group'] === String(group));
                    assert.equal(inside.length, scene.size);
                    inside.map(bounds).forEach(([left, top, right, bottom]) => {
                        assert.ok(left >= boxes[group][0] && top >= boxes[group][1] && right <= boxes[group][2] && bottom <= boxes[group][3], `${JSON.stringify(scene)}: a thing leaves its box`);
                    });
                });
                pairs(boxes).forEach(([a, b]) => assert.ok(!overlap(a, b), JSON.stringify(scene)));
                pairs(dots).forEach(([a, b]) => assert.ok(!overlap(bounds(a), bounds(b), ROUNDING), `${JSON.stringify(scene)}: two things overlap`));
            }
        });
    }

    it('counts a group and the rest in the words of the language', () => {
        const scene = { type: 'groups', total: 14, size: 4, made: 2, hint: true };
        const texts = LOCALES.map((locale) => elements(drawing(scene, '', WORDS[locale])).filter(({ name }) => name === 'text').map(({ content }) => content));
        const whole = LOCALES.map((locale) => elements(drawing({ type: 'groups', total: 14, size: 4, made: 3 }, '', WORDS[locale])).filter(({ name }) => name === 'text').at(-1).content);
        const trayed = LOCALES.map((locale) => trays({ total: 14, size: 4, made: 3 }, WORDS[locale]).boxes.at(-1)).map(({ before, label, more }) => before + label + more);

        assert.deepEqual(texts, [['4 ta', '4 ta', 'yana 4 ta', '2 ta'], ['4', '4', '4 more', '2'], ['4', '4', 'ещё 4', '2'], ['4', '4', 'noch 4', '2'], ['4', '4', '4 más', '2']]);
        assert.deepEqual(whole, ['2 ta ortdi', '2 left', 'осталось 2', '2 übrig', 'residuo 2']);
        assert.deepEqual(trayed, ['2 ta ortdi', '2 left', 'осталось 2', '2 übrig', 'residuo 2']);
    });

    it('draws every line of jumps inside its frame', () => {
        for (const scene of jumpScenes) {
            const list = elements(drawing(scene, '', WORDS.uz));
            const reached = Math.floor(scene.to / scene.step);
            checkFrame(list, scene);
            assert.equal(role(list, 'tick').length, scene.max + 1);
            assert.equal(role(list, 'arc').length, reached);
            assert.equal(role(list, 'rest-arc').length, scene.to % scene.step === 0 ? 0 : 1);
        }
    });

    it('refuses numbers that would never end or cannot be drawn', () => {
        for (const scene of [
            { type: 'jumps', to: 5, step: 0, max: 10 },
            { type: 'jumps', to: 11, step: 2, max: 10 },
            { type: 'jumps', to: 5, step: 5, max: 400 },
            { type: 'groups', total: 9, size: 5, made: 2 },
            { type: 'groups', total: 9, size: 5, made: 1, hint: true },
            { type: 'corner', all: 5, by: 9 },
        ]) {
            assert.throws(() => drawing(scene, '', WORDS.uz), JSON.stringify(scene));
        }
    });
});

describe('things on the table', () => {
    const inside = (things, ratio, name) => things.map((thing) => thingBox(thing, ratio)).forEach(([left, top, right, bottom]) => {
        assert.ok(left >= 0 && right <= 1600 && top >= 0 && bottom <= 900, `${name}: a thing leaves the slide`);
    });
    const apart = (things, ratio, name) => pairs(things.map((thing) => thingBox(thing, ratio))).forEach(([a, b]) => {
        assert.ok(!overlap(a, b, ROUNDING), `${name}: two things overlap`);
    });

    it('lays out every pile', () => {
        for (const total of numbers(2, 36)) {
            Object.entries(RATIO).forEach(([item, ratio]) => {
                const things = pile(total, item);
                assert.equal(things.length, total);
                inside(things, ratio, `${total} ${item}`);
                apart(things, ratio, `${total} ${item}`);
            });
        }
    });

    it('lays out every group in its tray', () => {
        for (const [item, ratio] of Object.entries(RATIO)) {
            for (const scene of groupScenes.filter(({ hint }) => !hint)) {
                const name = `${JSON.stringify(scene)} ${item}`;
                const { things, boxes } = trays({ ...scene, item }, WORDS.uz);
                const rest = scene.total - scene.size * scene.made;
                assert.equal(things.length, scene.total, name);
                assert.equal(boxes.length, scene.made + (rest > 0 ? 1 : 0), name);
                assert.ok(boxes[0].x >= 0 && boxes.at(-1).x + boxes.at(-1).width <= 100, `${name}: a tray leaves the slide`);
                pairs(boxes.map(({ x, width }) => [x, 0, x + width, 1])).forEach(([a, b]) => assert.ok(!overlap(a, b), name));
                apart(things, ratio, name);

                boxes.forEach((box, index) => {
                    const own = things.slice(index * scene.size, box.rest ? undefined : (index + 1) * scene.size);
                    assert.equal(own.length, box.rest ? rest : scene.size, name);
                    own.map((thing) => thingBox(thing, ratio)).forEach(([left, top, right, bottom]) => {
                        assert.ok(left >= box.x * 16 && right <= (box.x + box.width) * 16 && top >= box.y * 9 && bottom <= (box.y + box.height) * 9, `${name}: a thing leaves its tray`);
                    });
                });
            }
        }
    });
});
