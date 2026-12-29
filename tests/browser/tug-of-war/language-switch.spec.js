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

async function openDemo(page) {
    const requests = [];
    const documents = [];

    await page.route('**/questions', async (route) => {
        const { pathname } = new URL(route.request().url());
        requests.push(pathname);
        await route.fulfill({ contentType: 'application/json', body: JSON.stringify(list(pathname.split('/')[1])) });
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

async function rightHash(page, side) {
    const question = await page.locator(`#${side}ProblemText`).textContent();

    return RIGHT_ANSWER[Object.keys(QUESTION).find((key) => question.includes(QUESTION[key]))];
}

async function answerRight(page, side, score) {
    const keypad = page.locator(`#${side}QuizKeypad`);
    await expect(keypad.locator('.quiz-btn').first()).toBeEnabled();
    await keypad.locator(`[data-answer-hash="${await rightHash(page, side)}"]`).click();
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

const UZ_QUESTIONS = '/uz/games/tug-of-war/chemistry/questions';

const address = (page) => {
    const { pathname, search, hash } = new URL(page.url());

    return pathname + search + hash;
};

const watchHistory = (page) => page.evaluate(() => {
    window.historyCalls = [];
    for (const name of ['pushState', 'replaceState']) {
        const original = history[name].bind(history);
        history[name] = (...args) => {
            window.historyCalls.push(name);
            original(...args);
        };
    }
});
const historyCalls = (page) => page.evaluate(() => window.historyCalls);

async function expectQuestions(page, side, language) {
    await expect(page.locator(`#${side}ProblemText`)).toContainText(QUESTION[language]);
    await expect(page.locator(`#${side}ProblemText`)).toHaveAttribute('lang', language);
    for (const button of await page.locator(`#${side}QuizKeypad .quiz-btn`).all()) {
        await expect(button).toHaveAttribute('lang', language);
    }
}

test('a flag changes the interface of a subject demo and never its questions', async ({ page }) => {
    const { requests, documents } = await openDemo(page);
    await watchHistory(page);

    await page.locator('.time-btn[data-time="300"]').click();
    await page.locator('#setupNextBtn').click();
    await page.locator('#teamLeftName').fill('Burgutlar');
    await page.locator('#teamRightName').fill('Lochinlar');
    await startRound(page);
    await expectQuestions(page, 'left', 'uz');
    await answerRight(page, 'left', 1);
    await expect.poll(() => secondsLeft(page)).toBeLessThan(298);

    const before = await secondsLeft(page);
    const question = await page.locator('#rightProblemText').textContent();
    await pressFlag(page, 'ru');

    await expect(page.locator('html')).toHaveAttribute('lang', 'ru');
    await expect(page.locator('.game-play-topbar h1')).toHaveText('Химия');
    await expect(page.locator('#leftQuizKeypad')).toHaveAttribute('aria-label', 'Варианты ответов');
    expect(address(page)).toBe('/uz/games/tug-of-war/chemistry?utm_source=x#board');
    await expect(page.locator('#leftScore')).toHaveText('1');
    await expect(page.locator('#leftTeamHeader')).toHaveText('Burgutlar');
    await expect(page.locator('#rightTeamHeader')).toHaveText('Lochinlar');
    await expect(page.locator('#rightProblemText')).toHaveText(question);
    await expectQuestions(page, 'right', 'uz');
    const after = await secondsLeft(page);
    expect(after).toBeLessThanOrEqual(before);
    expect(after).toBeGreaterThan(before - 10);

    await answerRight(page, 'right', 1);
    expect(await secondsLeft(page)).toBeLessThanOrEqual(before);
    await answerRight(page, 'left', 2);
    await expect(page.locator('#leftQuizKeypad .quiz-btn').first()).toBeEnabled();
    await expect(page.locator('#rightQuizKeypad .quiz-btn').first()).toBeEnabled();
    await expectQuestions(page, 'left', 'uz');
    await expectQuestions(page, 'right', 'uz');
    expect(requests).toEqual([UZ_QUESTIONS]);

    for (let score = 3; score <= 7; score += 1) await answerRight(page, 'left', score);
    await expect(page.locator('#playAgainBtn')).toBeVisible();
    await expect(page.locator('#leftProblemText')).not.toHaveAttribute('lang');

    await page.waitForTimeout(700);
    await page.locator('#playAgainBtn').click();
    await expect(page.locator('#leftQuizKeypad .quiz-btn').first()).toBeEnabled();
    await expectQuestions(page, 'left', 'uz');
    await expectQuestions(page, 'right', 'uz');

    expect(requests).toEqual([UZ_QUESTIONS, UZ_QUESTIONS]);
    expect(await historyCalls(page)).toEqual([]);
    expect(documents).toHaveLength(1);

    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('html')).toHaveAttribute('lang', 'uz');
    await expect(page.locator('#startBtnText')).toHaveText('Boshlash');
    expect(address(page)).toBe('/uz/games/tug-of-war/chemistry?utm_source=x#board');
});

test('a flag in the setup dialog turns the interface and keeps the questions, the address and the home', async ({ page }) => {
    const { requests, documents } = await openDemo(page);
    await watchHistory(page);
    const brand = await page.locator('.game-play-topbar__brand').getAttribute('href');
    const meta = await page.locator('#demoAboutMeta').textContent();
    await expect(page.locator('#demoAboutMeta')).not.toHaveAttribute('hidden');
    await expect(page.locator('#demoAboutSamplesBlock')).not.toHaveAttribute('hidden');

    await pressFlag(page, 'ru');

    await expect(page).toHaveTitle('Перетягивание каната: Химия - EduGames.uz');
    await expect(page.locator('.game-play-topbar h1')).toHaveText('Химия');
    await expect(page.locator('.game-play-topbar__brand')).toHaveAttribute('href', brand);
    await expect(page.locator('#leftProblemImageUnavailable')).toHaveText('Изображение недоступно');
    await expect(page.locator('#rightProblemImageUnavailable')).toHaveText('Изображение недоступно');
    await expect(page.locator('#backgroundRowLabel')).toHaveText('Фон');
    await expect(page.locator('[data-game-bg-panel]')).toHaveAttribute('aria-label', 'Фон');
    await expect(page.locator('[data-game-bg-group]')).toHaveText(['Общие', 'Национальные']);
    await expect(page.locator('[data-game-bg-motion-switch] .game-settings__label')).toHaveText('Движение фона');
    await expect(page.locator('[data-game-bg-motion-note]')).toHaveText('На вашем устройстве движение отключено');
    await expect(page.locator('.view-group--background')).toHaveAttribute('aria-label', 'Фон');
    await expect(page.locator('.game-bg-swatch__label')).toHaveText(['Обычный', 'Класс', 'Зелёный луг', 'Подводный мир', 'Космос', 'Лес', 'Горы и тюльпаны', 'Самарканд', 'Узбекский дворик', 'Вечер в Хиве', 'Сад с павлином', 'Степь и юрта', 'Большой каньон', 'Чайные холмы']);
    await expect(page.locator('[data-game-bg-value="ocean"]')).toHaveAttribute('title', 'Подводный мир');
    await expect(page.locator('.tug-audio-card__title')).toHaveText(['Андижан полькаси', 'Ритм']);
    await expect(page.locator('[data-audio-select="default"]')).toHaveAttribute('title', 'Традиционная фоновая мелодия для урока.');
    await expect(page.locator('[data-audio-select="default"]')).toHaveAttribute('aria-label', /: Андижан полькаси$/);
    await expect(page.locator('[data-audio-preview="energy"]')).toHaveAttribute('aria-label', /: Ритм$/);
    await expect(page.locator('.tug-audio-trigger')).toHaveAttribute('aria-label', /: Андижан полькаси$/);
    await expect(page.locator('#demoAboutMeta')).not.toHaveAttribute('hidden');
    await expect(page.locator('#demoAboutSamplesBlock')).not.toHaveAttribute('hidden');
    await expect(page.locator('#demoAboutMeta')).not.toHaveText(meta);
    await expect(page.locator('#demoAboutMeta')).toContainText("O'zbekcha");
    expect(address(page)).toBe('/uz/games/tug-of-war/chemistry?utm_source=x#board');

    await startRound(page);
    await expectQuestions(page, 'left', 'uz');
    await expectQuestions(page, 'right', 'uz');
    expect(requests).toEqual([UZ_QUESTIONS]);
    expect(await historyCalls(page)).toEqual([]);
    expect(documents).toHaveLength(1);

    await page.route((url) => url.pathname === '/uz', (route) => route.fulfill({ contentType: 'text/html', body: 'home' }));
    await page.locator('#homeBtn').click();
    await page.waitForURL((url) => url.pathname === '/uz');
});

test('a flag after the end keeps the replay and the copied link in the page language', async ({ page, context }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    const { requests } = await openDemo(page);

    await startRound(page);
    for (let score = 1; score <= 6; score += 1) await answerRight(page, 'left', score);
    await expect(page.locator('#playAgainBtn')).toBeVisible();
    await page.waitForTimeout(700);

    await pressFlag(page, 'de');
    await expect(page.locator('html')).toHaveAttribute('lang', 'de');
    await expect(page.locator('#playAgainBtn')).toBeVisible();
    await expect(page.locator('#leftProblemText')).not.toHaveAttribute('lang');
    await page.locator('#copyGameLinkBtn').click();
    const link = await page.evaluate(() => navigator.clipboard.readText());
    expect(new URL(link).pathname).toBe('/uz/games/tug-of-war/chemistry');

    await page.locator('#playAgainBtn').click();
    await expect(page.locator('#leftQuizKeypad .quiz-btn').first()).toBeEnabled();
    await expectQuestions(page, 'left', 'uz');
    await expectQuestions(page, 'right', 'uz');
    expect(requests).toEqual([UZ_QUESTIONS, UZ_QUESTIONS]);

    const opened = await context.newPage();
    await opened.goto(link, { waitUntil: 'domcontentloaded' });
    await expect(opened.locator('html')).toHaveAttribute('lang', 'uz');
    await expect(opened.locator('.game-play-topbar h1')).toHaveText('Kimyo');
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
        expect(href.searchParams.get('path')).toBe('/uz/games/tug-of-war/chemistry?utm_source=x');
    }

    await expect(gate).not.toContainText('Eski');
});

const focusedId = (page) => page.evaluate(() => document.activeElement.id);
const focusInMenu = (page) => page.evaluate(() => document.getElementById('langMenu').contains(document.activeElement));

async function openMenuByKeyboard(page) {
    await page.locator('#langToggle').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#langToggle')).toHaveAttribute('aria-expanded', 'true');
    await expect(page.locator('#langMenu')).toHaveCSS('opacity', '1');
}

async function tabToFlag(page, lang) {
    const flag = page.locator(`.lang-btn[data-lang="${lang}"]`);
    for (let step = 0; step < 5 && !(await flag.evaluate((el) => el === document.activeElement)); step += 1) {
        await page.keyboard.press('Tab');
    }
    await expect(flag).toBeFocused();
}

for (const [name, path] of [['a subject demo', DEMO_PATH], ['the maths demo', '/uz/games/tug-of-war/math']]) {
    test(`a flag chosen by keyboard in a round of ${name} gives the focus back to the button`, async ({ page }) => {
        await page.route('**/questions', (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify(list(new URL(route.request().url()).pathname.split('/')[1])),
        }));
        await page.goto(path, { waitUntil: 'domcontentloaded' });
        await expect(page.locator('#startGameBtn')).toBeEnabled();
        for (let step = 0; step < 4 && await page.locator('#setupNextBtn').isVisible(); step += 1) {
            await page.locator('#setupNextBtn').click();
        }
        await page.locator('#startGameBtn').click();
        await expect(page.locator('#startScreen')).toBeHidden();

        await openMenuByKeyboard(page);
        await tabToFlag(page, 'ru');
        await page.keyboard.press('Enter');

        await expect(page.locator('html')).toHaveAttribute('lang', 'ru');
        expect(await focusedId(page)).toBe('langToggle');
        await page.keyboard.press('Tab');
        expect(await focusInMenu(page)).toBe(false);

        await openMenuByKeyboard(page);
        await tabToFlag(page, 'de');
        await page.keyboard.press('Escape');
        await expect(page.locator('#langToggle')).toHaveAttribute('aria-expanded', 'false');
        expect(await focusedId(page)).toBe('langToggle');
        await expect(page.locator('html')).toHaveAttribute('lang', 'ru');
    });
}

for (const reducedMotion of ['no-preference', 'reduce']) {
    test(`a closed language menu is out of reach and still fades, motion ${reducedMotion}`, async ({ page }) => {
        await page.emulateMedia({ reducedMotion });
        await openDemo(page);
        const menu = page.locator('#langMenu');
        const flags = page.locator('#languageSelector').getByRole('option');

        await expect(menu).toHaveCSS('visibility', 'hidden');
        await expect(flags).toHaveCount(0);

        await page.locator('#langToggle').click();
        await expect(menu).toHaveCSS('opacity', '1');
        await expect(flags).toHaveCount(5);

        const fading = await page.evaluate(() => new Promise((resolve) => {
            const element = document.getElementById('langMenu');
            const frames = [];
            const read = () => {
                const { opacity, visibility } = getComputedStyle(element);
                frames.push({ opacity: Number(opacity), visibility });
                if (opacity === '0' || frames.length > 200) resolve(frames.filter((frame) => frame.opacity > 0 && frame.opacity < 1));
                else requestAnimationFrame(read);
            };
            document.querySelector('.game-play-topbar h1').click();
            read();
        }));
        expect(fading.length > 0).toBe(reducedMotion === 'no-preference');
        expect(fading.every((frame) => frame.visibility === 'visible')).toBe(true);

        await expect(menu).toHaveCSS('visibility', 'hidden');
        await expect(menu).toHaveCSS('opacity', '0');
        await expect(flags).toHaveCount(0);
    });
}

test('a flag on the maths demo turns the how-to-play texts and leaves the ten samples', async ({ page }) => {
    await page.goto('/uz/games/tug-of-war/math', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#startGameBtn')).toBeEnabled();
    const samples = page.locator('#demoAboutSamplesBlock li');
    await expect(samples).toHaveCount(10);
    const before = await samples.allTextContents();
    await expect(page.locator('#demoAboutHowTitle')).toHaveText("Qanday o'ynaladi");

    await pressFlag(page, 'ru');

    await expect(page.locator('#demoAboutHowTitle')).toHaveText('Как играть');
    await expect(page.locator('#demoAboutHow')).toHaveText('Две команды играют на одном экране. Учитель выбирает действие, разрядность чисел и время. Верный ответ тянет канат к своей команде.');
    await expect(page.locator('#demoAboutGuest')).toHaveText('Начать можно сразу, без регистрации. После нескольких игр за день может появиться просьба войти в аккаунт.');
    expect(await samples.allTextContents()).toEqual(before);
});

test('the first flag takes the focus even when Tab follows the opening at once', async ({ page }) => {
    await openDemo(page);
    await startRound(page);

    const focused = await page.evaluate(() => {
        document.getElementById('langToggle').click();
        const flag = document.querySelector('#langMenu .lang-btn');
        flag.focus();

        return document.activeElement === flag;
    });

    expect(focused).toBe(true);
});

test('a menu that closes beside a game played by keyboard leaves the focus on the answers', async ({ page }) => {
    await openDemo(page);
    await startRound(page);
    const answer = page.locator('#leftQuizKeypad .quiz-btn').first();
    await expect(answer).toBeEnabled();

    await page.locator('#langToggle').click();
    await answer.focus();
    await page.keyboard.press('Escape');
    await expect(page.locator('#langToggle')).toHaveAttribute('aria-expanded', 'false');
    await expect(answer).toBeFocused();

    await page.locator('#langToggle').click();
    const right = page.locator(`#rightQuizKeypad [data-answer-hash="${RIGHT_ANSWER.uz}"]`);
    await right.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#rightScore')).toHaveText('1');
    await expect(page.locator('#langToggle')).toHaveAttribute('aria-expanded', 'false');
    expect(await focusedId(page)).not.toBe('langToggle');
});

test('the hidden score line follows the flag silently and says a score once', async ({ page }) => {
    await openDemo(page);
    await startRound(page);
    await answerRight(page, 'left', 1);
    const line = page.locator('#gameA11yStatus');
    await expect(line).toHaveText("Ko'k jamoa: 1, Qizil jamoa: 0");

    await page.evaluate(() => {
        const element = document.getElementById('gameA11yStatus');
        window.scoreWrites = [];
        new MutationObserver(() => window.scoreWrites.push([element.getAttribute('aria-live'), element.textContent]))
            .observe(element, { childList: true });
    });
    const writes = () => page.evaluate(() => window.scoreWrites);

    await pressFlag(page, 'ru');
    await expect(line).toHaveText('Синяя команда: 1, Красная команда: 0');
    await page.waitForTimeout(400);
    expect(await writes()).toEqual([['off', 'Синяя команда: 1, Красная команда: 0']]);

    await answerRight(page, 'right', 1);
    await expect(line).toHaveText('Синяя команда: 1, Красная команда: 1');
    expect((await writes()).slice(1)).toEqual([['polite', 'Синяя команда: 1, Красная команда: 1']]);

    await expect(page.locator('#leftQuizKeypad .quiz-btn').first()).toBeEnabled();
    await page.evaluate((hash) => {
        const answer = document.querySelector(`#leftQuizKeypad [data-answer-hash="${hash}"]`);
        new MutationObserver((_, observer) => {
            observer.disconnect();
            document.querySelector('.lang-btn[data-lang="de"]').click();
        }).observe(document.getElementById('leftScore'), { childList: true });
        answer.click();
    }, await rightHash(page, 'left'));
    await expect(line).toHaveText('Blaues Team: 2, Rotes Team: 1');
    await page.waitForTimeout(400);
    expect((await writes()).slice(2)).toEqual([['polite', 'Blaues Team: 2, Rotes Team: 1']]);
});

const contrast = (element) => {
    const channels = (value) => value.match(/[\d.]+/g).map(Number);
    const luminance = (value) => {
        const [r, g, b] = channels(value).map((c) => (c / 255 <= 0.04045 ? c / 255 / 12.92 : ((c / 255 + 0.055) / 1.055) ** 2.4));

        return 0.2126 * r + 0.7152 * g + 0.0722 * b;
    };
    let surface = element;
    while (channels(getComputedStyle(surface).backgroundColor)[3] === 0) surface = surface.parentElement;
    const [light, dark] = [luminance(getComputedStyle(element).color), luminance(getComputedStyle(surface).backgroundColor)].sort((a, b) => b - a);

    return (light + 0.05) / (dark + 0.05);
};

test('a subject demo names the interface at the flag and the question language by name', async ({ page }) => {
    await openDemo(page);
    const flag = page.locator('#langToggle');
    const menu = page.getByRole('listbox', { includeHidden: true });
    await expect(flag).toHaveAttribute('aria-label', "Interfeys tili: O'zbekcha");

    await page.locator('.demo-about__summary').click();
    await expect(page.locator('#demoAboutMeta')).toContainText("Savollar tili: O'zbekcha.");
    expect(await page.locator('#demoAboutMeta').evaluate(contrast)).toBeGreaterThanOrEqual(4.5);

    await pressFlag(page, 'ru');
    await expect(flag).toHaveAttribute('aria-label', 'Язык интерфейса: Русский');
    await expect(flag).toHaveAttribute('title', 'Язык интерфейса: Русский');
    await expect(page.locator('#demoAboutMeta')).toContainText("O'zbekcha");
    await flag.click();
    await expect(page.locator('#langMenuTitle')).toHaveText('Язык интерфейса');
    await expect(page.locator('#langMenuTitle')).toBeVisible();
    await expect(menu).toHaveAccessibleName('Язык интерфейса');
    for (const lang of ['de', 'es']) {
        await page.locator(`.lang-btn[data-lang="${lang}"]`).click();
        await flag.click();
        await expect(page.locator('#langMenu')).toHaveCSS('opacity', '1');
        expect(await page.locator('#langMenu').evaluate((element) => element.scrollHeight - element.clientHeight)).toBeLessThanOrEqual(0);
    }
});

for (const [width, height] of [[740, 360], [667, 375]]) {
    test(`the language menu stays on the screen at ${width}x${height} with the cookie notice open`, async ({ browser, baseURL }) => {
        const context = await browser.newContext({ baseURL, viewport: { width, height }, isMobile: true, hasTouch: true });
        const page = await context.newPage();
        await openDemo(page);

        for (const lang of ['ru', 'uz']) {
            await pressFlag(page, lang);
            await page.locator('#langToggle').click();
            await expect(page.locator('#langMenu')).toHaveCSS('opacity', '1');
            await expect.poll(() => page.locator('#langMenu').evaluate((menu) => {
                const { top, bottom } = menu.getBoundingClientRect();

                return top >= 0 && bottom <= window.innerHeight;
            })).toBe(true);
            for (const button of await page.locator('#langMenu .lang-btn').all()) {
                await button.scrollIntoViewIfNeeded();
                expect(await button.evaluate((el) => {
                    const { x, y, width, height } = el.getBoundingClientRect();

                    return el.contains(document.elementFromPoint(x + width / 2, y + height / 2));
                })).toBe(true);
            }
            await page.keyboard.press('Escape');
        }

        await context.close();
    });
}

const focusedName = (page) => page.evaluate(() => {
    const element = document.activeElement;

    return element.dataset.lang ? `lang:${element.dataset.lang}` : element.id || element.className;
});

async function tabUntil(page, name, key = 'Tab') {
    const seen = [];
    for (let step = 0; step < 30 && seen.at(-1) !== name; step += 1) {
        await page.keyboard.press(key);
        seen.push(await focusedName(page));
    }
    expect(seen.at(-1)).toBe(name);

    return seen;
}

test('the flag and its menu are in the Tab loop of the setup dialog', async ({ page }) => {
    await openDemo(page);
    await expect.poll(() => focusedName(page)).not.toBe('');
    const first = await focusedName(page);
    const flag = page.locator('#langToggle');
    // Unanswered, the cookie notice is part of the loop: tug-cookie-notice.spec.js.
    await page.locator('[data-cookie-consent="accept"]').click();

    const forward = await tabUntil(page, 'langToggle');
    expect(forward).toContain('demo-about__summary');
    await page.keyboard.press('Tab');
    expect(await focusedName(page)).toBe(first);
    await page.keyboard.press('Shift+Tab');
    expect(await focusedName(page)).toBe('langToggle');

    await page.keyboard.press('Enter');
    await expect(flag).toHaveAttribute('aria-expanded', 'true');
    for (const lang of ['uz', 'ru', 'en', 'de', 'es']) {
        await page.keyboard.press('Tab');
        expect(await focusedName(page)).toBe(`lang:${lang}`);
    }
    await page.keyboard.press('Tab');
    expect(await focusedName(page)).toBe(first);
    await page.keyboard.press('Shift+Tab');
    expect(await focusedName(page)).toBe('lang:es');

    await page.keyboard.press('Escape');
    await expect(flag).toHaveAttribute('aria-expanded', 'false');
    await expect(flag).toBeFocused();
    await expect(page.locator('#startScreen')).toBeVisible();

    await page.keyboard.press('Enter');
    await tabUntil(page, 'lang:ru');
    await page.keyboard.press('Enter');
    await expect(page.locator('html')).toHaveAttribute('lang', 'ru');
    await expect(flag).toBeFocused();
    await expect(page.locator('#startScreen')).toBeVisible();
});

