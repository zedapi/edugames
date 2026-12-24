import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';

const DEMO_PATH = '/uz/games/tug-of-war/chemistry';
const QUESTION = { uz: 'Savol', ru: 'Вопрос', de: 'Frage' };
const RIGHT_ANSWER = { uz: '3t3a', ru: '3t3b', de: '3t3c' };

const list = (lang) => Array.from({ length: 12 }, (_, index) => ({
    question: `${QUESTION[lang]} ${index + 1}`,
    h: RIGHT_ANSWER[lang],
    options: ['a', 'b', 'c', 'd'],
}));

async function openDemo(page, { held = {} } = {}) {
    const requests = [];
    const documents = [];

    await page.route('**/questions', async (route) => {
        const { pathname } = new URL(route.request().url());
        const lang = pathname.split('/')[1];

        requests.push(pathname);
        await held[lang];
        await route.fulfill({ contentType: 'application/json', body: JSON.stringify(list(lang)) });
    });
    page.on('request', (request) => {
        if (request.isNavigationRequest() && request.frame() === page.mainFrame()) documents.push(request.url());
    });

    await page.goto(`${DEMO_PATH}?utm_source=x#board`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#startGameBtn')).toBeEnabled();

    return { requests, documents };
}

async function pressFlag(page, lang) {
    await page.locator('#langToggle').click();
    await page.locator(`.lang-btn[data-lang="${lang}"]`).click();
}

async function startRound(page) {
    const next = page.locator('#setupNextBtn');
    if (await next.isVisible()) await next.click();

    await page.locator('#startGameBtn').click();
    await expect(page.locator('#startScreen')).toBeHidden();
}

async function answerRight(page, side, score) {
    const keypad = page.locator(`#${side}QuizKeypad`);
    await expect(keypad.locator('.quiz-btn').first()).toBeEnabled();
    const question = await page.locator(`#${side}ProblemText`).textContent();
    const lang = Object.keys(QUESTION).find((key) => question.includes(QUESTION[key]));

    await keypad.locator(`[data-answer-hash="${RIGHT_ANSWER[lang]}"]`).click();
    await expect(page.locator(`#${side}Score`)).toHaveText(String(score));
}

const secondsLeft = async (page) => {
    const [minutes, seconds] = (await page.locator('#gameTimer').textContent()).split(':').map(Number);

    return minutes * 60 + seconds;
};

const gateMarkup = () => {
    const state = {
        variant: 'hard',
        limit: 3,
        used: 2,
        remaining: 1,
        blocked: false,
        show_modal: false,
        resets_at: '2026-12-25T00:00:00+05:00',
        google_url: 'http://localhost/uz/games/continue/google',
        register_url: 'http://localhost/uz/games/continue/register',
        login_url: 'http://localhost/uz/games/continue/login',
    };
    const copy = { hard: { title: 'Eski sarlavha', body: 'Eski matn' }, resets: 'Eski :time' };
    const attribute = (value) => JSON.stringify(value).replaceAll('"', '&quot;');
    const component = readFileSync(new URL('../../../resources/views/components/game/guest-gate.blade.php', import.meta.url), 'utf8');

    return {
        state,
        html: component
            .slice(component.indexOf('<div data-guest-gate '), component.lastIndexOf('@endif'))
            .replace(/@if \(\$theme === 'dark'\).*?@endif/, '')
            .replace(/data-state="\{\{.*?\}\}"/, `data-state="${attribute(state)}"`)
            .replace(/data-copy="\{\{.*?\}\}"/, `data-copy="${attribute(copy)}"`)
            .replace(/@include\(.*?\)/, '')
            .replace(/<x-menu\.icon[^>]*\/>/g, '')
            .replace(/\{\{ \$gateId \}\}/g, 'gate')
            .replace(/\{\{.*?\}\}/g, 'Eski'),
    };
};

test('a flag in a round keeps the round and turns both sides to the new language', async ({ page }) => {
    let release;
    const held = { ru: new Promise((resolve) => { release = resolve; }) };
    const { requests, documents } = await openDemo(page, { held });

    await page.locator('.time-btn[data-time="300"]').click();
    await page.locator('#setupNextBtn').click();
    await page.locator('#teamLeftName').fill('Burgutlar');
    await page.locator('#teamRightName').fill('Lochinlar');
    await startRound(page);
    await expect(page.locator('#leftProblemText')).toContainText('Savol');
    await answerRight(page, 'left', 1);
    await expect.poll(() => secondsLeft(page)).toBeLessThan(298);

    const before = await secondsLeft(page);
    const question = await page.locator('#rightProblemText').textContent();
    await pressFlag(page, 'ru');

    await expect(page.locator('html')).toHaveAttribute('lang', 'ru');
    expect(new URL(page.url()).pathname + new URL(page.url()).search + new URL(page.url()).hash)
        .toBe('/ru/games/tug-of-war/chemistry?utm_source=x#board');
    await expect(page.locator('#leftScore')).toHaveText('1');
    await expect(page.locator('#leftTeamHeader')).toHaveText('Burgutlar');
    await expect(page.locator('#rightTeamHeader')).toHaveText('Lochinlar');
    await expect(page.locator('#rightProblemText')).toHaveText(question);
    const after = await secondsLeft(page);
    expect(after).toBeLessThanOrEqual(before);
    expect(after).toBeGreaterThan(before - 10);

    await expect.poll(() => requests).toEqual([
        '/uz/games/tug-of-war/chemistry/questions',
        '/ru/games/tug-of-war/chemistry/questions',
    ]);
    const arrived = page.waitForResponse((response) => new URL(response.url()).pathname === '/ru/games/tug-of-war/chemistry/questions');
    release();
    await arrived;
    await expect(page.locator('#rightProblemText')).toHaveText(question);
    await answerRight(page, 'right', 1);
    expect(await secondsLeft(page)).toBeLessThanOrEqual(before);
    await answerRight(page, 'left', 2);
    await expect(page.locator('#leftProblemText')).toContainText('Вопрос');
    await expect(page.locator('#rightProblemText')).toContainText('Вопрос');

    expect(requests).toHaveLength(2);
    expect(documents).toHaveLength(1);
});

test('a flag in the setup dialog turns the whole page, and a refresh keeps it', async ({ page }) => {
    const { requests, documents } = await openDemo(page);
    await expect(page.locator('#demoAboutMeta')).not.toHaveAttribute('hidden');
    await expect(page.locator('#demoAboutSamplesBlock')).not.toHaveAttribute('hidden');

    await pressFlag(page, 'ru');

    await expect(page).toHaveTitle('Перетягивание каната: Химия - EduGames.uz');
    await expect(page.locator('.game-play-topbar h1')).toHaveText('Химия');
    await expect(page.locator('.game-play-topbar__brand')).toHaveAttribute('href', '/ru/games');
    await expect(page.locator('#leftProblemImageUnavailable')).toHaveText('Изображение недоступно');
    await expect(page.locator('#rightProblemImageUnavailable')).toHaveText('Изображение недоступно');
    await expect(page.locator('[data-game-bg-toggle]')).toHaveAttribute('aria-label', 'Фон');
    await expect(page.locator('[data-game-bg-toggle]')).toHaveAttribute('title', 'Фон');
    await expect(page.locator('[data-game-bg-panel]')).toHaveAttribute('aria-label', 'Фон');
    await expect(page.locator('.game-bg-panel__title')).toHaveText('Фон');
    await expect(page.locator('.game-bg-swatches')).toHaveAttribute('aria-label', 'Фон');
    await expect(page.locator('.view-group--background')).toHaveAttribute('aria-label', 'Фон');
    await expect(page.locator('.game-bg-swatch__label')).toHaveText(['Обычный', 'Класс', 'Небо', 'Мята', 'Рассвет', 'Лаванда', 'Графит']);
    await expect(page.locator('[data-game-bg-value="sky"]')).toHaveAttribute('title', 'Небо');
    await expect(page.locator('.tug-audio-card__title')).toHaveText(['Андижан полькаси', 'Ритм']);
    await expect(page.locator('[data-audio-select="default"]')).toHaveAttribute('title', 'Традиционная фоновая мелодия для урока.');
    await expect(page.locator('[data-audio-select="default"]')).toHaveAttribute('aria-label', /: Андижан полькаси$/);
    await expect(page.locator('[data-audio-preview="energy"]')).toHaveAttribute('aria-label', /: Ритм$/);
    await expect(page.locator('.tug-audio-trigger')).toHaveAttribute('aria-label', /: Андижан полькаси$/);
    await expect(page.locator('#demoAboutMeta')).toHaveAttribute('hidden');
    await expect(page.locator('#demoAboutSamplesBlock')).toHaveAttribute('hidden');

    await pressFlag(page, 'uz');
    await expect(page.locator('.game-play-topbar h1')).toHaveText('Kimyo');
    await expect(page.locator('#demoAboutMeta')).not.toHaveAttribute('hidden');
    await expect(page.locator('#demoAboutSamplesBlock')).not.toHaveAttribute('hidden');

    await pressFlag(page, 'ru');
    await startRound(page);
    await expect(page.locator('#leftProblemText')).toContainText('Вопрос');
    expect(requests).toHaveLength(4);
    expect(documents).toHaveLength(1);

    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('html')).toHaveAttribute('lang', 'ru');
    await expect(page.locator('#startBtnText')).toHaveText('Начать');
    expect(requests.at(-1)).toBe('/ru/games/tug-of-war/chemistry/questions');
});

