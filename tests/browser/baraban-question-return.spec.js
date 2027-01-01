import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';
import { expandPlayTopbar } from './support/play-topbar.mjs';
import { expandSettingsCard } from './support/settings-card.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(HERE, '../..');
const ORIGIN = 'https://baraban-harness.test';

const read = (relative) => readFileSync(path.join(ROOT, relative), 'utf8');

const renderBlade = (source) => expandSettingsCard(expandPlayTopbar(source))
    .replace(/\{!![\s\S]*?!!\}/g, '')
    .replace(/@json\(\\App\\Support\\LegalDocuments[^;]*;/g, "'2026-01-01';")
    .replace(/\{\{\s*__\('([^']+)'[^}]*\}\}/g, '$1')
    .replace(/\{\{[\s\S]*?\}\}/g, '')
    .replace(/^\s*@(foreach|endforeach|auth|endauth)\b.*$/gm, '')
    .replace(/<x-menu\.icon\s+name="[^"]*"([^>]*?)\s*\/>/g, '<svg viewBox="0 0 24 24"$1></svg>');

const pageBody = () => {
    const blade = read('resources/views/pages/games/baraban.blade.php');
    const body = blade.slice(blade.indexOf('<body>') + '<body>'.length, blade.indexOf('</body>'));

    return renderBlade(body.replace(/^\s*@include\(.*$/gm, ''));
};

const translations = (locale) => {
    const entries = {};
    const pattern = /'([a-z0-9_]+)'\s*=>\s*'((?:\\'|[^'])*)'/g;

    for (const [, key, value] of read(`lang/${locale}/baraban.php`).matchAll(pattern)) {
        entries[key] = value.replace(/\\'/g, "'");
    }

    return entries;
};

const I18N = translations('en');

const harnessHtml = () => `<!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>baraban harness</title>
<link rel="stylesheet" href="/resources/css/baraban.css">
<script>window.__BARABAN__ = ${JSON.stringify({
    locale: 'en',
    title: 'Harness set',
    questionsUrl: `${ORIGIN}/questions`,
    answerUrl: `${ORIGIN}/answer`,
    rostersIndexUrl: `${ORIGIN}/rosters`,
    rostersStoreUrl: `${ORIGIN}/rosters`,
    rosterUpdateUrlTemplate: `${ORIGIN}/rosters/__ROSTER__`,
    rosterDeleteUrlTemplate: `${ORIGIN}/rosters/__ROSTER__`,
    rosterDivideUrlTemplate: `${ORIGIN}/rosters/__ROSTER__/divide`,
    hubUrl: `${ORIGIN}/hub`,
    setUrl: `${ORIGIN}/set`,
    homeUrl: `${ORIGIN}/`,
    localeOptions: [],
    currentLocale: { code: 'en', label: 'English', flag: 'us', url: `${ORIGIN}/` },
    i18n: I18N,
})};</script>
<script type="module" src="/resources/js/baraban.js"></script>
</head><body>${pageBody()}</body></html>`;

const TYPES = { '.js': 'text/javascript', '.css': 'text/css' };

const serve = async (page, { prompt = 'Only prompt' } = {}) => {
    const server = { bundles: 0, answers: 0, loseNextAnswer: false, picture: 'cat', prompt, forgetTokens: () => tokens.clear() };
    const tokens = new Map();

    const bundle = () => {
        server.bundles += 1;
        const token = `token-${server.bundles}`;
        const options = ['1', '2', '3', '4'].map((text) => ({ id: `o${server.bundles}-${text}`, text }));

        tokens.set(token, options[0].id);

        return {
            success: true,
            answer_salt: `salt-${server.bundles}`,
            questions: [{ id: 'q1', type: 'single_choice', prompt: server.prompt, options, grade_token: token, revision: server.picture, imageUrl: `${ORIGIN}/picture/${server.picture}?v=${server.bundles}` }],
        };
    };

    const json = (route, body, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) });

    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/') {
            return route.fulfill({ status: 200, contentType: 'text/html', body: harnessHtml() });
        }

        if (pathname.endsWith('/guest-gate.css')) {
            return route.fulfill({
                status: 200,
                contentType: 'text/javascript',
                body: `const style = document.createElement('style');\nstyle.textContent = ${JSON.stringify(read('resources/css/guest-gate.css'))};\ndocument.head.append(style);\nexport default "";`,
            });
        }

        if (pathname.startsWith('/picture/')) {
            return route.fulfill({ status: 200, contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40"><rect width="40" height="40"/></svg>' });
        }

        if (pathname.startsWith('/resources/')) {
            const file = path.join(ROOT, pathname);

            return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'text/plain', body: readFileSync(file) });
        }

        if (pathname === '/questions') {
            return json(route, bundle());
        }

        if (pathname === '/answer') {
            const { grade_token: token, option_id: optionId } = route.request().postDataJSON();
            const correctId = tokens.get(token);

            server.answers += 1;

            if (!correctId) {
                return json(route, { success: false }, 409);
            }

            tokens.delete(token);

            if (server.loseNextAnswer) {
                server.loseNextAnswer = false;

                return route.abort();
            }

            return json(route, { success: true, correct: optionId === correctId, correct_option_ids: [correctId] });
        }

        if (pathname === '/rosters') {
            return json(route, { data: [{ uuid: 'class-1', name: 'Class', student_count: 2, students: [{ name: 'Ali' }, { name: 'Vali' }] }] });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.goto(`${ORIGIN}/`);
    await expect(page.locator('#spinButton')).toBeEnabled();
    await expect(page.locator('#sourceStudentsBtn')).toBeEnabled();

    return server;
};

const openQuestion = async (page) => {
    for (let spin = 0; spin < 8; spin += 1) {
        await page.locator('#spinButton').click();
        await expect(page.locator('#winnerModal')).toBeVisible({ timeout: 15000 });
        await page.locator('#openQuestionBtn').click();

        if (await page.locator('#questionModal').isVisible()) {
            return;
        }
    }

    throw new Error('the wheel never landed on a question');
};

const press = (page) => page.locator('#questionOptions .baraban-option').filter({ hasText: '1' }).click();

const expectGraded = async (page) => {
    await expect(page.locator('#continueQuestionBtn')).toBeVisible();
    await expect(page.getByText(I18N.answer_check_failed)).toHaveCount(0);
};

test('grades a question that returns after the wheel source was switched', async ({ page }) => {
    test.setTimeout(90000);
    await serve(page);

    await openQuestion(page);
    await press(page);
    await expectGraded(page);
    await page.locator('#continueQuestionBtn').click();
    await expect(page.locator('#questionModal')).toBeHidden();

    await page.locator('#sourceStudentsBtn').click();
    await expect(page.locator('#sourceStudentsBtn')).toHaveAttribute('aria-selected', 'true');
    await page.locator('#sourceQuestionsBtn').click();
    await expect(page.locator('#sourceQuestionsBtn')).toHaveAttribute('aria-selected', 'true');

    await openQuestion(page);
    await press(page);
    await expectGraded(page);
});

test('grades the second press after the response to the first one was lost', async ({ page }) => {
    test.setTimeout(90000);
    const server = await serve(page);
    server.loseNextAnswer = true;

    await openQuestion(page);
    await press(page);
    await expect(page.getByText(I18N.answer_check_failed)).toBeVisible();
    await expect(page.locator('#continueQuestionBtn')).toBeHidden();
    await expect(page.getByText(I18N.answer_check_failed)).toHaveCount(0, { timeout: 20000 });

    await press(page);
    await expectGraded(page);
    expect(server.bundles).toBe(2);
    expect(server.answers).toBe(3);
});

test('retries the choice when only the picture address has rotated', async ({ page }) => {
    test.setTimeout(90000);
    const server = await serve(page);

    await openQuestion(page);
    server.forgetTokens();
    await press(page);

    await expectGraded(page);
    await expect(page.locator('#questionImage')).toHaveAttribute('src', /\/picture\/cat\?v=2$/);
    expect(server.answers).toBe(2);
});

test('draws no box for the words of a picture question until words arrive', async ({ page }) => {
    test.setTimeout(90000);
    const server = await serve(page, { prompt: '' });
    const words = page.locator('#questionPrompt');
    const dialog = page.locator('#questionModal [role="dialog"]');

    await openQuestion(page);
    await expect(page.locator('#questionImage')).toBeVisible();
    await expect(words).toBeHidden();
    await expect(dialog).toHaveAccessibleName(I18N.question_number.replace(':number', '1'));
    await expect(page.locator('#questionImage')).toHaveAccessibleName(I18N.question_modal_title);

    server.forgetTokens();
    server.picture = 'dog';
    server.prompt = 'Which animal is it?';
    await press(page);

    await expect(words).toBeVisible();
    await expect(words).toHaveText('Which animal is it?');
    await expect(page.locator('#questionImage')).toHaveAccessibleName('Which animal is it?');
});

const SCREENS = [[320, 568], [390, 844], [667, 375], [844, 390], [1366, 768]];
const LOCALES = ['en', 'uz', 'ru', 'de', 'es'];
const NOTICES = LOCALES.flatMap((locale) => {
    const { question_updated: updated, answer_check_failed: failed, question_error: error } = translations(locale);

    return [updated, failed, error];
});

const COUNTERS = LOCALES.map((locale) => translations(locale).question_progress_count.replace(':used', '100').replace(':total', '100'));

const firstAnswer = (page) => page.locator('#questionOptions .baraban-option').first();

const noticeFaults = (page) => page.evaluate(({ notices, counters }) => {
    const notice = document.querySelector('.baraban-toast:last-child');
    const body = document.querySelector('.baraban-question-modal__body');
    const header = document.querySelector('.baraban-question-modal__header').getBoundingClientRect();
    const strip = window.innerWidth < 740;
    const close = document.querySelector('#closeQuestionModalBtn').getBoundingClientRect();
    const title = document.querySelector('#questionStudentName');
    const counter = document.querySelector('#questionProgress');
    const words = [title.textContent, counter.textContent];
    const obstacles = [...document.querySelectorAll('#questionOptions .baraban-option, #closeQuestionModalBtn')];
    const { scrollTop } = body;
    const { textContent } = notice;
    const faults = [];
    const under = (selector, box) => {
        const rect = document.querySelector(selector).getBoundingClientRect();
        const apart = rect.right <= box.left || rect.left >= box.right || rect.bottom <= box.top || rect.top >= box.bottom;
        const whole = rect.left >= box.left && rect.right <= box.right && rect.top >= box.top && rect.bottom <= box.bottom;

        return { apart, whole };
    };

    title.textContent = 'A question for Abdurahmon Abdurahmonov, a pupil with a long name';

    notice.style.pointerEvents = 'auto';

    for (const dark of [false, true]) {
        document.documentElement.classList.toggle('dark', dark);

        for (const text of notices) {
            notice.textContent = text;
            counter.textContent = counters[notices.indexOf(text) % counters.length];

            for (const top of [0, body.scrollHeight]) {
                body.scrollTop = top;
                const box = notice.getBoundingClientRect();
                const name = `${dark ? 'dark' : 'light'}, scrolled to ${Math.round(body.scrollTop)}: ${text}`;

                if (box.top < 0 || box.left < 0 || box.right > window.innerWidth || box.bottom > header.bottom) {
                    faults.push(`outside the header by ${box.bottom - header.bottom}px, ${name}`);
                }

                const pill = under('.baraban-question-modal__progress', box);

                if (strip && ! (pill.whole && under('#questionModal .baraban-modal__heading', box).whole)) {
                    faults.push(`the title or the counter looks out, ${name}`);
                }

                if (! strip && ! pill.whole && ! pill.apart) {
                    faults.push(`cuts through the counter, ${name}`);
                }

                if (strip && (box.height < close.height || Math.abs(box.top - header.top - (header.bottom - 1 - box.bottom)) > 1)) {
                    faults.push(`uneven in the header, ${name}`);
                }

                if (obstacles.some((node) => {
                    const rect = node.getBoundingClientRect();
                    const visibleTop = body.contains(node) ? Math.max(rect.top, header.bottom) : rect.top;

                    return rect.left < box.right && rect.right > box.left && visibleTop < box.bottom && rect.bottom > box.top;
                })) {
                    faults.push(`over a button, ${name}`);
                }

                if (! notice.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2))) {
                    faults.push(`covered, ${name}`);
                }
            }
        }
    }

    document.documentElement.classList.remove('dark');
    notice.style.pointerEvents = '';
    notice.textContent = textContent;
    [title.textContent, counter.textContent] = words;
    body.scrollTop = scrollTop;

    return faults;
}, { notices: NOTICES, counters: COUNTERS });

for (const [width, height] of SCREENS) {
    test(`shows the changed picture under a notice clear of the answers at ${width}x${height}`, async ({ page }) => {
        test.setTimeout(90000);
        await page.setViewportSize({ width, height });
        const server = await serve(page);

        await openQuestion(page);
        server.forgetTokens();
        server.picture = 'dog';
        await press(page);

        await expect(page.getByText(I18N.question_updated)).toBeVisible();
        expect(await noticeFaults(page)).toEqual([]);
        await expect(page.locator('#questionImage')).toHaveAttribute('src', /\/picture\/dog\?v=2$/);
        await expect(page.locator('#continueQuestionBtn')).toBeHidden();
        await expect(firstAnswer(page)).toBeEnabled();
        await expect(firstAnswer(page)).toBeFocused();
        expect(server.answers).toBe(1);

        await press(page);
        await expectGraded(page);
        expect(server.answers).toBe(2);
    });
}

const refuseByKeyboard = async (page, server) => {
    await page.waitForFunction(() => document.querySelector('#questionModal').contains(document.activeElement));
    server.forgetTokens();
    server.picture = 'dog';
    await page.locator('#questionOptions .baraban-option').nth(2).focus();
    await page.keyboard.down('Enter');
    await page.waitForFunction(() => document.activeElement === document.querySelector('#questionOptions .baraban-option'));
};

test('sends nothing while Enter is held after the question was updated', async ({ page }) => {
    test.setTimeout(90000);
    const server = await serve(page);

    await openQuestion(page);
    await refuseByKeyboard(page, server);

    for (let repeat = 0; repeat < 16; repeat += 1) {
        await page.waitForTimeout(50);
        await page.keyboard.down('Enter');
    }

    await page.keyboard.up('Enter');
    expect(server.answers).toBe(1);
    await expect(firstAnswer(page)).toBeFocused();

    await page.keyboard.press('Enter');
    await expectGraded(page);
    expect(server.answers).toBe(2);
});

test('sends nothing on a second Enter right after the question was updated', async ({ page }) => {
    test.setTimeout(90000);
    const server = await serve(page);

    await openQuestion(page);
    await refuseByKeyboard(page, server);
    await page.keyboard.up('Enter');
    await page.keyboard.press('Enter');
    await page.waitForTimeout(600);

    expect(server.answers).toBe(1);
    await expect(firstAnswer(page)).toBeFocused();

    await page.keyboard.press('Enter');
    await expectGraded(page);
    expect(server.answers).toBe(2);
});

test('leaves the focus alone after a refusal when it was not in the question window', async ({ page }) => {
    test.setTimeout(90000);
    const server = await serve(page);

    await openQuestion(page);
    server.forgetTokens();
    server.picture = 'dog';
    await firstAnswer(page).evaluate((answer) => {
        document.activeElement.blur();
        answer.click();
    });

    await expect(page.getByText(I18N.question_updated)).toBeVisible();
    await expect(firstAnswer(page)).toBeEnabled();
    expect(await page.evaluate(() => document.activeElement === document.body)).toBe(true);
});
