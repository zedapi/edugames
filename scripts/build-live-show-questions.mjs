import { createHash } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

export const LOCALES = ['uz', 'en', 'ru', 'de', 'es'];
export const LEVELS = ['easy', 'medium'];
export const LIMITS = { text: 80, option: 24, options: [3, 4], least: 90 };
export const UNCLEAR_ALONE = {
    'en-grammar-past-simple-a2': ['She ___ not come to the party.', 'We ___ very tired after the trip.', '___ you enjoy the concert?'],
    'ru-grammar-past-tense-a2': ['В воскресенье бабушка ___ вкусный пирог.', 'Утром кошка ___ всё молоко.'],
};
export const UNSOLVABLE_IN_TIME = LOCALES.flatMap((locale) => ['04', '05'].map((number) => `math-${locale}-odd-one-out-${number}`));

const GAMES = ['odd_one_out', 'tug_of_war'];
const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '..');
const digest = (value) => createHash('sha256').update(value).digest('hex');
const isCalculation = (value) => /^\d+ [+−×÷] \d+$/.test(value);
const isBareSum = (text) => /^\D*\d+ [+−×·÷:] \d+\?$/.test(text);
const length = (value) => [...value].length;

export const questionId = (text, options) => digest(JSON.stringify([text, [...options].sort()])).slice(0, 12);

function fits(set, question) {
    const { prompt, options } = question;

    return !question.image
        && options.every((option) => typeof option === 'string' && length(option) <= LIMITS.option)
        && LIMITS.options.includes(options.length)
        && length(prompt) <= LIMITS.text
        && (set.game_key !== 'tug_of_war' || /\p{L}{2}/u.test(prompt))
        && !UNCLEAR_ALONE[set.source]?.includes(prompt);
}

function readSets(locale, base) {
    const directory = path.join(base, 'database/official-sets', locale);

    return readdirSync(directory)
        .filter((name) => name.endsWith('.json'))
        .sort()
        .map((name) => JSON.parse(readFileSync(path.join(directory, name), 'utf8')))
        .filter((set) => GAMES.includes(set.game_key) && LEVELS.includes(set.level) && !UNSOLVABLE_IN_TIME.includes(set.source) && !set.source.startsWith('lesson-'));
}

function official(locale, base) {
    const seen = new Set();

    return readSets(locale, base).flatMap((set) => set.questions.filter((question) => fits(set, question)).map((question) => ({
        id: questionId(question.prompt, question.options),
        text: question.prompt,
        options: question.options,
        correct: question.correct_option,
        source: set.source,
        level: set.level,
        game: set.game_key,
        title: set.title,
    }))).filter((question) => !seen.has(question.id) && seen.add(question.id));
}

const readList = (name, base) => JSON.parse(readFileSync(path.join(base, 'realtime/live/show/questions', name), 'utf8'));
const readReplaced = (base) => readList('replaced.json', base);
const readStruck = (base) => readList('struck.json', base);

function collect(locale, base) {
    const replaced = readReplaced(base)[locale] ?? {};

    return official(locale, base).map((question) => {
        const text = replaced[question.id] ?? question.text;

        return { ...question, id: questionId(text, question.options), text };
    });
}

function assertReplaced(base) {
    Object.entries(readReplaced(base)).forEach(([locale, texts]) => {
        const refuse = (reason) => {
            throw new Error(`replaced.json, ${locale}: ${reason}`);
        };

        if (!LOCALES.includes(locale)) refuse('no such language');

        const known = new Set(official(locale, base).map(({ id }) => id));
        const unknown = Object.keys(texts).filter((id) => !known.has(id));

        if (unknown.length) refuse(`questions that do not exist: ${unknown.join(', ')}`);

        Object.entries(texts).forEach(([id, text]) => {
            if (typeof text !== 'string' || text.trim() === '') refuse(`no text for ${id}`);
            if (length(text) > LIMITS.text) refuse(`the text for ${id} is longer than ${LIMITS.text}`);
        });

        const seen = new Set();

        collect(locale, base).forEach(({ id, text }) => {
            if (seen.has(id)) refuse(`two equal questions "${text}" (${id})`);
            seen.add(id);
        });
    });
}

export function mixed(questions) {
    const list = [...Map.groupBy(questions, (question) => question.source)].flatMap(([source, own]) => {
        const shift = parseInt(digest(source).slice(0, 8), 16) / 2 ** 32;

        return own.sort((a, b) => (a.id < b.id ? -1 : 1)).map((question, index) => ({ question, place: (index + shift) / own.length }));
    }).sort((a, b) => a.place - b.place).map(({ question }) => question);
    const besideOwn = (question, index) => question.source === list.at(index - 1).source;

    for (let from = list.findIndex(besideOwn); from !== -1; from = list.findIndex(besideOwn)) {
        const [question] = list.splice(from, 1);
        const free = (_, index) => !besideOwn(question, index) && list[index].source !== question.source;
        const later = list.findIndex((_, index) => index >= from && free(_, index));
        const to = later === -1 ? list.findIndex(free) : later;

        if (to === -1) throw new Error(`too many questions from ${question.source}`);
        list.splice(to, 0, question);
    }

    return list;
}

