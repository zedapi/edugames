import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { cpSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { describe, it } from 'node:test';
import { HEIGHTS, SIZE, WIDTH, WIDTHS, collect, svg, widthOf } from '../../scripts/build-maths-pictures.mjs';

const script = 'scripts/build-maths-pictures.mjs';
const topics = 'resources/data/maths/uz/topics';
const manifest = 'resources/data/maths/pictures.json';
const images = 'public/images/maths';
const art = 'resources/data/maths/art';
const documents = readdirSync(topics).filter((name) => name.endsWith('.json')).sort().map((name) => JSON.parse(readFileSync(join(topics, name), 'utf8')));
const pictures = collect(documents);
const ofType = (type) => pictures.filter(({ scene }) => scene.type === type);
const free = {
    'apple-table': [0, 400, 1200, 790],
    'magnifier-table': [0, 400, 1200, 790],
    'leap-board': [62, 310, 1138, 706],
    'library-board': [62, 396, 1138, 892],
    'compare-board': [66, 406, 1138, 892],
    'fruit-board': [62, 394, 1138, 890],
    'reading-board': [60, 373, 1138, 884],
    'search-board': [64, 398, 1140, 890],
};
const inks = { '5 ta': 113, '4 ta': 114, '1 ta': 99, '2 ta ortdi': 265, 'yana 4 ta': 272 };

const elements = (markup) => [...markup.matchAll(/<(rect|circle|line|path|text|image)\b([^>]*?)(?:\/>|>([^<]*)<\/text>)/g)].map(([, name, raw, content]) => ({
    name,
    content,
    ...Object.fromEntries([...raw.matchAll(/([\w-]+)="([^"]*)"/g)].map(([, key, value]) => [key, value])),
}));
const role = (list, name) => list.filter((element) => element['data-role'] === name);
const near = (actual, expected, message) => assert.ok(Math.abs(actual - expected) < 0.05, `${message}: ${actual} is not ${expected}`);
const numbers = (element, ...keys) => keys.map((key) => Number(element[key]));
const rectOf = (element) => {
    const [x, y, width, height] = numbers(element, 'x', 'y', 'width', 'height');

    return [x, y, x + width, y + height];
};
const overlap = (a, b) => a[0] < b[2] && b[0] < a[2] && a[1] < b[3] && b[1] < a[3];
const columnOf = (element) => {
    const found = element.d.match(/^M([\d.]+) ([\d.]+)V([\d.]+)A([\d.]+) [\d.]+ 0 0 1 ([\d.]+) ([\d.]+)H([\d.]+)A[\d.]+ [\d.]+ 0 0 1 ([\d.]+) ([\d.]+)V([\d.]+)Z$/);
    assert.ok(found, element.d);
    const [x, floor, , radius, , y, , right, , end] = found.slice(1).map(Number);
    assert.ok(radius <= 10);
    near(end, floor, 'the two feet of a column');

    return { ...element, x, y, width: Number((right - x).toFixed(1)), height: floor - y };
};

function bounds(element) {
    if (element.name === 'rect' || element.name === 'image') {
        return rectOf(element);
    }
    if (element.name === 'line') {
        const [x1, y1, x2, y2] = numbers(element, 'x1', 'y1', 'x2', 'y2');

        return [Math.min(x1, x2), Math.min(y1, y2), Math.max(x1, x2), Math.max(y1, y2)];
    }
    if (element.name === 'text') {
        const [x, y] = numbers(element, 'x', 'y');
        const wide = widthOf(element.content);
        const left = x - { start: 0, middle: wide / 2, end: wide }[element['text-anchor']];

        return [left, y - SIZE * 0.73, left + wide, y + (/[gjpqy]/.test(element.content) ? SIZE * 0.22 : 0)];
    }
    if (element['data-role'] === 'bar' || element['data-role'] === 'difference') {
        return rectOf(columnOf(element));
    }
    const arc = element.d.match(/^M([\d.]+) ([\d.]+)A[\d.]+ ([\d.]+) 0 0 1 ([\d.]+) [\d.]+$/);
    if (arc) {
        const [from, line, rise, to] = arc.slice(1).map(Number);

        return [from, line - rise, to, line];
    }
    const axis = element.d.match(/^M([\d.]+) ([\d.]+)V([\d.]+)H([\d.]+)$/);
    assert.ok(axis, element.d);
    const [left, top, bottom, right] = axis.slice(1).map(Number);

    return [left, top, right, bottom];
}

const multiples = (step, max) => Array.from({ length: Math.floor(max / step) + 1 }, (_, i) => i * step);

function checkGroups(scene, label = '') {
    const list = elements(svg(scene));
    const rest = scene.total - scene.made * scene.size;
    const dots = role(list, 'dot');
    const inGroup = (group) => dots.filter((dot) => dot['data-group'] === String(group));
    const boxes = role(list, 'box');
    const hintBoxes = role(list, 'hint-box');
    const pills = role(list, 'pill');
    const inside = (dot, box) => {
        const [left, top, right, bottom] = rectOf(dot);
        const [x1, y1, x2, y2] = rectOf(box);

        return left > x1 && right < x2 && top > y1 && bottom < y2;
    };

    assert.equal(dots.length, scene.total, `${label} draws every apple once`);
    assert.ok(dots.every((dot) => dot.name === 'image' && dot.href === 'art:apple'));
    assert.equal(boxes.length, scene.made);
    assert.equal(new Set(boxes.map((box) => `${box.width}x${box.height}`)).size, 1);
    boxes.forEach((box, i) => {
        assert.equal(inGroup(i).length, scene.size);
        assert.ok(inGroup(i).every((dot) => inside(dot, box)));
    });
    assert.equal(hintBoxes.length, scene.hint ? 1 : 0);
    assert.equal(inGroup('hint').length, scene.hint ? scene.size : 0);
    assert.ok(hintBoxes.every((box) => box['stroke-dasharray']));
    assert.ok(inGroup('hint').every((dot) => inside(dot, hintBoxes[0])));
    assert.equal(inGroup('rest').length, scene.hint ? rest - scene.size : rest);
    assert.ok(inGroup('rest').every((dot) => !boxes.concat(hintBoxes).some((box) => overlap(rectOf(dot), rectOf(box)))));
    assert.ok(dots.every((dot) => Number(dot.width) >= 66));
    dots.forEach((dot, i) => {
        assert.ok(dots.slice(i + 1).every((other) => !overlap(rectOf(dot), rectOf(other))), `${label} apples overlap`);
        assert.ok(pills.every((pill) => !overlap(rectOf(dot), rectOf(pill))), `${label} an apple under a label`);
    });
    pills.forEach((pill, i) => {
        assert.ok(pills.slice(i + 1).every((other) => !overlap(rectOf(pill), rectOf(other))), `${label} labels overlap`);
        assert.equal(pill.y, pills[0].y, `${label} labels on one line`);
    });
    const words = list.filter((node) => ['count', 'more', 'rest'].includes(node['data-role']) && node.name === 'text');
    assert.equal(pills.length, words.length);
    words.forEach((word, i) => {
        const [left, top, right, bottom] = rectOf(pills[i]);
        const ink = inks[word.content] ?? widthOf(word.content);
        assert.ok(widthOf(word.content) >= ink - 4, `${label} ${word.content} is measured too narrow`);
        assert.ok(right - left >= ink + 24, `${label} ${word.content} spills out of its label`);
        near(Number(word.x), (left + right) / 2, 'label middle');
        assert.ok(Number(word.y) > top && Number(word.y) < bottom);
    });
    const framed = boxes.concat(hintBoxes);
    pills.forEach((pill, i) => {
        const [left, top, right, bottom] = rectOf(pill);
        framed.forEach((box, own) => {
            assert.ok(own === i || !overlap([left - 16, top, right + 16, bottom], rectOf(box)), `${label} ${words[i].content} crowds a box that is not its own`);
        });
        assert.ok(left >= 24 && right <= WIDTH - 24, `${label} ${words[i].content} is too near the side`);
    });
    const yana = words.findIndex((word) => word['data-role'] === 'more');
    if (yana >= 0 && yana + 1 < pills.length) {
        assert.ok(rectOf(pills[yana + 1])[0] - rectOf(pills[yana])[2] >= 16, `${label} the two last labels touch`);
    }
    boxes.concat(hintBoxes).forEach((box, i) => near(Number(box.x) + Number(box.width) / 2, Number(words[i].x), 'label over its box'));
    assert.deepEqual(role(list, 'count').filter((node) => node.name === 'text').map((node) => node.content), Array(scene.made).fill(`${scene.size} ta`));
    assert.deepEqual(role(list, 'more').map((node) => node.content), scene.hint ? [`yana ${scene.size} ta`] : []);
    assert.deepEqual(role(list, 'rest').map((node) => node.content), rest === 0 ? [] : [scene.hint ? `${rest - scene.size} ta` : `${rest} ta ortdi`]);
}

function checkJumps(scene) {
    const list = elements(svg(scene));
    const ticks = role(list, 'tick');
    const at = (value) => Number(ticks.find((tick) => tick['data-value'] === String(value)).x1);
    const whole = Math.floor(scene.to / scene.step);
    const rest = scene.to - whole * scene.step;

    assert.deepEqual(ticks.map((tick) => Number(tick['data-value'])), multiples(1, scene.max));
    ticks.forEach((tick) => near(Number(tick.x1) - at(0), (at(scene.max) - at(0)) * Number(tick['data-value']) / scene.max, 'tick place'));
    assert.deepEqual(role(list, 'axis-label').map((node) => Number(node.content)), multiples(scene.step, scene.max));
    role(list, 'axis-label').forEach((node) => near(Number(node.x), at(node.content), 'label place'));
    assert.deepEqual(role(list, 'arc').map((arc) => [Number(arc['data-from']), Number(arc['data-to'])]), Array.from({ length: whole }, (_, i) => [i * scene.step, (i + 1) * scene.step]));
    assert.deepEqual(role(list, 'arc-label').map((node) => node.content), Array(whole).fill(`+${scene.step}`));
    assert.deepEqual(role(list, 'rest-arc').map((arc) => [Number(arc['data-from']), Number(arc['data-to'])]), rest ? [[whole * scene.step, scene.to]] : []);
    assert.deepEqual(role(list, 'rest-label').map((node) => node.content), rest ? [`+${rest}`] : []);
    assert.deepEqual(role(list, 'to-label').map((node) => node.content), rest ? [String(scene.to)] : []);
    role(list, 'to-label').forEach((node) => near(Number(node.x), at(scene.to), 'place of the end number'));
    role(list, 'arc').concat(role(list, 'rest-arc')).forEach((arc) => {
        const [, from, to] = arc.d.match(/^M([\d.]+) .* ([\d.]+) [\d.]+$/);
        near(Number(from), at(arc['data-from']), 'arc start');
        near(Number(to), at(arc['data-to']), 'arc end');
    });
}

function checkBars(scene) {
    const list = elements(svg(scene));
    const grid = role(list, 'grid');
    const level = (value) => Number(grid.find((line) => line['data-value'] === String(value)).y1);
    const floor = level(0);
    const axis = floor - level(scene.max);
    const rects = role(list, 'bar').map(columnOf);
    const labels = role(list, 'axis-label');
    const values = scene.bars.map(({ value }) => String(value));

    assert.ok(axis > 0);
    assert.deepEqual(labels.map((node) => Number(node.content)), multiples(scene.step, scene.max));
    labels.forEach((node) => {
        near(floor - level(node.content), axis * Number(node.content) / scene.max, 'grid line place');
        near(Number(node.y) - level(node.content), Number(labels[0].y) - floor, 'label place');
    });
    assert.deepEqual(rects.map((rect) => rect['data-name']), scene.bars.map(({ name }) => name));
    assert.equal(new Set(rects.map((rect) => rect.width)).size, 1);
    rects.forEach((rect, i) => {
        near(Number(rect.height), axis * scene.bars[i].value / scene.max, `height of ${scene.bars[i].name}`);
        near(Number(rect.y) + Number(rect.height), floor, `foot of ${scene.bars[i].name}`);
    });
    assert.deepEqual(list.filter((node) => node.name === 'text' && node['data-role'] !== 'axis-label' && values.includes(node.content)), []);
    assert.deepEqual(role(list, 'name').map((node) => node.content), scene.bars.map(({ name }) => name));
    assert.deepEqual(role(list, 'unit').map((node) => node.content), [scene.unit.replaceAll('&', '&amp;')]);

    const icons = role(list, 'icon');
    assert.deepEqual(icons.map((icon) => icon.href), scene.bars.filter((bar) => bar.icon).map((bar) => `art:${bar.icon}`));
    icons.forEach((icon) => {
        const i = scene.bars.findIndex((bar) => bar.name === icon['data-name']);
        const name = role(list, 'name')[i];
        assert.equal(Number(icon.height), 70);
        assert.equal(name['text-anchor'], 'start');
        assert.ok(Number(icon.x) + Number(icon.width) < Number(name.x));
        near((Number(icon.x) + Number(name.x) + widthOf(name.content)) / 2, rects[i].x + rects[i].width / 2, 'icon and name centred');
        assert.ok(Number(icon.y) > floor);
    });
    for (let i = 1; i < labels.length; i += 1) {
        assert.ok(Number(labels[i - 1].y) - Number(labels[i].y) >= 62, 'axis numbers apart');
    }

    const value = (name) => scene.bars.find((bar) => bar.name === name).value;
    const marked = labels.filter((node) => node.fill === '#B54708').map((node) => Number(node.content));
    assert.deepEqual(marked, scene.guide ? [value(scene.guide)] : []);
    assert.equal(role(list, 'guide').length, scene.guide ? 1 : 0);
    role(list, 'guide').forEach((line) => {
        near(Number(line.y1), level(value(scene.guide)), 'guide level');
        near(Number(line.x2), Number(rects.find((rect) => rect['data-name'] === scene.guide).x), 'guide end');
    });
    assert.equal(role(list, 'difference').length, scene.compare ? 1 : 0);
    if (scene.compare) {
        const [low, high] = scene.compare.map(value);
        const [difference] = role(list, 'difference').map(columnOf);
        near(Number(difference.y), level(high), 'top of the difference');
        near(Number(difference.height), axis * (high - low) / scene.max, 'size of the difference');
        near(Number(role(list, 'across')[0].y1), level(low), 'level of the dashed line');
        assert.deepEqual(role(list, 'division').map((line) => Number(line['data-value'])), multiples(scene.step, high - low).slice(0, -1).map((extra) => low + extra));
        role(list, 'division').forEach((line) => near(Number(line.y1), level(line['data-value']), 'place of a line inside the difference'));
    }
}

describe('maths picture generator', () => {
    it('builds every scene of the real files with type no smaller than 60', () => {
        assert.ok(pictures.length >= 8);

        for (const { file, scene } of pictures) {
            const markup = svg(scene);
            const texts = elements(markup).filter((node) => node.name === 'text');

            if (scene.type === 'strip') {
                assert.equal(texts.length, 0, file);
                assert.equal(elements(markup).length, 1, file);
                assert.match(markup, new RegExp(`^<svg [^>]*viewBox="0 0 1200 ${scene.height ?? 540}"`), file);
                continue;
            }

            assert.match(markup, new RegExp(`^<svg [^>]*viewBox="0 0 ${WIDTHS[scene.type]} ${HEIGHTS[scene.type]}"`), file);
            assert.ok(texts.length > 0, file);
            assert.equal(texts.length, markup.split('<text').length - 1, file);
            const least = scene.type === 'cover' ? 32 : 60;
            assert.ok(SIZE >= 60 && texts.every((node) => Number(node['font-size']) >= least), file);
        }
    });

    it('draws the apples of every group scene', () => {
        const table = (scene) => ({ type: 'groups', art: 'apple-table', ...scene });

        assert.equal(ofType('groups').length, 2);
        ofType('groups').forEach(({ file, scene }) => checkGroups(scene, file));
        checkGroups(table({ total: 14, size: 6, made: 2 }));
        checkGroups(table({ total: 11, size: 3, made: 3, hint: false }));
        checkGroups(table({ total: 12, size: 4, made: 3 }));
        assert.throws(() => svg(table({ total: 9, size: 5, made: 2 })), /at most total/);
    });

    it('keeps everything with mathematics inside the free area of its art', () => {
        for (const { file, scene } of pictures.filter(({ scene: { type } }) => type !== 'strip' && type !== 'cover')) {
            const [left, top, right, bottom] = free[scene.art];
            const [ground, ...drawn] = elements(svg(scene));

            assert.equal(ground.href, `art:${scene.art}`, file);
            assert.ok(drawn.length > 5, file);

            for (const element of drawn) {
                const box = bounds(element);
                assert.ok(box[0] >= left && box[1] >= top && box[2] <= right && box[3] <= bottom, `${file}: ${element['data-role'] ?? element.name} ${box.map(Math.round)}`);
            }
        }
    });

    it('gives every topic a cover that repeats its lesson and hides nobody', () => {
        const people = { 'orchard-thinking': 262, 'orchard-teacher': 258 };

        assert.equal(ofType('cover').length, documents.length);

        for (const { cover, hero } of documents) {
            const [ground, card, ...drawn] = elements(svg(cover.scene));
            const [left, top, right, bottom] = rectOf(card);

            assert.deepEqual(rectOf(ground), [0, 0, 640, 360]);
            assert.ok(left > people[cover.scene.art] && top >= 16 && right <= 624 && bottom <= 344, cover.file);

            if (cover.scene.text !== undefined) {
                const [line] = drawn;
                const wide = widthOf(line.content) * Number(line['font-size']) / SIZE;
                assert.equal(line.content, `${hero.picture.scene.total} : ${hero.picture.scene.size} = ?`);
                assert.ok(Number(line.x) - wide / 2 >= left + 16 && Number(line.x) + wide / 2 <= right - 16);
                continue;
            }

            const { chart } = cover.scene;
            const bars = role(drawn, 'bar').map(columnOf);
            const axis = bounds(role(drawn, 'axis')[0]);
            const [ceiling, floor] = [chart.max, 0].map((value) => Number(role(drawn, 'grid').find((line) => line['data-value'] === String(value)).y1));
            assert.deepEqual([chart.step, chart.max, chart.values], [hero.picture.scene.step, hero.picture.scene.max, hero.picture.scene.bars.map(({ value }) => value)]);
            assert.deepEqual(role(drawn, 'axis-label').map(({ content }) => content), ['0', String(chart.max)]);
            bars.forEach((bar, i) => {
                near(bar.height, (floor - ceiling) * chart.values[i] / chart.max, 'height of a bar');
                assert.ok(bar.x > axis[0] && bar.x + bar.width < axis[2] && (i === 0 || bar.x > bars[i - 1].x + bars[i - 1].width));
            });
            assert.ok(axis[0] - 12 - widthOf('10') * 32 / SIZE > left + 5 && axis[1] > top && axis[2] < right && axis[3] < bottom);
        }

        assert.throws(() => svg({ type: 'cover', art: 'orchard-thinking' }), /line of text or a chart/);
        assert.throws(() => svg({ type: 'cover', art: 'orchard-thinking', text: '17 : 5 = 3 (qold. 2)' }), /too long/);
        assert.throws(() => svg({ type: 'cover', art: 'orchard-teacher', chart: { step: 2, max: 10, values: [12] } }), /between 0 and max/);
    });

    it('refuses an art that its type does not know', () => {
        const jumps = { type: 'jumps', to: 17, step: 5, max: 20 };

        assert.throws(() => svg(jumps), /unknown art/);
        assert.throws(() => svg({ ...jumps, art: 'apple-table' }), /unknown art/);
        assert.throws(() => svg({ type: 'strip', art: 'leap-board' }), /unknown art/);
        assert.throws(() => svg({ type: 'strip', art: 'orchard-tug', top: 136 }), /leaves the art/);
        assert.throws(() => svg({ type: 'strip', art: 'orchard-tug', height: 675 }), /leaves the art/);
        assert.throws(() => svg({ type: 'strip', art: 'orchard-tug', height: 300 }), /too small/);
    });

    it('keeps the committed pictures within their byte limits', () => {
        assert.equal(pictures.filter(({ scene }) => scene.type === 'strip').length, 5);

        for (const { file, scene } of pictures) {
            const bytes = readFileSync(join(images, file)).length;
            assert.ok(bytes <= ({ strip: 85000, cover: 40000 }[scene.type] ?? 125000), `${file} is ${bytes} bytes`);
        }
    });

    it('draws one arc for each whole step and one for the rest', () => {
        ofType('jumps').forEach(({ scene }) => checkJumps(scene));
        checkJumps({ type: 'jumps', art: 'leap-board', to: 15, step: 5, max: 20 });
        checkJumps({ type: 'jumps', art: 'leap-board', to: 11, step: 3, max: 12 });
    });

    it('draws every bar to scale and writes no value on it', () => {
        assert.ok(ofType('bars').length >= 5);
        ofType('bars').forEach(({ scene }) => checkBars(scene));
    });

    it('refuses one file name with two different scenes', () => {
        const picture = (to) => ({ file: 'a-v1.webp', scene: { type: 'jumps', art: 'leap-board', to, step: 5, max: 20 } });

        assert.equal(collect([{ hero: picture(17), own: picture(17) }]).length, 1);
        assert.throws(() => collect([{ hero: picture(17) }, { steps: [picture(18)] }]), /a-v1\.webp has two different scenes/);
    });

    it('passes the committed pictures and names a changed, a missing and a left-over one', () => {
        const root = mkdtempSync(join(tmpdir(), 'maths-pictures-'));
        const check = () => spawnSync(process.execPath, [script, '--check'], { cwd: root, encoding: 'utf8' });

        try {
            for (const path of [script, topics, manifest, images, art, 'public/fonts/app-onest']) {
                mkdirSync(dirname(join(root, path)), { recursive: true });
                cpSync(resolve(path), join(root, path), { recursive: true });
            }
            const untouched = check();
            assert.equal(untouched.status, 0, untouched.stdout + untouched.stderr);

            const redrawn = readFileSync(join(root, art, 'leap-board.webp'));
            writeFileSync(join(root, art, 'leap-board.webp'), Buffer.concat([redrawn, Buffer.from([0])]));
            const stale = check();
            assert.equal(stale.status, 1, stale.stdout + stale.stderr);
            assert.equal(stale.stdout.trim(), `outdated: ${images}/remainder-number-line-v1.webp`);
            writeFileSync(join(root, art, 'leap-board.webp'), redrawn);

            const [first, second] = pictures.map(({ file }) => file);
            const changed = readFileSync(join(root, images, first));
            changed[changed.length - 1] ^= 1;
            writeFileSync(join(root, images, first), changed);
            let run = check();
            assert.equal(run.status, 1, run.stdout + run.stderr);
            assert.equal(run.stdout.trim(), `outdated: ${images}/${first}`);

            cpSync(resolve(images, first), join(root, images, first));
            rmSync(join(root, images, second));
            writeFileSync(join(root, images, 'old-v0.webp'), 'old');
            run = check();
            assert.equal(run.status, 1, run.stdout + run.stderr);
            assert.deepEqual(run.stdout.trim().split('\n'), [`missing: ${images}/${second}`, `left over: ${images}/old-v0.webp`]);
        } finally {
            rmSync(root, { recursive: true, force: true });
        }
    });
});
