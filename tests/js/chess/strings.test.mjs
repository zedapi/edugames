import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync, readdirSync} from 'node:fs';
import {execFileSync} from 'node:child_process';
import {CODES, REFUSALS} from '../../../resources/chess/coach.js';

const FILES = ['bot.js', 'bot-setup.js', 'evalbar.js', 'learn.js', 'lesson.js', 'review.js', 'play-shell.js'].map((name) => `resources/chess/${name}`);

function lang(locale) {
    const script = `echo json_encode(require 'lang/${locale}/chess_learning.php', JSON_UNESCAPED_UNICODE);`;
    return JSON.parse(execFileSync('php', ['-d', 'display_errors=0', '-r', script], {encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore']}));
}

function pick(strings, path) {
    return path.split('.').reduce((value, key) => (value === undefined ? undefined : value[key]), strings);
}

function flatten(value, prefix = '') {
    if (typeof value === 'string') {
        return [[prefix, value]];
    }
    return Object.entries(value).flatMap(([key, child]) => flatten(child, prefix ? `${prefix}.${key}` : key));
}

const staticKeys = new Set();
FILES.forEach((file) => {
    const source = readFileSync(file, 'utf8');
    for (const match of source.matchAll(/\bt\('([a-z_]+(?:\.[a-z_]+)+)'/g)) {
        staticKeys.add(match[1]);
    }
});

const dynamicKeys = [
    ...[1, 2, 3, 4, 5, 6].flatMap((level) => [`bot.levels.${level}.name`, `bot.levels.${level}.text`]),
    ...CODES.flatMap((code) => [`coach.${code}.title`, `coach.${code}.text`]),
    ...[...REFUSALS, 'thinking'].map((code) => `bot.refusal.${code}`),
    'bot.result.win_checkmate',
    'bot.result.loss_checkmate',
    'bot.result.draw_stalemate',
    'bot.result.draw_insufficient',
    'bot.result.draw_threefold',
    'bot.result.draw_fifty',
    'eval.white',
    'eval.black',
    'eval.material_white',
    'eval.material_black',
    'learn.groups.pieces',
    'learn.groups.rules',
    'learn.groups.first-mates',
];

['uz', 'en'].forEach((locale) => {
    test(`${locale}: every key the scripts read exists`, () => {
        const strings = lang(locale);
        [...staticKeys, ...dynamicKeys].forEach((key) => {
            assert.equal(typeof pick(strings, key), 'string', `${locale}: ${key}`);
            assert.ok(pick(strings, key).length > 0, `${locale}: ${key} is empty`);
        });
    });

    test(`${locale}: no stray ASCII-looking foreign script and a plain apostrophe`, () => {
        const text = readFileSync(`lang/${locale}/chess_learning.php`, 'utf8');
        assert.ok(!/[Ѐ-ӿ]/.test(text), 'no Cyrillic');
        assert.ok(!/[‘’ʻ]/.test(text), 'plain apostrophe only');
        assert.ok(!text.includes('﻿') && !text.includes('\r'), 'no BOM or CRLF');
    });
});

test('uz and en carry the same keys and the same placeholders', () => {
    const uz = new Map(flatten(lang('uz')));
    const en = new Map(flatten(lang('en')));
    assert.deepEqual([...uz.keys()].sort(), [...en.keys()].sort());
    const placeholders = (text) => (text.match(/:[a-z_]+/g) || []).sort().join(',');
    uz.forEach((text, key) => assert.equal(placeholders(text), placeholders(en.get(key)), key));
});

test('the scripts hold no console or debugger statement', () => {
    readdirSync('resources/chess').filter((name) => name.endsWith('.js')).forEach((name) => {
        const source = readFileSync(`resources/chess/${name}`, 'utf8');
        assert.ok(!/\bconsole\.|\bdebugger\b/.test(source), name);
    });
});
