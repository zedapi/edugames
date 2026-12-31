import { readFileSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';
import { ROOT } from './support/play-page.mjs';

const WINDOW = '#finishModal';
const PANEL = '#viewControlsPanel';
const CELL = 'button.zk-value-cell:not(.used)';
const SIZES = [[320, 480], [320, 568], [375, 667], [390, 844], [740, 360], [1366, 641], [1366, 768]];
const SIX = [10000, 700, 400, 100, 0, -500].map((score, index) => ({ name: `${index + 1}-jamoa Buyuk ipak yo'lining bilimdonlari`.slice(0, 40), score }));

const SETS = path.join(ROOT, 'database/official-sets');
const WALK = JSON.parse(readFileSync(path.join(SETS, 'uz/math-uz-picture-board-time.json'), 'utf8')).questions[4];
const PICTURE = `data:image/webp;base64,${readFileSync(path.join(SETS, WALK.image)).toString('base64')}`;
const LETTERS = "Bolalar soat o'n birda sayrdan qaytib kelishdi. ".repeat(6);
const QUESTION_SIZES = [
    { size: [1920, 1080], caption: 255, answer: 239 },
    { size: [1440, 900], caption: 170, answer: 175 },
    { size: [1366, 641], caption: 160, answer: 165 },
    { size: [1280, 720], caption: 150, answer: 150 },
    { size: [1024, 768], caption: 93, answer: 130 },
    { size: [768, 1024], caption: 80, answer: 85 },
    { size: [390, 844], caption: 45, answer: 45 },
    { size: [360, 640], caption: 45, answer: 42 },
];

const open = (page, options = {}) => openGame(page, { game: 'jeopardy', answer: { '/plays': { ok: true } }, ...options });

const openBeforeLast = async (page, teams, options = {}) => {
    const opened = await open(page, options);

    await page.evaluate((stored) => {
        const { subjectSlug, questions } = window.ZAKOVAT_GAME;

        localStorage.setItem(`edugames:jeopardy:state:guest:${subjectSlug}`, JSON.stringify({ teams: stored, activeTeamIndex: 0, usedIds: questions.slice(1).map(({ id }) => id) }));
    }, teams);
    await page.reload();

    return opened;
};

const answer = async (page, right = true) => {
    await page.locator(CELL).first().click();
    await page.locator('#revealAnswerBtn').click();
    await page.locator(right ? '#markCorrectBtn' : '#markWrongBtn').click();
};

const finish = async (page, right = true) => {
    await answer(page, right);
    await expect(page.locator(WINDOW)).toBeVisible();
    await page.waitForTimeout(300);
};

const places = (page) => page.locator('.zk-place').evaluateAll((rows) => rows.map((row) => [...row.children].map((cell) => cell.textContent.replace(/[^\p{L}\d -]/gu, ''))));

const free = (locator) => locator.evaluate((element) => {
    const { left, right, top, bottom } = element.getBoundingClientRect();

    return left >= 0 && top >= 0 && right <= window.innerWidth && bottom <= window.innerHeight
        && [top + 2, (top + bottom) / 2, bottom - 2].every((y) => [left + 14, (left + right) / 2, right - 14].every((x) => element.contains(document.elementFromPoint(x, y))));
});

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test('jeopardy ends a whole round with its winner and places, and play again gives a clean one', async ({ page }) => {
    const { errors } = await open(page);

    for (let index = 0; index < 12; index += 1) {
        expect(await page.locator(WINDOW).isHidden()).toBe(true);
        await answer(page, index !== 1);
    }

    await expect(page.locator(WINDOW)).toBeVisible();
    await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'won');
    await expect(page.locator('#finishModalTitle')).toHaveText('Jamoa 1');
    await expect(page.locator(`${WINDOW} [data-result-score]`)).toHaveText(/^1\D?200$/);
    await expect(page.locator(`${WINDOW} .game-result__total-label`)).toHaveText('ball');
    expect(await places(page)).toEqual([['1', 'Jamoa 1', '1200'], ['2', 'Jamoa 2', '1100']]);
    await expect(page.locator('.zk-place--winner')).toHaveText(/Jamoa 1/);
    await expect(page.locator('.zk-place--winner')).toHaveCSS('border-color', 'rgb(252, 211, 77)');
    await expect(page.locator('.game-result__confetti span')).toHaveCount(36);
    await expect(page.locator('#playAgainBtn')).toBeFocused();

    await page.waitForTimeout(300);
    await page.locator('#playAgainBtn').click();
    expect(await page.locator(WINDOW).isHidden()).toBe(true);
    expect(await page.locator('#confirmModal').isHidden()).toBe(true);
    await expect(page.locator(CELL)).toHaveCount(12);
    await expect(page.locator('#chipAnswered')).toHaveText('0');
    await expect(page.locator('.zk-team-score')).toHaveText(['0', '0']);
    await answer(page);
    await expect(page.locator('.zk-team-score')).toHaveText(['100', '0']);
    expect(errors).toEqual([]);
});

