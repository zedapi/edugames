import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { cpSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { describe, it } from 'node:test';

const script = 'scripts/build-picture-sets.mjs';
const setsDir = 'database/official-sets/uz';
const files = readdirSync(resolve(setsDir)).filter((name) => name.startsWith('math-uz-picture-') && name.endsWith('.json'));
const picturesDir = 'database/official-sets/pictures';
const manifest = 'scripts/picture-sets/drawn.json';
const PIZZA_PICTURES = ['10', '11', '15', '20'];
const build = (root, ...args) => spawnSync(process.execPath, [script, ...args], { cwd: root, encoding: 'utf8' });
const check = (root) => build(root, '--check');

const inCopy = (work) => {
    const root = mkdtempSync(join(tmpdir(), 'picture-sets-'));

    try {
        mkdirSync(join(root, setsDir), { recursive: true });
        mkdirSync(join(root, 'scripts'));
        cpSync(resolve(script), join(root, script));
        cpSync(resolve('scripts/picture-sets'), join(root, 'scripts/picture-sets'), { recursive: true });
        cpSync(resolve(picturesDir), join(root, picturesDir), { recursive: true });
        files.forEach((name) => cpSync(resolve(setsDir, name), join(root, setsDir, name)));
        work(root);
    } finally {
        rmSync(root, { recursive: true, force: true });
    }
};

describe('picture set generator', () => {
    it('matches the fifteen committed sets', () => {
        assert.equal(files.length, 15);

        const run = check(resolve('.'));

        assert.equal(run.status, 0, run.stdout + run.stderr);
    });

    it('fails on a set with one changed option and names it', () => inCopy((root) => {
        const untouched = check(root);

        assert.equal(untouched.status, 0, untouched.stdout + untouched.stderr);

        const drifted = join(root, setsDir, 'math-uz-picture-pizza.json');
        const set = JSON.parse(readFileSync(drifted, 'utf8'));
        set.questions[0].options[0] += '0';
        writeFileSync(drifted, `${JSON.stringify(set, null, 2)}\n`);

        const run = check(root);

        assert.equal(run.status, 1, run.stdout + run.stderr);
        assert.equal(run.stdout.trim(), `differs: ${setsDir}/math-uz-picture-pizza.json`);
    }));

    it('fails when a price moves the answers but not the pictures', () => inCopy((root) => {
        const source = join(root, 'scripts/picture-sets/boards.mjs');
        const before = readFileSync(source, 'utf8');
        const after = before.replace(/pizza: 72000/, 'pizza: 75000');

        assert.notEqual(after, before);
        writeFileSync(source, after);
        assert.equal(build(root).status, 0);

        const run = check(root);

        assert.equal(run.status, 1, run.stdout + run.stderr);
        assert.deepEqual(run.stdout.trim().split('\n'), PIZZA_PICTURES.map((number) => `differs: ${picturesDir}/math-uz-board-shop-${number}.webp`));

        const other = build(root, '--draw=math-uz-picture-counting');

        assert.equal(other.status, 0, other.stdout + other.stderr);
        assert.match(other.stdout, /^0 pictures drawn$/m);
        assert.equal(check(root).status, 1);
    }));

    it('fails when two pictures are swapped and names both', () => inCopy((root) => {
        const swapped = ['math-uz-board-time-01.webp', 'math-uz-count-01.webp'];
        const contents = swapped.map((name) => readFileSync(join(root, picturesDir, name)));
        swapped.forEach((name, i) => writeFileSync(join(root, picturesDir, name), contents[1 - i]));

        const run = check(root);

        assert.equal(run.status, 1, run.stdout + run.stderr);
        assert.deepEqual(run.stdout.trim().split('\n').sort(), swapped.map((name) => `differs: ${picturesDir}/${name}`));
    }));

    it('draws nothing again while no scene has changed', () => inCopy((root) => {
        const run = build(root, '--draw');

        assert.equal(run.status, 0, run.stdout + run.stderr);
        assert.match(run.stdout, /^0 pictures drawn$/m);
        assert.equal(readFileSync(join(root, manifest), 'utf8'), readFileSync(resolve(manifest), 'utf8'));
        assert.equal(build(root, '--draw=math-uz-picture-nothing').status, 1);
    }));
});
