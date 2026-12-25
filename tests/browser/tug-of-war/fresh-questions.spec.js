import { expect, test } from '@playwright/test';

const DEMO_URL = '/uz/games/tug-of-war/chemistry';

const list = (name) => Array.from({ length: 12 }, (_, index) => ({
    question: `${name} ${index + 1}`,
    h: 'x',
    options: ['a', 'b', 'c', 'd'],
}));

const fulfil = (route, name) => route.fulfill({ contentType: 'application/json', body: JSON.stringify(list(name)) });

async function stubQuestions(page, answers) {
    const requests = [];

    await page.route('**/questions', async (route) => {
        requests.push(route.request().url());
        await answers[Math.min(requests.length, answers.length) - 1](route);
    });

    return requests;
}

async function startRound(page) {
    for (let step = 0; step < 6; step++) {
        const next = page.locator('#setupNextBtn');
        if (!(await next.isVisible().catch(() => false))) break;
        await next.click();
        await page.waitForTimeout(200);
    }

    await page.locator('#startGameBtn').click();
    await expect(page.locator('#startScreen')).toBeHidden();
}

async function playFirstRound(page) {
    await page.goto(DEMO_URL, { waitUntil: 'domcontentloaded' });
    await startRound(page);
    await expect(page.locator('#leftProblemText')).toContainText('first');
    await expect(page.locator('#playAgainBtn')).toBeVisible({ timeout: 100_000 });
    await page.waitForTimeout(300);
}

async function replay(page) {
    await page.locator('#playAgainBtn').click();
    await expect(page.locator('#countdown')).toBeVisible();
    await expect(page.locator('#countdown')).toBeHidden();
}

test('loads once for the first round and once more for a replay', async ({ page }) => {
    const requests = await stubQuestions(page, [
        (route) => fulfil(route, 'first'),
        (route) => fulfil(route, 'second'),
    ]);

    await playFirstRound(page);
    expect(requests).toHaveLength(1);

    await replay(page);
    await expect(page.locator('#leftProblemText')).toContainText('second');
    expect(requests).toHaveLength(2);
});

test('starts the replay on the old list when the refresh fails', async ({ page }) => {
    const requests = await stubQuestions(page, [
        (route) => fulfil(route, 'first'),
        (route) => route.abort(),
    ]);

    await playFirstRound(page);
    await replay(page);

    await expect(page.locator('#leftProblemText')).toContainText('first');
    expect(requests).toHaveLength(2);
});

test('ignores a refresh that answers after the round is active', async ({ page }) => {
    let release;
    const gate = new Promise((resolve) => {
        release = resolve;
    });

    await stubQuestions(page, [
        (route) => fulfil(route, 'first'),
        async (route) => {
            await gate;
            await fulfil(route, 'late').catch(() => {});
        },
    ]);

    await playFirstRound(page);
    await replay(page);
    await expect(page.locator('#leftProblemText')).toContainText('first');

    release();
    await page.waitForTimeout(1000);

    await expect(page.locator('#leftProblemText')).toContainText('first');
    await expect(page.locator('#rightProblemText')).toContainText('first');
});