function assertSound(locale, level, questions) {
    const refuse = (reason) => {
        throw new Error(`${locale} ${level}: ${reason}`);
    };

    const lasting = questions.filter(({ text }) => !isBareSum(text)).length;

    if (lasting < LIMITS.least) refuse(`only ${lasting} questions besides bare sums, a programme can need ${LIMITS.least}`);

    questions.forEach(({ text, options, correct, source }, index) => {
        if (new Set(options).size !== options.length) refuse(`the same answer twice in "${text}"`);
        if (!Number.isInteger(correct) || !(correct in options)) refuse(`no right answer in "${text}"`);
        if (source === questions[(index + 1) % questions.length].source) refuse(`two neighbours from ${source}`);
    });
}

export function struckIn(locale, base = root) {
    const struck = readStruck(base);

    return collect(locale, base).map(({ id }) => id).filter((id) => struck.includes(id)).sort();
}

export function buildQuestions(base = root) {
    assertReplaced(base);

    const struck = readStruck(base);
    const all = LOCALES.map((locale) => [locale, collect(locale, base)]);
    const known = new Set(all.flatMap(([, questions]) => questions.map(({ id }) => id)));
    const unknown = struck.filter((id) => !known.has(id));

    if (unknown.length) throw new Error(`struck.json names questions that do not exist: ${unknown.join(', ')}`);

    return Object.fromEntries(all.map(([locale, questions]) => [locale, Object.fromEntries(LEVELS.map((level) => {
        const kept = mixed(questions.filter((question) => question.level === level && !struck.includes(question.id)));

        assertSound(locale, level, kept);

        return [level, kept];
    }))]));
}

export function fileText(locale, levels) {
    const lines = (questions) => questions.map(({ id, text, options, correct }) => `    ${JSON.stringify({ id, text, options, correct })}`).join(',\n');

    return `{\n  "locale": "${locale}",\n${LEVELS.map((level) => `  "${level}": [\n${lines(levels[level])}\n  ]`).join(',\n')}\n}\n`;
}

const REVIEW_KINDS = [
    ["So'z va bilim savollari", ({ options }) => !options.every(isCalculation)],
    ["To'rtta ifodani solishtirish", ({ options }) => options.every(isCalculation)],
];
const REVIEW_HEAD = [
    "Bu savollarga YouTube efirida robotlar javob beradi, tomoshabin esa ekrandan o'qib turadi.",
    "Qalin yozilgan javob to'g'rimi, boshqasi ham to'g'ri bo'lib qolmaydimi — qarab chiqing.",
    "Savol bir o'qishda tushunarlimi?",
    "Imlo va so'zlar joyidami?",
    "Yoqmagan savolning qatoriga «OLIB TASHLANSIN» deb yozing, sababini ham qo'shing.",
];

export function reviewText(locale, levels) {
    const plain = (value) => value.replace(/[\\|*_]/g, '\\$&');
    const place = ({ game, level, source, id }) => [game, LEVELS.indexOf(level), source, id].join(' ');
    const all = LEVELS.flatMap((level) => levels[level]).sort((a, b) => (place(a) < place(b) ? -1 : 1));
    let number = 0;
    const tables = REVIEW_KINDS.map(([title, belongs]) => {
        const rows = all.filter(belongs).map(({ id, text, options, correct, level, source, title: set }) => {
            const answers = options.map((option, index) => (index === correct ? `**${plain(option)}**` : plain(option))).join(' · ');

            number += 1;

            return `| ${number} | ${id} | ${plain(text)} | ${answers} | ${level === 'easy' ? 'oson' : "o'rta"} | ${plain(set)} (${source}) |`;
        });

        return `## ${title}: ${rows.length} ta\n\n| № | Belgi | Savol | Javoblar | Qiyinligi | To'plam |\n|---|---|---|---|---|---|\n${rows.join('\n')}\n`;
    });

    return `# Botlar turniri savollari (${locale}): ${number} ta\n\n${REVIEW_HEAD.map((line, index) => `${index + 1}. ${line}`).join('\n')}\n\n${tables.join('\n')}`;
}

function main() {
    const review = process.argv.find((arg) => arg.startsWith('--review='))?.slice('--review='.length);

    if (review !== undefined) {
        if (!LOCALES.includes(review)) throw new Error(`--review needs one of ${LOCALES.join(', ')}`);
        process.stdout.write(reviewText(review, buildQuestions()[review]));

        return;
    }

    const directory = path.join(root, 'realtime/live/show/questions');
    const check = process.argv.includes('--check');
    let differing = 0;

    mkdirSync(directory, { recursive: true });
    Object.entries(buildQuestions()).forEach(([locale, levels]) => {
        const file = path.join(directory, `${locale}.json`);
        const text = fileText(locale, levels);
        const same = existsSync(file) && readFileSync(file, 'utf8') === text;

        if (!check) writeFileSync(file, text);
        if (check && !same) {
            differing += 1;
            console.error(`differs: realtime/live/show/questions/${locale}.json`);
        }
        console.log(`${locale}: ${LEVELS.map((level) => `${levels[level].length} ${level}`).join(', ')}`);
    });
    process.exitCode = differing ? 1 : 0;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) main();
