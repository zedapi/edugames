import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { cpSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { describe, it } from 'node:test';
import { changedSinceApproval } from '../../scripts/approve-live-show.mjs';

const build = 'scripts/build-live-show-questions.mjs';
const script = 'scripts/approve-live-show.mjs';
const questions = 'realtime/live/show/questions';
const stage = 'realtime/live/stage/show';
const run = (root, ...args) => spawnSync(process.execPath, args, { cwd: root, encoding: 'utf8' });
const read = (root, file) => readFileSync(join(root, file), 'utf8');
const change = (root, file, from, to) => {
    const before = read(root, file);

    assert.ok(before.includes(from), file);
    writeFileSync(join(root, file), before.replace(from, to));
};

const inCopy = (work) => {
    const root = mkdtempSync(join(tmpdir(), 'show-approval-'));

    try {
        [build, script, 'database/official-sets', questions, `${stage}/words`, `${stage}/art`]
            .forEach((part) => cpSync(resolve(part), join(root, part), { recursive: true }));
        writeFileSync(join(root, questions, 'approved.json'), '{}\n');
        work(root);
    } finally {
        rmSync(root, { recursive: true, force: true });
    }
};

describe('approval of the bot tournament', () => {
    it('still belongs to the committed files of every approved language', () => {
        assert.deepEqual(changedSinceApproval(), []);
    });

    it('is lost with any change of what the language shows, and says how to give it again', () => inCopy((root) => {
        const [easy] = JSON.parse(read(root, `${questions}/uz.json`)).easy;
        const changes = [
            [`${questions}/uz.json`, '"correct":0', '"correct":1'],
            [`${questions}/struck.json`, '[]', `["${easy.id}"]`],
            [`${stage}/words/uz.json`, 'Botlar turniri', 'Robotlar turniri'],
            [`${stage}/art/qr-uz.svg`, '</svg>', '<g/></svg>'],
        ];

        ['uz', 'en'].forEach((locale) => assert.equal(run(root, script, locale).status, 0));
        assert.deepEqual(Object.keys(JSON.parse(read(root, `${questions}/approved.json`))), ['uz', 'en']);
        assert.deepEqual(changedSinceApproval(root), []);

        changes.forEach(([file, from, to]) => {
            const before = read(root, file);

            change(root, file, from, to);

            const lost = changedSinceApproval(root);

            assert.equal(lost.length, 1, file);
            assert.match(lost[0], /^uz: .*--review=uz .*node scripts\/approve-live-show\.mjs uz$/);
            writeFileSync(join(root, file), before);
            assert.deepEqual(changedSinceApproval(root), []);
        });
    }));

    it('is given again to a file with a question struck out', () => inCopy((root) => {
        const [{ id }] = JSON.parse(read(root, `${questions}/uz.json`)).easy;

        run(root, script, 'uz');
        change(root, `${questions}/struck.json`, '[]', `["${id}"]`);

        const early = run(root, script, 'uz');

        assert.notEqual(early.status, 0);
        assert.match(early.stderr, /uz\.json is out of date, run: node scripts\/build-live-show-questions\.mjs/);
        assert.equal(run(root, build).status, 0);
        assert.equal(changedSinceApproval(root).length, 1);
        assert.equal(run(root, script, 'uz').status, 0);
        assert.deepEqual(changedSinceApproval(root), []);
        assert.deepEqual(JSON.parse(read(root, `${questions}/approved.json`)).uz.struck, [id]);
    }));

    it('needs the name of one of the five languages', () => inCopy((root) => {
        [[], ['fr']].forEach((args) => assert.notEqual(run(root, script, ...args).status, 0));
        assert.equal(read(root, `${questions}/approved.json`), '{}\n');
        writeFileSync(join(root, questions, 'approved.json'), '{"fr":""}');
        assert.throws(() => changedSinceApproval(root), /name one language: uz, en, ru, de, es/);
    }));
});
