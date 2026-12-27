import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { cpSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { describe, it } from 'node:test';
import { HEIGHTS, SIZE, WIDTH, collect, svg } from '../../scripts/build-maths-pictures.mjs';

const script = 'scripts/build-maths-pictures.mjs';
const topics = 'resources/data/maths/uz/topics';
const manifest = 'resources/data/maths/pictures.json';
const images = 'public/images/maths';
const documents = readdirSync(topics).filter((name) => name.endsWith('.json')).sort().map((name) => JSON.parse(readFileSync(join(topics, name), 'utf8')));
const pictures = collect(documents);
const ofType = (type) => pictures.filter(({ scene }) => scene.type === type);

const elements = (markup) => [...markup.matchAll(/<(rect|circle|line|path|text)\b([^>]*?)(?:\/>|>([^<]*)<\/text>)/g)].map(([, name, raw, content]) => ({
    name,
    content,
    ...Object.fromEntries([...raw.matchAll(/([\w-]+)="([^"]*)"/g)].map(([, key, value]) => [key, value])),
}));
const role = (list, name) => list.filter((element) => element['data-role'] === name);
const near = (actual, expected, message) => assert.ok(Math.abs(actual - expected) < 0.05, `${message}: ${actual} is not ${expected}`);
const multiples = (step, max) => Array.from({ length: Math.floor(max / step) + 1 }, (_, i) => i * step);

function checkGroups(scene, label = '') {
    const list = elements(svg(scene));
    const rest = scene.total - scene.made * scene.size;
    const dots = role(list, 'dot');
    const inGroup = (group) => dots.filter((dot) => dot['data-group'] === String(group));
    const boxes = role(list, 'box');
    const hintBoxes = role(list, 'hint-box');
    const inside = (dot, box) => Number(dot.cx) - Number(dot.r) > Number(box.x) && Number(dot.cx) + Number(dot.r) < Number(box.x) + Number(box.width)
        && Number(dot.cy) - Number(dot.r) > Number(box.y) && Number(dot.cy) + Number(dot.r) < Number(box.y) + Number(box.height);

    assert.equal(dots.length, scene.total, `${label} draws every dot once`);
    assert.equal(boxes.length, scene.made);
    assert.equal(new Set(boxes.map((box) => `${box.width}x${box.height}`)).size, 1);
    boxes.forEach((box, i) => {
        assert.equal(inGroup(i).length, scene.size);
        assert.ok(inGroup(i).every((dot) => inside(dot, box)));
    });
    assert.equal(hintBoxes.length, scene.hint ? 1 : 0);
    assert.equal(inGroup('hint').length, scene.hint ? scene.size : 0);
    assert.ok(inGroup('hint').every((dot) => dot.fill === 'none' && inside(dot, hintBoxes[0])));
    assert.equal(inGroup('rest').length, scene.hint ? rest - scene.size : rest);
    assert.ok(inGroup('rest').every((dot) => !boxes.concat(hintBoxes).some((box) => inside(dot, box))));
    assert.ok(dots.every((dot) => Number(dot.r) * 2 + Number(dot['stroke-width'] ?? 0) >= 56));
    assert.deepEqual(role(list, 'count').map((node) => node.content), Array(scene.made).fill(`${scene.size} ta`));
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
    const rects = role(list, 'bar');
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

    const value = (name) => scene.bars.find((bar) => bar.name === name).value;
    const marked = labels.filter((node) => node.fill === '#C2540A').map((node) => Number(node.content));
    assert.deepEqual(marked, scene.guide ? [value(scene.guide)] : []);
    assert.equal(role(list, 'guide').length, scene.guide ? 1 : 0);
    role(list, 'guide').forEach((line) => {
        near(Number(line.y1), level(value(scene.guide)), 'guide level');
        near(Number(line.x2), Number(rects.find((rect) => rect['data-name'] === scene.guide).x), 'guide end');
    });
    assert.equal(role(list, 'difference').length, scene.compare ? 1 : 0);
    if (scene.compare) {
        const [low, high] = scene.compare.map(value);
        const [difference] = role(list, 'difference');
        near(Number(difference.y), level(high), 'top of the difference');
        near(Number(difference.height), axis * (high - low) / scene.max, 'size of the difference');
        near(Number(role(list, 'across')[0].y1), level(low), 'level of the dashed line');
        assert.equal(role(list, 'division').length, (high - low) / scene.step - 1);
    }
}

describe('maths picture generator', () => {
    it('builds every scene of the real files with type no smaller than 60', () => {
        assert.ok(pictures.length >= 8);

        for (const { file, scene } of pictures) {
            const markup = svg(scene);
            const texts = elements(markup).filter((node) => node.name === 'text');

            assert.match(markup, new RegExp(`^<svg [^>]*viewBox="0 0 ${WIDTH} ${HEIGHTS[scene.type]}"`), file);
            assert.ok(texts.length > 0, file);
            assert.equal(texts.length, markup.split('<text').length - 1, file);
            assert.ok(SIZE >= 60 && texts.every((node) => Number(node['font-size']) >= 60), file);
        }
    });

    it('draws the dots of every group scene', () => {
        ofType('groups').forEach(({ file, scene }) => checkGroups(scene, file));
        checkGroups({ type: 'groups', total: 14, size: 6, made: 2 });
        checkGroups({ type: 'groups', total: 11, size: 3, made: 3, hint: false });
        checkGroups({ type: 'groups', total: 12, size: 4, made: 3 });
        assert.throws(() => svg({ type: 'groups', total: 9, size: 5, made: 2 }), /at most total/);
    });

    it('draws one arc for each whole step and one for the rest', () => {
        ofType('jumps').forEach(({ scene }) => checkJumps(scene));
        checkJumps({ type: 'jumps', to: 15, step: 5, max: 20 });
        checkJumps({ type: 'jumps', to: 11, step: 3, max: 12 });
    });

    it('draws every bar to scale and writes no value on it', () => {
        assert.ok(ofType('bars').length >= 5);
        ofType('bars').forEach(({ scene }) => checkBars(scene));
    });

    it('refuses one file name with two different scenes', () => {
        const picture = (to) => ({ file: 'a-v1.webp', scene: { type: 'jumps', to, step: 5, max: 20 } });

        assert.equal(collect([{ hero: picture(17), own: picture(17) }]).length, 1);
        assert.throws(() => collect([{ hero: picture(17) }, { steps: [picture(18)] }]), /a-v1\.webp has two different scenes/);
    });

    it('passes the committed pictures and names a changed, a missing and a left-over one', () => {
        const root = mkdtempSync(join(tmpdir(), 'maths-pictures-'));
        const check = () => spawnSync(process.execPath, [script, '--check'], { cwd: root, encoding: 'utf8' });

        try {
            for (const path of [script, topics, manifest, images, 'public/fonts/app-onest']) {
                mkdirSync(dirname(join(root, path)), { recursive: true });
                cpSync(resolve(path), join(root, path), { recursive: true });
            }
            const untouched = check();
            assert.equal(untouched.status, 0, untouched.stdout + untouched.stderr);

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
