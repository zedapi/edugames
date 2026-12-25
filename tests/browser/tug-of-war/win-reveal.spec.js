import { expect, test } from '@playwright/test';

// The sibling specs hold the win videos so long that reveal() never fires, so
// they cannot notice a reveal that stops happening. This spec lets the round
// end naturally (default time limit 60s, only the left keypad answers, so the
// right team can never tie above zero) and asserts the winner clip actually
// replaces the rope.

const DEMO_URL = '/uz/games/tug-of-war/chemistry';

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

async function playUntilGameOver(page, budgetMs) {
    const deadline = Date.now() + budgetMs;
    const isOver = () => page.evaluate(() => document.body.classList.contains('is-tug-game-over'));

    while (Date.now() < deadline && !(await isOver())) {
        const options = page.locator('#leftQuizKeypad .quiz-btn:not([disabled])');
        const count = await options.count();

        if (count === 0) {
            await page.waitForTimeout(300);
            continue;
        }

        await options.nth(Math.floor(Math.random() * count)).click({ timeout: 1500 }).catch(() => {});
        await page.waitForTimeout(700);
    }

    return isOver();
}

test('reveals the winner clip once the round is decided', async ({ page }) => {
    // The analytics goals ride along with this case rather than paying for a
    // second full round: `game_start` fires when round tracking opens and
    // `game_finish` when endGame settles the result.
    // An accessor, not an assignment: the page defines `edugamesGoal` itself and
    // that definition no-ops while analytics is disabled, as it is on this
    // harness. This records the call the game makes either way.
    await page.addInitScript(() => {
        window.__goals = [];
        let real = null;

        Object.defineProperty(window, 'edugamesGoal', {
            configurable: true,
            set(fn) { real = fn; },
            get() {
                return (goal, params) => {
                    window.__goals.push(goal);
                    real?.(goal, params);
                };
            },
        });
    });

    await openDemo(page);
    await startRound(page);

    expect(await playUntilGameOver(page, 120_000)).toBe(true);

    const arenaState = () => page.evaluate(() => {
        const read = (id) => {
            const video = document.getElementById(id);

            return video
                ? {
                    display: video.style.display || 'block',
                    readyState: video.readyState,
                    paused: video.paused,
                    currentTime: video.currentTime,
                }
                : null;
        };

        return {
            wrap: document.getElementById('win-video')?.style.display || 'none',
            blue: read('blueWinVideo'),
            red: read('redWinVideo'),
        };
    });

    await expect
        .poll(async () => {
            const state = await arenaState();
            const winner = [state.blue, state.red]
                .find((video) => video && video.display === 'block');

            return Boolean(
                winner
                && state.wrap === 'block'
                && winner.readyState >= 2
                && (!winner.paused || winner.currentTime > 0),
            );
        }, { timeout: 10_000, message: 'the winner video never became visible and playing' })
        .toBe(true);

    await expect(page.locator('#winnerDisplay')).toBeVisible();

    const film = () => page.evaluate(() => {
        const video = ['blueWinVideo', 'redWinVideo']
            .map((id) => document.getElementById(id))
            .find((node) => node.style.display === 'block');

        return { currentTime: video.currentTime, paused: video.paused };
    });
    const first = await film();
    await page.waitForTimeout(400);
    const second = await film();

    expect(second.paused).toBe(false);
    expect(second.currentTime).not.toBe(first.currentTime);

    expect(await page.evaluate(() => window.__goals)).toEqual(['game_start', 'game_finish']);
});
