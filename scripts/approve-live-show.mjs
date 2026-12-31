import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { LOCALES, buildQuestions, fileText, struckIn } from './build-live-show-questions.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '..');
const APPROVED = 'realtime/live/show/questions/approved.json';
const questionsOf = (locale) => `realtime/live/show/questions/${locale}.json`;
const wordsOf = (locale) => `realtime/live/stage/show/words/${locale}.json`;
const codeOf = (locale) => `realtime/live/stage/show/art/qr-${locale}.svg`;

export function digestOf(locale, base = root) {
    const hash = createHash('sha256');

    [questionsOf, wordsOf, codeOf].forEach((fileOf) => {
        hash.update(createHash('sha256').update(readFileSync(path.join(base, fileOf(locale)))).digest());
    });

    return hash.update(JSON.stringify(struckIn(locale, base))).digest('hex');
}

function assertLocale(locale) {
    if (!LOCALES.includes(locale)) throw new Error(`name one language: ${LOCALES.join(', ')}`);
}

export function changedSinceApproval(base = root) {
    return Object.entries(JSON.parse(readFileSync(path.join(base, APPROVED), 'utf8'))).filter(([locale, approval]) => {
        assertLocale(locale);

        return approval.digest !== digestOf(locale, base)
            || JSON.stringify(approval.struck) !== JSON.stringify(struckIn(locale, base));
    }).map(([locale]) => `${locale}: the bot tournament differs from what was approved. Read it again `
        + `(node scripts/build-live-show-questions.mjs --review=${locale} and ${wordsOf(locale)}), `
        + `then run: node scripts/approve-live-show.mjs ${locale}`);
}

function approve(locale) {
    assertLocale(locale);
    if (readFileSync(path.join(root, questionsOf(locale)), 'utf8') !== fileText(locale, buildQuestions()[locale])) {
        throw new Error(`${questionsOf(locale)} is out of date, run: node scripts/build-live-show-questions.mjs`);
    }

    const file = path.join(root, APPROVED);
    const approved = { ...JSON.parse(readFileSync(file, 'utf8')), [locale]: { digest: digestOf(locale), struck: struckIn(locale) } };
    const sorted = Object.fromEntries(LOCALES.filter((name) => name in approved).map((name) => [name, approved[name]]));

    writeFileSync(file, `${JSON.stringify(sorted, null, 2)}\n`);
    console.log(`${locale}: approved ${questionsOf(locale)} with its struck out questions, ${wordsOf(locale)} and ${codeOf(locale)}`);
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) approve(process.argv[2]);