test('jeopardy names no winner when teams share the first place', async ({ page }) => {
    await openBeforeLast(page, [{ name: 'Olmos', score: 200 }, { name: 'Yulduz', score: 300 }, { name: 'Chaqmoq', score: -500 }]);
    await finish(page);

    await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'finished');
    await expect(page.locator('#finishModalTitle')).toHaveText('Durang');
    await expect(page.locator(`${WINDOW} [data-result-score]`)).toHaveText('300');
    expect(await places(page)).toEqual([['1', 'Olmos', '300'], ['1', 'Yulduz', '300'], ['3', 'Chaqmoq', '-500']]);
    await expect(page.locator('.zk-place--winner')).toHaveCount(0);
    await expect(page.locator('.game-result__confetti')).toHaveCount(0);
});

test('jeopardy does not call a team that played alone the winner', async ({ page }) => {
    await openBeforeLast(page, [{ name: 'Olmos', score: -200 }]);
    await finish(page, false);

    await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'finished');
    await expect(page.locator('#finishModalTitle')).toHaveText('Olmos');
    expect(await places(page)).toEqual([['1', 'Olmos', '-200']]);
    await expect(page.locator('.zk-place--winner')).toHaveCount(0);
});

test('jeopardy keeps every action in sight for six long names, and only the places scroll', async ({ page }) => {
    await openBeforeLast(page, SIX, { locale: 'ru', consent: 'none' });
    await finish(page);
    expect(await page.locator('#cookieConsentBanner').isHidden()).toBe(true);

    for (const [width, height] of SIZES) {
        await page.setViewportSize({ width, height });
        await page.waitForTimeout(100);

        for (const target of ['#playAgainBtn', '#toGamesBtn', '[data-result-copy]', '#homeBtn', '#viewSettingsBtn']) {
            expect(await free(page.locator(target)), `${target} at ${width}x${height}`).toBe(true);
        }

        expect(await page.locator(WINDOW).evaluate((root) => [root.scrollHeight - root.clientHeight, root.scrollWidth - root.clientWidth]), `${width}x${height}`).toEqual([0, 0]);
        expect(await page.locator('.zk-place').evaluateAll((rows) => rows.every((row) => row.scrollWidth <= row.clientWidth))).toBe(true);
        await page.locator('.zk-place').last().scrollIntoViewIfNeeded();
        expect(await page.locator('.zk-place').last().evaluate((row) => row.getBoundingClientRect().bottom - row.closest('[data-result-detail]').getBoundingClientRect().bottom)).toBeLessThanOrEqual(0);
    }
});

test('jeopardy opens its game settings over the result, keeps the keys there and shows a new name', async ({ page }) => {
    await openBeforeLast(page, [{ name: 'Olmos', score: 700 }, { name: 'Yulduz', score: 300 }]);
    await finish(page);
    await page.locator('#viewSettingsBtn').click();
    await page.locator('#settingsBtn').click();

    await expect(page.locator('#settingsModal')).toBeVisible();
    await expect(page.locator('#settingsCloseBtn')).toBeFocused();
    expect(await free(page.locator('#resetBtn'))).toBe(true);
    await page.keyboard.press('Shift+Tab');
    await expect(page.locator('#resetBtn')).toBeFocused();
    await page.locator('.zk-settings-team-name').first().fill('Burgut');
    await page.keyboard.press('Escape');

    expect(await page.locator('#settingsModal').isHidden()).toBe(true);
    await expect(page.locator(WINDOW)).toBeVisible();
    await expect(page.locator('#finishModalTitle')).toHaveText('Burgut');
    await expect(page.locator('#viewSettingsBtn')).toBeFocused();
    expect(await page.evaluate(() => document.body.style.overflow)).toBe('hidden');

    await page.locator('#viewSettingsBtn').click();
    await page.locator('#settingsBtn').click();
    await page.locator('#resetBtn').click();
    await page.locator('#confirmOkBtn').click();
    expect(await page.locator(WINDOW).isHidden()).toBe(true);
    expect(await page.evaluate(() => document.body.style.overflow)).toBe('hidden');
    await page.keyboard.press('Escape');
    expect(await page.evaluate(() => document.body.style.overflow)).toBe('');
});

