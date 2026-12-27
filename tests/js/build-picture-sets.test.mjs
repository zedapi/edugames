import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { cpSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { describe, it } from 'node:test';

const script = 'scripts/build-picture-sets.mjs';
const setsDir = 'database/official-sets/uz';
const files = readdirSync(resolve(setsDir)).filter((name) => name.startsWith('math-uz-picture-') && name.endsWith('.json'));
const check = (root) => spawnSync(process.execPath, [script, '--check'], { cwd: root, encoding: 'utf8' });

describe('picture set generator', () => {
    it('matches the eleven committed sets', () => {
        assert.equal(files.length, 11);

        const run = check(resolve('.'));

        assert.equal(run.status, 0, run.stdout + run.stderr);
    });

    it('fails on a set with one changed option and names it', () => {
        const root = mkdtempSync(join(tmpdir(), 'picture-sets-'));

        try {
            mkdirSync(join(root, setsDir), { recursive: true });
            mkdirSync(join(root, 'scripts'));
            cpSync(resolve(script), join(root, script));
            cpSync(resolve('scripts/picture-sets'), join(root, 'scripts/picture-sets'), { recursive: true });
            files.forEach((name) => cpSync(resolve(setsDir, name), join(root, setsDir, name)));

            const untouched = check(root);

            assert.equal(untouched.status, 0, untouched.stdout + untouched.stderr);

            const drifted = join(root, setsDir, 'math-uz-picture-pizza.json');
            const set = JSON.parse(readFileSync(drifted, 'utf8'));
            set.questions[0].options[0] += '0';
            writeFileSync(drifted, `${JSON.stringify(set, null, 2)}\n`);

            const run = check(root);

            assert.equal(run.status, 1, run.stdout + run.stderr);
            assert.equal(run.stdout.trim(), `differs: ${setsDir}/math-uz-picture-pizza.json`);
        } finally {
            rmSync(root, { recursive: true, force: true });
        }
    });
});