test('a flag after the end gives the replay and the copied link the new language', async ({ page, context }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    const { requests } = await openDemo(page);

    await startRound(page);
    for (let score = 1; score <= 6; score += 1) await answerRight(page, 'left', score);
    await expect(page.locator('#playAgainBtn')).toBeVisible();

    await pressFlag(page, 'de');
    await expect(page.locator('html')).toHaveAttribute('lang', 'de');
    await expect(page.locator('#playAgainBtn')).toBeVisible();
    await page.locator('#copyGameLinkBtn').click();
    const link = await page.evaluate(() => navigator.clipboard.readText());
    expect(new URL(link).pathname).toBe('/de/games/tug-of-war/chemistry');

    await page.locator('#playAgainBtn').click();
    await expect(page.locator('#leftProblemText')).toContainText('Frage');
    await expect(page.locator('#rightProblemText')).toContainText('Frage');
    expect(requests).toHaveLength(2);

    await page.goto(link, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('html')).toHaveAttribute('lang', 'de');
    await expect(page.locator('.game-play-topbar h1')).toHaveText('Chemie');
});

test('the guest window opened after a flag speaks the new language', async ({ page }) => {
    const { state, html } = gateMarkup();

    await page.route(`**${DEMO_PATH}?*`, async (route) => {
        const response = await route.fetch();
        await route.fulfill({ response, body: (await response.text()).replace('</body>', `${html}</body>`) });
    });
    await page.route('**/rounds', (route) => route.fulfill({
        status: 403,
        contentType: 'application/json',
        body: JSON.stringify({ ok: false, code: 'guest_round_quota', guest_gate: { ...state, used: 3, remaining: 0, blocked: true } }),
    }));

    await openDemo(page);
    await pressFlag(page, 'ru');
    await startRound(page);

    const gate = page.locator('[data-guest-gate-dialog]');
    await expect(gate).toBeVisible();
    await expect(gate.locator('[data-guest-gate-title]')).toHaveText('Бесплатные игры на сегодня закончились');
    await expect(gate.locator('[data-guest-gate-body]')).toHaveText('Аккаунт снимает дневной лимит, а ваш результат в таблице закрепляется за аккаунтом, а не за этим браузером.');
    await expect(gate.locator('[data-guest-gate-resets]')).toHaveText(/^Бесплатные игры обновятся в /);
    await expect(gate.locator('[data-guest-gate-google-label]')).toHaveText('Продолжить с Google');
    await expect(gate.locator('[data-guest-gate-register-label]')).toHaveText('Создать аккаунт');
    await expect(gate.locator('[data-guest-gate-login-label]')).toHaveText('У меня уже есть аккаунт');

    for (const action of ['google', 'register', 'login']) {
        const href = new URL(await gate.locator(`[data-guest-gate-${action}]`).getAttribute('href'));

        expect(href.pathname).toBe(`/ru/games/continue/${action}`);
        expect(href.searchParams.get('path')).toBe('/ru/games/tug-of-war/chemistry?utm_source=x');
    }

    await expect(gate).not.toContainText('Eski');
});
