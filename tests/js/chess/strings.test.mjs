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
    // noteSlow() builds its pair from the wait it was armed for, so the regex above
    // cannot see them.
    ...['slow', 'slow_hint', 'slow_guard'].flatMap((key) => [`bot.${key}_title`, `bot.${key}_text`]),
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

test('each wait the coach can be armed for says what it is waiting for', () => {
    const strings = lang('en');
    const titles = ['slow', 'slow_hint', 'slow_guard'].map((key) => strings.bot[`${key}_title`]);

    // One pair over three waits told a player a move was coming while their own strip
    // read "Your turn": the hint path is the player's move.
    assert.equal(new Set(titles).size, 3);
    assert.match(strings.bot.slow_hint_text, /hint/i);
    assert.match(strings.bot.slow_guard_text, /check/i);
    assert.ok(!/hint/i.test(strings.bot.slow_text));
});

test('every wait names the copy it arms, so none of them falls back to the move note', () => {
    const source = readFileSync('resources/chess/bot.js', 'utf8');
    const calls = [...source.matchAll(/noteSlow\(([^)]*)\)/g)]
        .map((match) => match[1].trim())
        .filter((argument) => !argument.startsWith('key ='));

    // Static, because driving the three waits needs the served app and the QA kit; the
    // card's own text is covered above. What this pins is the wiring: an unkeyed call
    // silently prints the move note on the hint and guard paths.
    assert.equal(calls.length, 3);
    assert.deepEqual(calls.sort(), ["'slow'", "'slow_guard'", "'slow_hint'"]);
});

test('the scripts hold no console or debugger statement', () => {
    readdirSync('resources/chess').filter((name) => name.endsWith('.js')).forEach((name) => {
        const source = readFileSync(`resources/chess/${name}`, 'utf8');
        assert.ok(!/\bconsole\.|\bdebugger\b/.test(source), name);
    });
});
