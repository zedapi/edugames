import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { cpSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { describe, it } from 'node:test';
import { LOCALES, UNCLEAR_ALONE, UNSOLVABLE_IN_TIME, buildQuestions, mixed, questionId } from '../../scripts/build-live-show-questions.mjs';

const script = 'scripts/build-live-show-questions.mjs';
const sets = 'database/official-sets';
const questions = 'realtime/live/show/questions';
const AMOUNTS = { uz: [164, 152], en: [260, 258], ru: [260, 256], de: [157, 148], es: [160, 148] };
const json = (...parts) => JSON.parse(readFileSync(join(...parts), 'utf8'));
const run = (root, ...args) => spawnSync(process.execPath, [script, ...args], { cwd: root, encoding: 'utf8' });
const files = Object.fromEntries(LOCALES.map((locale) => [locale, json(resolve(questions), `${locale}.json`)]));
const replaced = json(resolve(questions), 'replaced.json');
const setsOf = (locale) => readdirSync(resolve(sets, locale)).filter((name) => name.endsWith('.json')).map((name) => json(resolve(sets, locale), name));

const inCopy = (work) => {
    const root = mkdtempSync(join(tmpdir(), 'show-questions-'));

    try {
        mkdirSync(join(root, 'scripts'));
        cpSync(resolve(script), join(root, script));
        LOCALES.forEach((locale) => cpSync(resolve(sets, locale), join(root, sets, locale), { recursive: true }));
        cpSync(resolve(questions), join(root, questions), { recursive: true });
        work(root);
    } finally {
        rmSync(root, { recursive: true, force: true });
    }
};

const solve = (text) => {
    const [, a, sign, b] = text.match(/^(\d+) ([+−×÷]) (\d+)$/);

    return { '+': +a + +b, '−': a - b, '×': a * b, '÷': a / b }[sign];
};

describe('questions of the bot tournament', () => {
    it('matches the five committed files', () => {
        const checked = run(resolve('.'), '--check');

        assert.equal(checked.status, 0, checked.stdout + checked.stderr);
        Object.entries(AMOUNTS).forEach(([locale, amounts]) => {
            assert.deepEqual([files[locale].easy.length, files[locale].medium.length], amounts, locale);
        });
    });

    it('leaves the sets of the ready lessons to their lessons', () => {
        const sources = Object.values(buildQuestions().uz).flat().map(({ source }) => source);

        assert.ok(setsOf('uz').some(({ source }) => source.startsWith('lesson-')));
        assert.deepEqual(sources.filter((source) => source.startsWith('lesson-')), []);
    });

    it('takes every question from a set of its level, changed only where a new text is listed, short and without a picture', () => {
        LOCALES.forEach((locale) => {
            const known = new Map(setsOf(locale)
                .filter(({ game_key: game }) => ['odd_one_out', 'tug_of_war'].includes(game))
                .flatMap((set) => set.questions.filter(({ image, options }) => !image && options.every((option) => typeof option === 'string'))
                    .map(({ prompt, options, correct_option: correct }) => {
                        const text = replaced[locale]?.[questionId(prompt, options)] ?? prompt;

                        return [`${set.level} ${JSON.stringify([text, options, correct])}`, set.game_key];
                    })));

            ['easy', 'medium'].forEach((level) => files[locale][level].forEach(({ id, text, options, correct }) => {
                const game = known.get(`${level} ${JSON.stringify([text, options, correct])}`);

                assert.ok(game, `${locale} ${text}`);
                assert.equal(id, questionId(text, options));
                assert.ok([...text].length <= 80 && options.every((option) => [...option].length <= 24), text);
                assert.ok(options.length === 3 || options.length === 4);
                assert.equal(new Set(options).size, options.length);
                assert.ok(game === 'odd_one_out' || /[\p{L}]{2}/u.test(text), text);
            }));
        });
    });

    it('holds no question twice in a language', () => {
        LOCALES.forEach((locale) => {
            const all = [...files[locale].easy, ...files[locale].medium];

            assert.equal(new Set(all.map(({ text, options }) => text + [...options].sort().join('|'))).size, all.length);
            assert.equal(new Set(all.map(({ id }) => id)).size, all.length);
        });
    });

    it('works out every question about four expressions again', () => {
        LOCALES.forEach((locale) => {
            const sums = [...files[locale].easy, ...files[locale].medium].filter(({ options }) => options.every((option) => /^\d+ [+−×÷] \d+$/.test(option)));

            assert.equal(sums.length, 60);
            sums.forEach(({ options, correct }) => {
                const values = options.map(solve);
                const others = values.filter((_, index) => index !== correct);

                assert.ok(new Set(others).size === 1 && others[0] !== values[correct], options.join(' | '));
            });
        });
    });

    it('never puts two questions of one set side by side, not even from the last to the first', () => {
        Object.entries(buildQuestions()).forEach(([locale, levels]) => Object.values(levels).forEach((list) => {
            list.forEach(({ source, text }, index) => assert.notEqual(source, list.at(index - 1).source, `${locale} ${text}`));
        }));

        const of = (source, amount) => Array.from({ length: amount }, (_, index) => ({ id: `${source}${index}`, source }));
        const uneven = mixed([...of('a', 6), ...of('b', 3), ...of('c', 3)]);

        assert.equal(uneven.length, 12);
        uneven.forEach(({ source }, index) => assert.notEqual(source, uneven.at(index - 1).source));
        assert.throws(() => mixed([...of('a', 6), ...of('b', 2)]), /too many questions from a/);
    });

    it('leaves out what has two right answers without its set', () => {
        Object.entries(UNCLEAR_ALONE).forEach(([source, prompts]) => {
            const locale = source.slice(0, 2);
            const set = setsOf(locale).find((candidate) => candidate.source === source);

            prompts.forEach((prompt) => {
                assert.ok(set.questions.some((question) => question.prompt === prompt), prompt);
                assert.ok(!files[locale].medium.some(({ text }) => text === prompt), prompt);
            });
        });
    });

    it('leaves out the comparisons nobody can solve in the time on the screen', () => {
        assert.equal(UNSOLVABLE_IN_TIME.length, 10);
        LOCALES.forEach((locale) => {
            const left = setsOf(locale).filter(({ source }) => UNSOLVABLE_IN_TIME.includes(source));
            const shown = new Set([...files[locale].easy, ...files[locale].medium].map(({ id }) => id));

            assert.equal(left.length, 2);
            left.flatMap((set) => set.questions).forEach(({ prompt, options }) => assert.ok(!shown.has(questionId(prompt, options)), options.join(' | ')));
        });
    });

    it('prints every question once for the reader, the comparisons at the end', () => {
        LOCALES.forEach((locale) => {
            const printed = run(resolve('.'), `--review=${locale}`);
            const rows = printed.stdout.split('\n').filter((line) => /^\| \d/.test(line)).map((line) => line.split(' | '));
            const all = [...files[locale].easy, ...files[locale].medium];

            assert.equal(printed.status, 0, printed.stderr);
            assert.deepEqual(rows.map(([number]) => number), all.map((_, index) => `| ${index + 1}`));
            assert.deepEqual(rows.map(([, id]) => id).sort(), all.map(({ id }) => id).sort());
            rows.forEach(([, id, , answers], index) => {
                const { options, correct } = all.find((question) => question.id === id);

                assert.equal(answers.match(/\*\*(.+)\*\*/)[1].replaceAll('\\', ''), options[correct]);
                assert.equal(options.every((option) => /^\d+ [+−×÷] \d+$/.test(option)), index >= all.length - 60);
            });
        });
        assert.notEqual(run(resolve('.'), '--review=fr').status, 0);
    });

    it('fails on a changed file and names it, and writes it back', () => inCopy((root) => {
        const file = join(root, questions, 'ru.json');
        const before = readFileSync(file, 'utf8');

        assert.equal(run(root, '--check').status, 0);
        writeFileSync(file, before.replace('"correct":0', '"correct":1'));

        const drifted = run(root, '--check');

        assert.equal(drifted.status, 1);
        assert.match(drifted.stderr, /^differs: realtime\/live\/show\/questions\/ru\.json$/m);
        assert.equal(run(root).status, 0);
        assert.equal(readFileSync(file, 'utf8'), before);
    }));

    it('keeps a struck out question away and refuses an unknown one', () => inCopy((root) => {
        const { id } = files.uz.easy[3];
        const struck = join(root, questions, 'struck.json');

        writeFileSync(struck, JSON.stringify([id]));
        assert.equal(run(root, '--check').status, 1);
        assert.equal(run(root).status, 0);
        assert.equal(run(root).status, 0);

        const left = json(root, questions, 'uz.json').easy;

        assert.equal(left.length, AMOUNTS.uz[0] - 1);
        assert.ok(!left.some((question) => question.id === id));

        writeFileSync(struck, JSON.stringify([id, '000000000000']));

        const refused = run(root);

        assert.notEqual(refused.status, 0);
        assert.match(refused.stderr, /struck\.json names questions that do not exist: 000000000000/);
    }));

    it('shows a new text in the place of an old one, with a mark of its own', () => inCopy((root) => {
        const [{ id, text, options, correct }] = files.en.medium;
        const others = ['uz', 'ru', 'de', 'es'].map((locale) => readFileSync(join(root, questions, `${locale}.json`), 'utf8'));
        const list = join(root, questions, 'replaced.json');

        writeFileSync(list, JSON.stringify({ ...replaced, en: { [id]: 'x'.repeat(80) } }));
        assert.equal(run(root).status, 0);

        const { medium } = json(root, questions, 'en.json');

        assert.deepEqual(medium.find((question) => question.text === 'x'.repeat(80)), { id: questionId('x'.repeat(80), options), text: 'x'.repeat(80), options, correct });
        assert.ok(!medium.some((question) => question.id === id), text);
        assert.deepEqual(['uz', 'ru', 'de', 'es'].map((locale) => readFileSync(join(root, questions, `${locale}.json`), 'utf8')), others);
    }));

    it('refuses a new text that belongs to no question, is empty, is too long or makes two questions equal', () => inCopy((root) => {
        const [{ id }] = files.en.easy;
        const set = join(root, sets, 'en/en-odd-one-out-easy-01.json');
        const { questions: own, ...rest } = json(set);
        const twin = { ...own[0], prompt: 'An older text' };

        writeFileSync(set, JSON.stringify({ ...rest, questions: [...own, twin] }));

        [
            [{ en: { '000000000000': 'A text' } }, /replaced\.json, en: questions that do not exist: 000000000000/],
            [{ fr: { [id]: 'A text' } }, /replaced\.json, fr: no such language/],
            [{ en: { [id]: ' ' } }, new RegExp(`replaced\\.json, en: no text for ${id}`)],
            [{ en: { [id]: 'x'.repeat(81) } }, new RegExp(`replaced\\.json, en: the text for ${id} is longer than 80`)],
            [{ en: { [questionId(twin.prompt, twin.options)]: own[0].prompt } }, /replaced\.json, en: two equal questions/],
        ].forEach(([texts, reason]) => {
            writeFileSync(join(root, questions, 'replaced.json'), JSON.stringify(texts));

            const refused = run(root);

            assert.notEqual(refused.status, 0, reason.source);
            assert.match(refused.stderr, reason);
        });
        assert.equal(readFileSync(join(root, questions, 'en.json'), 'utf8'), readFileSync(resolve(questions, 'en.json'), 'utf8'));
    }));

    it('stops when too few questions are left for one programme', () => inCopy((root) => {
        writeFileSync(join(root, questions, 'struck.json'), JSON.stringify(files.de.easy.slice(0, 70).map(({ id }) => id)));

        const refused = run(root);

        assert.notEqual(refused.status, 0);
        assert.match(refused.stderr, /de easy: only \d\d questions besides bare sums/);
    }));
});