test('jeopardy keeps the keyboard inside the result and leaves for the games', async ({ page }) => {
    await openBeforeLast(page, [{ name: 'Olmos', score: 700 }, { name: 'Yulduz', score: 300 }]);
    await finish(page);
    await page.keyboard.press('Escape');
    await expect(page.locator(WINDOW)).toBeVisible();

    const visited = [];

    for (let step = 0; step < 6; step += 1) {
        await page.keyboard.press('Tab');
        visited.push(await page.evaluate(() => document.activeElement.id || Object.keys(document.activeElement.dataset)[0]));
    }

    expect(visited).toEqual(['toGamesBtn', 'resultCopy', 'homeBtn', 'viewSettingsBtn', 'resultDetail', 'playAgainBtn']);
    await page.evaluate(() => {
        Object.defineProperty(document, 'referrer', { value: 'https://edugames.test/uz' });
        window.history.pushState({}, '');
    });
    const hub = page.waitForRequest((request) => request.isNavigationRequest() && request.url().endsWith('/uz/games/jeopardy'));
    await page.locator('#toGamesBtn').click();
    await hub;
});

test('jeopardy card is dark, switches the full screen and gives way to the game settings', async ({ page }) => {
    await open(page, { size: [1366, 768] });
    const toggle = page.locator('#viewSettingsBtn');

    await toggle.click();
    await expect(page.locator('#viewControls')).toHaveClass(/is-open/);
    await expect(page.locator(PANEL)).toHaveCSS('background-color', 'rgb(29, 41, 57)');
    await expect(page.locator(`${PANEL} .game-settings__row`)).toHaveText([/To'liq ekran/, /O'yin sozlamalari/]);

    const screen = page.locator('#fullscreenBtn');
    await screen.click();
    await expect(screen).toHaveAttribute('aria-checked', 'true');
    await screen.click();
    await expect(screen).toHaveAttribute('aria-checked', 'false');

    await page.keyboard.press('Escape');
    await expect(page.locator(PANEL)).toBeHidden();
    await toggle.click();
    await page.locator('#settingsBtn').click();
    await expect(page.locator('#settingsModal')).toBeVisible();
    await expect(page.locator(PANEL)).toBeHidden();
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await page.locator('#settingsCloseBtn').click();
    await expect(toggle).toBeFocused();
});

test('jeopardy moves the pressed tile and the pressed verdict', async ({ page }) => {
    await open(page);
    await page.evaluate(() => {
        window.pressed = [];
        const { animate } = Element.prototype;

        Element.prototype.animate = function record(...args) {
            window.pressed.push(this.id || this.className);

            return animate.apply(this, args);
        };
    });
    await answer(page);
    await answer(page, false);

    expect(await page.evaluate(() => window.pressed)).toEqual(['zk-value-cell', 'markCorrectBtn', 'zk-value-cell', 'markWrongBtn']);
});

const askQuestion = async (page, size, question, theme = 'light') => {
    await open(page, {
        size,
        theme,
        edit: (html) => {
            const at = html.indexOf('</script>', html.search(/window\.ZAKOVAT_GAME\s*=/)) + '</script>'.length;

            return `${html.slice(0, at)}<script nonce="">Object.assign(window.ZAKOVAT_GAME.questions[0], ${JSON.stringify(question).replace(/</g, '\\u003c')})</script>${html.slice(at)}`;
        },
    });
    await page.locator(CELL).first().click();
    await expect(page.locator('#revealAnswerBtn')).toBeVisible();
    await page.waitForTimeout(300);
};

const pictureQuestion = (caption, answer) => ({ type: 'image', content: '', imageUrl: PICTURE, caption, answer });

const showAnswer = async (page) => {
    await page.locator('#revealAnswerBtn').click();
    await expect(page.locator('#answerBlock')).toBeVisible();
    await page.waitForTimeout(100);
};

const questionCard = (page) => page.locator('#questionModal .zk-modal-card').evaluate((card) => {
    const height = (selector) => card.querySelector(selector)?.getBoundingClientRect().height ?? 0;

    return { hidden: card.scrollHeight - card.clientHeight, card: card.getBoundingClientRect().height, box: height('.zk-question-content'), picture: height('.zk-question-content img') };
});

