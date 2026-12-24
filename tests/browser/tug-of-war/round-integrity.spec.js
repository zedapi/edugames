import { expect, test } from '@playwright/test';

const DEMO_URL = '/uz/games/tug-of-war/chemistry';
const QUESTIONS_URL = `${DEMO_URL}/questions`;

async function watchPromptRewrites(page) {
    await page.addInitScript(() => {
        window.__promptRewrites = 0;

        const attach = () => {
            const target = document.getElementById('leftProblemText');
            if (!target) return false;

            new MutationObserver((records) => {
                window.__promptRewrites += records.length;
            }).observe(target, { childList: true, characterData: true, subtree: true });

            return true;
        };

        document.addEventListener('DOMContentLoaded', () => {
            if (!attach()) window.setTimeout(attach, 200);
        });
    });
}

async function enableDevtoolsGuard(page) {
    await page.addInitScript(() => {
        let config;

        Object.defineProperty(window, '__GAME_CONFIG__', {
            configurable: true,
            get: () => config,
            set: (next) => {
                config = next && typeof next === 'object' ? { ...next, securityEnabled: true } : next;
            },
        });
    });
}

async function openDemo(page) {
    await page.goto(DEMO_URL, { waitUntil: 'domcontentloaded' });
    await page.locator('#startScreen').waitFor();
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

test('replaces the answered question when a pause overlaps the post-answer delay', async ({ page }) => {
    await enableDevtoolsGuard(page);
    await watchPromptRewrites(page);
    await openDemo(page);
    await startRound(page);

    const options = page.locator('#leftQuizKeypad .quiz-btn:not([disabled])');
    await expect(options.first()).toBeVisible();

    const before = await page.evaluate(() => window.__promptRewrites);

    await options.first().click();
    await page.keyboard.press('F12');

    await expect(page.locator('#countdown')).toBeVisible();

    await page.waitForTimeout(4000);

    const after = await page.evaluate(() => window.__promptRewrites);

    expect(after, 'the answered question must be replaced before the side unlocks').toBeGreaterThan(before);
    expect(await page.evaluate(() => document.body.classList.contains('is-tug-game-over'))).toBe(false);
});


const key = (text) => (text || '').toLowerCase().replace(/[^a-z0-9]+/g, '');

// The payload carries each question's correct-answer hash and every rendered
// option carries its own, so a wrong option is picked, never guessed.
async function answerKeyByQuestion(received) {
    const response = await received;
    expect(response.ok()).toBe(true);

    const rows = await response.json();

    return Object.fromEntries(rows.filter((row) => row.h).map((row) => [key(row.question), row.h]));
}

async function answerLeftWrongly(page, answerKey) {
    const clicked = await page.evaluate(({ map }) => {
        const normalise = (text) => (text || '').toLowerCase().replace(/[^a-z0-9]+/g, '');
        const hash = map[normalise(document.getElementById('leftProblemText')?.textContent)];

        if (!hash) return 'question not in the payload';

        const target = [...document.querySelectorAll('#leftQuizKeypad .quiz-btn:not([disabled])')]
            .find((btn) => btn.dataset.answerHash !== hash);

        if (!target) return 'no wrong option on screen';

        target.click();

        return '';
    }, { map: answerKey });

    expect(clicked, 'a wrong option had to be clickable').toBe('');
    await page.waitForTimeout(1300);
}

const roundState = () => {
    const match = /-50%\s*([+-])\s*([\d.]+)px/.exec(
        document.getElementById('ropeContainer')?.style.transform || '',
    );

    return {
        ropeOffset: match ? Math.abs(parseFloat(match[2])) : 0,
        left: document.getElementById('leftScore')?.textContent?.trim(),
        right: document.getElementById('rightScore')?.textContent?.trim(),
        over: document.body.classList.contains('is-tug-game-over'),
    };
};

// The rope and the scoreboard are the same quantity - the difference in correct
// answers - so nothing a wrong answer does may separate them. Before this rule
// a wrong answer pushed the rope a third of a step the other way, and a team
// could be announced the winner while the score on screen showed it behind.
test('a wrong answer moves neither the rope nor the score', async ({ page }) => {
    const received = page.waitForResponse((response) => new URL(response.url()).pathname === QUESTIONS_URL);

    await openDemo(page);
    await startRound(page);
    await page.locator('#leftQuizKeypad .quiz-btn').first().waitFor({ timeout: 60_000 });

    const answerKey = await answerKeyByQuestion(received);

    for (let attempt = 1; attempt <= 4; attempt++) {
        await answerLeftWrongly(page, answerKey);

        const state = await page.evaluate(roundState);

        expect(state.ropeOffset, `after ${attempt} wrong answers the rope moved`).toBe(0);
        expect(state.left, `after ${attempt} wrong answers the left score moved`).toBe('0');
        expect(state.right, `after ${attempt} wrong answers the right score moved`).toBe('0');
        expect(state.over, `after ${attempt} wrong answers the round ended`).toBe(false);
    }
});


// A browser that keeps no session cookie answers every POST with 419, and the
// token refresh in between cannot help: the token the server issues dies with the
// session that issued it. Before this bound the loop ran until roundTtlMs - two
// hours of refused POSTs for a round the teacher is already playing.
test('stops the round-start retries once a refreshed token is refused twice', async ({ page }) => {
    const posts = [];

    await page.route('**/rounds*', async (route) => {
        if (route.request().method() !== 'POST') return route.fallback();

        posts.push(Date.now());

        await route.fulfill({
            status: 419,
            contentType: 'application/json',
            body: JSON.stringify({ message: 'CSRF token mismatch.' }),
        });
    });

    await openDemo(page);

    // 300 s, so the round outlasts the window: a finished round would hand the
    // result to the outbox, whose own retries post to this same URL.
    await page.locator('.time-btn[data-time="300"]').click();
    await startRound(page);
    await page.locator('#leftQuizKeypad .quiz-btn').first().waitFor({ timeout: 60_000 });
    await page.waitForTimeout(80_000);

    expect(posts.length, 'the loop has to attempt at all').toBeGreaterThan(0);

    // The refused attempts all land inside the first seconds. The old loop reset
    // its refresh flag after every wait, so its next pair arrived on the
    // delays[3] step - 60 s +/- 25 %, inside this window.
    const late = posts.filter((at) => at - posts[0] > 25_000);

    expect(late, 'no POST after the loop gave up').toEqual([]);
    expect(await page.evaluate(() => document.body.classList.contains('is-tug-game-over'))).toBe(false);
});
