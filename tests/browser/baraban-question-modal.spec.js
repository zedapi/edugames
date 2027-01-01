import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';
import { expandPlayTopbar } from './support/play-topbar.mjs';
import { expandSettingsCard } from './support/settings-card.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(HERE, '../..');
const ORIGIN = 'https://baraban-harness.test';
const QUESTION_COUNT = 10;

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
    const consent = read('resources/views/partials/cookie-consent.blade.php');

    return renderBlade(body
        .replace("@include('partials.cookie-consent')", () => consent)
        .replace(/^\s*@include\(.*$/gm, ''));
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
const questionLabel = (number) => I18N.question_number.replace(':number', String(number));
const prompts = Array.from({ length: QUESTION_COUNT }, (_, index) => `Prompt ${index + 1}`);

const questionsPayload = {
    success: true,
    answer_salt: 'harness-salt',
    questions: prompts.map((prompt, index) => ({
        id: `q${index + 1}`,
        type: 'single_choice',
        prompt,
        options: ['1', '2', '3', '4'].map((text) => ({ id: `q${index + 1}-${text}`, text })),
        grade_token: `token-${index + 1}`,
    })),
};

const openQuestionsPayload = {
    success: true,
    answer_salt: 'harness-salt',
    questions: prompts.map((prompt, index) => ({
        id: `open${index + 1}`,
        type: 'open',
        prompt,
        answer_hashes: ['0000000000000000000000000000000000000000000000000000000000000000'],
    })),
};

const refusedImageQuestionsPayload = {
    success: true,
    answer_salt: 'harness-salt',
    questions: prompts.map((prompt, index) => ({
        id: `q${index + 1}`,
        type: 'single_choice',
        prompt,
        options: ['1', '2', '3', '4'].map((text) => ({ id: `q${index + 1}-${text}`, text })),
        grade_token: `token-${index + 1}`,
        imageUrl: '',
        imageUnavailable: true,
    })),
};

const pictureOnlyQuestionsPayload = {
    success: true,
    answer_salt: 'harness-salt',
    questions: prompts.map((prompt, index) => ({
        id: `q${index + 1}`,
        type: 'single_choice',
        format: 'image',
        prompt: '',
        question: '',
        options: ['1', '2', '3', '4'].map((text) => ({ id: `q${index + 1}-${text}`, text })),
        grade_token: `token-${index + 1}`,
        imageUrl: `${ORIGIN}/card-${index + 1}.svg`,
    })),
};

let servedQuestions = questionsPayload;

const harnessHtml = () => `<!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, interactive-widget=resizes-content">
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

const seededRandom = () => {
    let seed = 20261011;

    Math.random = () => {
        seed = (seed + 0x6d2b79f5) | 0;
        let value = Math.imul(seed ^ (seed >>> 15), 1 | seed);
        value = (value + Math.imul(value ^ (value >>> 7), 61 | value)) ^ value;

        return ((value ^ (value >>> 14)) >>> 0) / 4294967296;
    };
};

test.use({
    viewport: { width: 360, height: 800 },
    deviceScaleFactor: 3,
    isMobile: true,
    hasTouch: true,
});

test.beforeEach(async ({ page }) => {
    servedQuestions = questionsPayload;
    await page.addInitScript(seededRandom);
    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/') {
            return route.fulfill({ status: 200, contentType: 'text/html', body: harnessHtml() });
        }

        if (pathname.startsWith('/resources/')) {
            const file = path.join(ROOT, pathname);

            // The entry imports the stylesheet the way a bundler resolves it, so the raw
            // module has to answer as JavaScript. Serving the real file rather than an
            // empty string keeps a broken or missing stylesheet visible here instead of
            // leaving every case in this spec green over it.
            if (pathname.endsWith('/guest-gate.css')) {
                const css = readFileSync(path.join(ROOT, 'resources/css/guest-gate.css'), 'utf8');

                return route.fulfill({
                    status: 200,
                    contentType: 'text/javascript',
                    body: `const style = document.createElement('style');\nstyle.textContent = ${JSON.stringify(css)};\ndocument.head.append(style);\nexport default "";`,
                });
            }

            return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'text/plain', body: readFileSync(file) });
        }

        if (pathname === '/questions') {
            return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(servedQuestions) });
        }

        if (pathname === '/answer') {
            return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, correct: false, correct_option_ids: [] }) });
        }

        if (pathname === '/rosters') {
            return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
        }

        return route.fulfill({ status: 404, body: '' });
    });
});

const openGame = async (page) => {
    await page.goto(`${ORIGIN}/`);
    await expect(page.locator('#spinButton')).toBeEnabled();
};

const openNextQuestion = async (page, press = (locator) => locator.tap()) => {
    for (let spin = 0; spin < 8; spin += 1) {
        await press(page.locator('#spinButton'));
        await expect(page.locator('#winnerModal')).toBeVisible({ timeout: 15000 });

        const wedge = (await page.locator('#winnerModalName').textContent()).trim();
        await press(page.locator('#openQuestionBtn'));

        if (await page.locator('#questionModal').isVisible()) {
            return wedge;
        }
    }

    throw new Error('the wheel never landed on a question');
};

const answerAndContinue = async (page) => {
    await page.locator('#questionOptions .baraban-option').first().tap();
    await expect(page.locator('#continueQuestionBtn')).toBeVisible();
    await page.locator('#continueQuestionBtn').tap({ timeout: 5000 });
    await expect(page.locator('#questionModal')).toBeHidden();
};

test('numbers a question the same on its wedge, the header and the label across rounds', async ({ page }) => {
    test.setTimeout(90000);
    await openGame(page);
    await page.locator('[data-cookie-consent="accept"]').tap();

    for (let round = 1; round <= 3; round += 1) {
        const wedge = await openNextQuestion(page);
        const prompt = (await page.locator('#questionPrompt').textContent()).trim();
        const expected = questionLabel(prompts.indexOf(prompt) + 1);
        const label = page.locator('#questionNumberLabel');

        await expect(page.locator('#questionStudentName'), `round ${round} header`).toHaveText(expected);

        if (prompts.some((_, index) => wedge === questionLabel(index + 1))) {
            expect(wedge, `round ${round} wedge`).toBe(expected);
            await expect(label, `round ${round} label in question mode`).toBeHidden();
        } else {
            await expect(label, `round ${round} effect chip`).toHaveText(wedge);
            await expect(page.locator('#questionEffectIcon')).toBeVisible();
        }

        await expect(page.locator('#questionProgress'), `round ${round} pill`).toHaveText(
            I18N.question_progress_count.replace(':used', String(round)).replace(':total', String(QUESTION_COUNT)),
        );
        await expect(page.locator('.baraban-question-modal__progress')).toHaveAttribute('title', 'baraban.question_progress');
        await expect(page.locator('#questionModalQuestionIcon')).toBeVisible();
        await expect(page.locator('#questionModalStudentIcon')).toBeHidden();
        await expect(page.locator('#winnerModalStudentIcon')).toHaveAttribute('hidden', '');
        await expect(page.locator('#winnerCardStudentIcon')).toHaveAttribute('hidden', '');

        await answerAndContinue(page);
    }
});

test('keeps the cookie notice off the question modal so Continue takes a tap on a first visit', async ({ page }) => {
    test.setTimeout(60000);
    await openGame(page);

    const banner = page.locator('#cookieConsentBanner');
    await expect(banner).toBeVisible();

    await openNextQuestion(page);
    await expect.soft(banner).toBeHidden();

    await answerAndContinue(page);
    await expect(banner).toBeVisible();
});

test('opens the roster sheet on a touch screen without the keyboard and keeps Save above it once the students field is tapped', async ({ page }) => {
    test.setTimeout(60000);
    await openGame(page);

    const banner = page.locator('#cookieConsentBanner');
    await expect(banner).toBeVisible();

    await page.locator('#rosterManageBtn').tap();
    await expect(page.locator('#rosterModal')).toBeVisible();
    await expect(page.locator('#rosterModal .baraban-modal__dialog')).toBeFocused();
    await expect(page.locator('#rosterNameInput')).not.toBeFocused();
    await expect(page.locator('#rosterLibraryPanel')).toBeHidden();
    await expect(banner).toBeHidden();

    const fontSizes = await page.locator('#rosterNameInput, #rosterStudentsInput').evaluateAll(
        (fields) => fields.map((field) => parseFloat(getComputedStyle(field).fontSize)),
    );
    expect(Math.min(...fontSizes), 'roster fields do not zoom on iOS').toBeGreaterThanOrEqual(16);

    const students = page.locator('#rosterStudentsInput');
    await students.tap();
    await expect(students).toBeFocused();
    await page.setViewportSize({ width: 360, height: 420 });
    await page.keyboard.type('Ali\nVali');

    const field = await students.boundingBox();
    const save = await page.locator('#saveRosterBtn').boundingBox();

    expect(field.y, 'students field below the top edge').toBeGreaterThanOrEqual(0);
    expect(field.y + field.height, 'students field above Save').toBeLessThanOrEqual(save.y);
    expect(save.y + save.height, 'Save above the keyboard').toBeLessThanOrEqual(420);
    expect(420 - (save.y + save.height), 'no blank band under Save').toBeLessThanOrEqual(12);

    await page.setViewportSize({ width: 360, height: 800 });
    await page.locator('#closeRosterModalBtn').tap();
    await expect(page.locator('#rosterModal')).toBeHidden();
    await expect(banner).toBeVisible();
    await expect(page.locator('#rosterManageBtn')).toBeFocused();
});

const emulateOverlayKeyboard = () => {
    const viewport = new EventTarget();
    Object.assign(viewport, { offsetLeft: 0, offsetTop: 0, pageLeft: 0, pageTop: 0, scale: 1, width: window.innerWidth, height: window.innerHeight });
    Object.defineProperty(window, 'visualViewport', { configurable: true, get: () => viewport });

    window.__setVisualViewport = (height, offsetTop) => {
        Object.assign(viewport, { height, offsetTop, pageTop: offsetTop });
        viewport.dispatchEvent(new Event('resize'));
        viewport.dispatchEvent(new Event('scroll'));
    };
};

test('fits the roster sheet to a visual viewport the keyboard overlays without resizing the layout, as iOS Safari does', async ({ page }) => {
    test.setTimeout(60000);
    await page.addInitScript(emulateOverlayKeyboard);
    await openGame(page);
    await page.locator('[data-cookie-consent="accept"]').tap();

    await page.locator('#rosterManageBtn').tap();
    await expect(page.locator('#rosterModal')).toBeVisible();

    const students = page.locator('#rosterStudentsInput');
    await students.tap();
    await page.keyboard.type('Ali\nVali\nGuli\nSardor\nMalika\nJasur\nNodira\nBobur\nZarina');

    const sheet = page.locator('#rosterModal .baraban-modal__dialog');
    const app = page.locator('#barabanApp');

    for (const offsetTop of [0, 140]) {
        await page.evaluate((top) => window.__setVisualViewport(380, top), offsetTop);
        await expect(app).toHaveCSS('--baraban-vvh', '380px');
        await expect(app).toHaveCSS('--baraban-vv-top', `${offsetTop}px`);

        const box = await sheet.boundingBox();
        const field = await students.boundingBox();
        const save = await page.locator('#saveRosterBtn').boundingBox();
        const bottom = offsetTop + 380;

        expect(Math.round(box.y), `sheet starts at the visual viewport top (${offsetTop})`).toBe(offsetTop);
        expect(Math.round(box.y + box.height), 'sheet ends at the visual viewport bottom').toBe(bottom);
        expect(save.y + save.height, 'Save above the keyboard').toBeLessThanOrEqual(bottom);
        expect(field.y + Math.min(field.height, 24), 'students field shows inside the visual viewport').toBeGreaterThan(offsetTop);
        expect(field.y, 'students field starts above Save').toBeLessThan(save.y);
    }

    await page.evaluate(() => window.__setVisualViewport(800, 0));
    await expect(app).not.toHaveCSS('--baraban-vvh', '380px');
    expect(Math.round((await sheet.boundingBox()).height), 'sheet returns to the full height').toBe(800);

    await page.evaluate(() => window.__setVisualViewport(380, 0));
    await expect(app).toHaveCSS('--baraban-vvh', '380px');
    await page.locator('#closeRosterModalBtn').tap();
    await expect(page.locator('#rosterModal')).toBeHidden();
    expect(await app.evaluate((node) => node.style.getPropertyValue('--baraban-vvh'))).toBe('');
});

test('opens a text-answer question on a touch screen without the keyboard, and keeps the prompt and Check in view once the field is tapped', async ({ page }) => {
    test.setTimeout(60000);
    servedQuestions = openQuestionsPayload;
    await openGame(page);
    await page.locator('[data-cookie-consent="accept"]').tap();
    await openNextQuestion(page);

    const input = page.locator('#questionAnswerInput');
    await expect(input).toBeVisible();
    await expect(page.locator('#questionModal .baraban-modal__dialog')).toBeFocused();
    await expect(input).not.toBeFocused();

    await input.tap();
    await expect(input).toBeFocused();
    await page.setViewportSize({ width: 360, height: 420 });
    await page.keyboard.type('javob');

    const header = await page.locator('.baraban-question-modal__header').boundingBox();
    const prompt = await page.locator('#questionPrompt').boundingBox();
    const field = await input.boundingBox();
    const submit = await page.locator('#submitQuestionAnswerBtn').boundingBox();

    expect(prompt.y, 'prompt below the header').toBeGreaterThanOrEqual(header.y + header.height - 1);
    expect(prompt.y + prompt.height, 'prompt above the field').toBeLessThanOrEqual(field.y);
    expect(submit.y, 'Check inside the visible area').toBeGreaterThanOrEqual(0);
    expect(submit.y + submit.height, 'Check above the keyboard').toBeLessThanOrEqual(420);

    await page.locator('#submitQuestionAnswerBtn').tap();
    await expect(page.locator('#questionFeedback')).toBeVisible();
});

test.describe('with a mouse', () => {
    test.use({ viewport: { width: 1280, height: 800 }, deviceScaleFactor: 1, isMobile: false, hasTouch: false });

    test('still focuses the answer field of a text-answer question', async ({ page }) => {
        test.setTimeout(60000);
        servedQuestions = openQuestionsPayload;
        await openGame(page);
        await page.locator('[data-cookie-consent="accept"]').click();
        await openNextQuestion(page, (locator) => locator.click());

        await expect(page.locator('#questionAnswerInput')).toBeFocused();
    });

    test('returns to the answer field when a text answer could not be checked, and a held Enter sends it once', async ({ page }) => {
        test.setTimeout(60000);
        servedQuestions = openQuestionsPayload;
        await openGame(page);
        await page.locator('[data-cookie-consent="accept"]').click();
        await openNextQuestion(page, (locator) => locator.click());

        await page.evaluate(() => {
            window.crypto.subtle.digest = () => {
                window.TextEncoder = undefined;

                return new Promise((resolve, reject) => setTimeout(reject, 100));
            };
        });

        const input = page.locator('#questionAnswerInput');
        await input.pressSequentially('javob');

        for (let repeat = 0; repeat < 16; repeat += 1) {
            await page.keyboard.down('Enter');
            await page.waitForTimeout(50);
        }

        await page.keyboard.up('Enter');
        await expect(page.getByText(I18N.question_error)).toHaveCount(1);
        await expect(input).toBeFocused();
        await expect(input).toHaveValue('javob');
    });
});

test('says the picture is unavailable instead of reading as a question with no content', async ({ page }) => {
    test.setTimeout(90000);
    servedQuestions = refusedImageQuestionsPayload;
    await openGame(page);
    await page.locator('[data-cookie-consent="accept"]').tap();
    await openNextQuestion(page);

    const note = page.locator('#questionImageUnavailable');

    await expect(note).toBeVisible();
    await expect(note).toHaveAttribute('role', 'status');
    expect((await note.textContent()).trim()).not.toBe('');
    await expect(page.locator('#questionImage')).toBeHidden();
    expect((await page.locator('#questionPrompt').textContent()).trim()).not.toBe('');
    await expect(page.locator('#questionOptions .baraban-option').first()).toBeVisible();
});

test('keeps the unavailable note out of a question whose picture is served', async ({ page }) => {
    test.setTimeout(90000);
    await openGame(page);
    await page.locator('[data-cookie-consent="accept"]').tap();
    await openNextQuestion(page);

    await expect(page.locator('#questionImageUnavailable')).toBeHidden();
});

/**
 * A grouping set of picture cards carries no caption, so the projected prompt is an image with an
 * empty text. Every such question was refused at the client's entry gate, which left the wheel with
 * no questions at all on the 22 published picture sets.
 */
test('opens a picture card that carries no caption', async ({ page }) => {
    test.setTimeout(90000);
    servedQuestions = pictureOnlyQuestionsPayload;
    await page.route(`${ORIGIN}/card-*.svg`, (route) => route.fulfill({
        status: 200,
        contentType: 'image/svg+xml',
        body: '<svg xmlns="http://www.w3.org/2000/svg" width="640" height="400"><rect width="640" height="400" fill="#fd6"/></svg>',
    }));
    await openGame(page);
    await page.locator('[data-cookie-consent="accept"]').tap();
    await openNextQuestion(page);

    await expect(page.locator('#questionImage')).toBeVisible();
    await expect(page.locator('#questionPrompt')).toBeHidden();
    await expect(page.locator('#questionImageUnavailable')).toBeHidden();
    await expect(page.locator('#questionOptions .baraban-option').first()).toBeVisible();
});