const backdrop = (page) => page.locator('.zk-modal-actions-question').evaluate((row) => getComputedStyle(row, '::before').opacity);

const lineCount = (locator) => locator.evaluate((element) => {
    const range = document.createRange();
    range.selectNodeContents(element);
    const tops = [...range.getClientRects()].map(({ top }) => top).sort((a, b) => a - b);

    return tops.filter((top, index) => index === 0 || top - tops[index - 1] > 8).length;
});

for (const { size, caption, answer: letters } of QUESTION_SIZES) {
    test(`jeopardy shows a picture question and its verdict whole at ${size.join('x')}`, async ({ page }) => {
        const twoLines = pictureQuestion(LETTERS.slice(0, caption).trim(), LETTERS.slice(0, letters).trim());

        for (const [question, lines] of [[pictureQuestion(WALK.prompt, WALK.answer), 0], [twoLines, 2]]) {
            await askQuestion(page, size, question);
            const before = await questionCard(page);

            expect(before.hidden).toBeLessThanOrEqual(0);
            expect(before.picture).toBeGreaterThanOrEqual(160);

            for (const target of ['#modalQuestionContent img', '#modalCaption', '#revealAnswerBtn']) {
                expect(await free(page.locator(target)), target).toBe(true);
            }

            await showAnswer(page);
            const after = await questionCard(page);

            expect(after.hidden).toBeLessThanOrEqual(0);
            expect(Math.abs(after.picture - before.picture)).toBeLessThan(1);

            for (const target of ['#modalQuestionContent img', '#modalCaption', '#answerBlock', '#markCorrectBtn', '#markWrongBtn']) {
                expect(await free(page.locator(target)), target).toBe(true);
            }

            if (lines > 0) {
                expect(await lineCount(page.locator('#modalCaption'))).toBe(lines);
                expect(await lineCount(page.locator('#modalAnswerText'))).toBe(lines);
            }

            await page.unrouteAll();
        }
    });
}

test('jeopardy keeps the buttons in sight when the longest texts make the card scroll', async ({ page }) => {
    const long = LETTERS.slice(0, 255);

    for (const question of [pictureQuestion(long, long), { type: 'text', content: LETTERS.repeat(2).slice(0, 400), caption: '', answer: long }]) {
        await askQuestion(page, [360, 640], question);
        expect((await questionCard(page)).hidden).toBeGreaterThan(0);
        expect(await free(page.locator('#revealAnswerBtn'))).toBe(true);
        await showAnswer(page);
        expect(await free(page.locator('#markCorrectBtn'))).toBe(true);
        expect(await free(page.locator('#markWrongBtn'))).toBe(true);
        expect(await backdrop(page)).toBe('1');
        await page.locator('#questionModal .zk-modal-card').evaluate((card) => card.scrollTo(0, card.scrollHeight));
        expect(await page.evaluate(() => document.querySelector('#answerBlock').getBoundingClientRect().bottom <= document.querySelector('#markCorrectBtn').getBoundingClientRect().top)).toBe(true);
        await page.unrouteAll();
    }

    await askQuestion(page, [360, 640], pictureQuestion(WALK.prompt, WALK.answer));
    await showAnswer(page);
    expect(await backdrop(page)).toBe('0');
});

test('jeopardy leaves the question of a picture uncovered on a phone held sideways', async ({ page }) => {
    await askQuestion(page, [740, 360], pictureQuestion(WALK.prompt, WALK.answer));

    const firstLine = await page.locator('#modalCaption').evaluate((caption) => {
        const { left, right, top } = caption.getBoundingClientRect();

        return [0.3, 0.5, 0.7].every((share) => caption.contains(document.elementFromPoint(left + (right - left) * share, top + 12)));
    });

    expect(firstLine).toBe(true);
    await page.locator('#revealAnswerBtn').scrollIntoViewIfNeeded();
    expect(await free(page.locator('#revealAnswerBtn'))).toBe(true);
});

test('jeopardy lays a text question out as before', async ({ page }) => {
    for (const { size, box, card, answered } of [
        { size: [1440, 900], box: 300, card: 508, answered: 587 },
        { size: [1366, 641], box: 218, card: 423, answered: 502 },
        { size: [390, 844], box: 287, card: 513, answered: 582 },
    ]) {
        await askQuestion(page, size, { type: 'text', content: WALK.prompt, caption: '', answer: WALK.answer });
        const before = await questionCard(page);

        await showAnswer(page);
        const after = await questionCard(page);

        for (const [measured, expected] of [[before.box, box], [before.card, card], [after.box, box], [after.card, answered]]) {
            expect(Math.abs(measured - expected), size.join('x')).toBeLessThanOrEqual(2);
        }

        expect(await page.evaluate(() => Math.round(document.querySelector('#markCorrectBtn').getBoundingClientRect().top - document.querySelector('#answerBlock').getBoundingClientRect().bottom))).toBe(14);
        await page.unrouteAll();
    }
});

test('jeopardy keyboard focus follows reveal, scoring and the next open cell', async ({ page }) => {
    const { errors } = await open(page);
    const cells = page.locator('button.zk-value-cell');

    await cells.nth(0).focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#revealAnswerBtn')).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('#markCorrectBtn')).toBeFocused();
    await page.waitForTimeout(600);
    await page.keyboard.press('Enter');
    await expect(cells.nth(1)).toBeFocused();

    await page.keyboard.press('Enter');
    await expect(page.locator('#revealAnswerBtn')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(cells.nth(1)).toBeFocused();

    await cells.last().focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#revealAnswerBtn')).toBeFocused();
    await page.keyboard.press('Space');
    await page.keyboard.press('Tab');
    await expect(page.locator('#markWrongBtn')).toBeFocused();
    await page.waitForTimeout(600);
    await page.keyboard.press('Space');
    await expect(cells.nth(1)).toBeFocused();
    expect(errors).toEqual([]);
});

test('jeopardy scores nothing while Enter is held after revealing', async ({ page }) => {
    await open(page);

    await page.locator(CELL).first().focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#revealAnswerBtn')).toBeFocused();
    await page.keyboard.down('Enter');
    await expect(page.locator('#markCorrectBtn')).toBeFocused();
    await page.keyboard.down('Enter');
    await page.keyboard.down('Enter');
    await page.keyboard.up('Enter');

    await expect(page.locator('#questionModal')).toBeVisible();
    await expect(page.locator('#chipAnswered')).toHaveText('0');
    await expect(page.locator('.zk-team-score')).toHaveText(['0', '0']);
});

test('jeopardy scores nothing on a second Enter right after revealing', async ({ page }) => {
    await open(page);

    await page.locator(CELL).first().focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#revealAnswerBtn')).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('#markCorrectBtn')).toBeFocused();
    await page.waitForTimeout(50);
    await page.keyboard.press('Enter');

    await expect(page.locator('#questionModal')).toBeVisible();
    await expect(page.locator('#chipAnswered')).toHaveText('0');
    await expect(page.locator('.zk-team-score')).toHaveText(['0', '0']);

    await page.waitForTimeout(600);
    await page.keyboard.press('Enter');
    await expect(page.locator('#questionModal')).toBeHidden();
    await expect(page.locator('#chipAnswered')).toHaveText('1');
});

test('jeopardy scores nothing when the early Enter lands on the wrong button', async ({ page }) => {
    await open(page);

    await page.locator(CELL).first().focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#revealAnswerBtn')).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('#markCorrectBtn')).toBeFocused();
    await page.locator('#markWrongBtn').focus();
    await page.keyboard.press('Enter');

    await expect(page.locator('#questionModal')).toBeVisible();
    await expect(page.locator('#chipAnswered')).toHaveText('0');
    await expect(page.locator('.zk-team-score')).toHaveText(['0', '0']);

    await page.waitForTimeout(600);
    await page.keyboard.press('Enter');
    await expect(page.locator('#questionModal')).toBeHidden();
    await expect(page.locator('#chipAnswered')).toHaveText('1');
    await expect(page.locator('.zk-team-score')).toHaveText(['0', '0']);
});

test('jeopardy refuses a repeated Enter on a scoring button and allows a single one', async ({ page }) => {
    await open(page);

    await page.locator(CELL).first().focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#revealAnswerBtn')).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('#markCorrectBtn')).toBeFocused();

    const prevented = await page.evaluate(() => {
        const button = document.getElementById('markCorrectBtn');
        const dispatch = (repeat) => {
            const event = new KeyboardEvent('keydown', { key: 'Enter', repeat, bubbles: true, cancelable: true });
            button.dispatchEvent(event);
            return event.defaultPrevented;
        };
        return { held: dispatch(true), single: dispatch(false) };
    });

    expect(prevented.held).toBe(true);
    expect(prevented.single).toBe(false);
});
