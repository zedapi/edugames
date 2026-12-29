import { openGame } from './game-pages.mjs';

const PLAYER = 'Harness Player';
const RANKING = { rank: 1, username: PLAYER, level: 3, score: 20, time: 12 };

const PRESS_GUARD_MS = 300;

export const openFreeGame = async (page, { answer = {}, ...options }) => {
    await page.clock.install();
    await page.addInitScript((name) => {
        localStorage.setItem('edugames:free-games:player-name', name);
        localStorage.setItem('edugames:game:background-motion', 'off');
    }, PLAYER);

    return openGame(page, {
        ...options,
        answer: {
            '/rounds': { ok: true, round_token: 'round' },
            '/progress': { ok: true },
            '/analytics': { ok: true },
            '/bad-words': [],
            '/rankings': (request) => ({ ok: true, updated: true, rankings: [RANKING], personal_best: request.method() === 'POST' ? RANKING : null }),
            ...answer,
        },
    });
};

export const startRound = async (page) => {
    await page.locator('#ready-btn').click();
    await page.locator('.free-game-app[data-screen="play"]').waitFor();
};

export const pressColor = async (page, right) => {
    const { x, y } = await page.evaluate((wanted) => {
        const tiles = [...document.querySelectorAll('#color-board .color-tile')];
        const colour = (tile) => tile.style.getPropertyValue('--tile-color');
        const odd = tiles.find((tile) => tiles.filter((other) => colour(other) === colour(tile)).length === 1);
        const tile = wanted ? odd : tiles.find((other) => other !== odd);

        tile.scrollIntoView({ block: 'center', behavior: 'instant' });

        const { left, top, width, height } = tile.getBoundingClientRect();

        return { x: left + width / 2, y: top + height / 2 };
    }, right);
    await page.mouse.click(x, y);
};

export const tapColor = async (page, right) => {
    await page.clock.fastForward(1000);
    await pressColor(page, right);
};

export const memoryLevel = async (page) => {
    await page.locator('#prep-skip-btn').click();
    const count = await page.locator('#grid .card:not([data-val="0"])').count();

    for (let value = 1; value <= count; value += 1) {
        await page.locator(`#grid .card[data-val="${value}"]`).click();
        await page.clock.fastForward(1000);
    }
};

export const memoryMistake = async (page) => {
    await page.locator('#prep-skip-btn').click();
    await page.locator('#grid .card[data-val="0"]').first().click();
};

export const FLAG_QUESTIONS = 4;
export const FLAG_REVEAL_MS = 1600;

export const shortFlagRound = (html) => html
    .replace('questionCounts: [20,', `questionCounts: [${FLAG_QUESTIONS},`)
    .replace('name="flags-count" value="20"', `name="flags-count" value="${FLAG_QUESTIONS}"`);

export const tapFlag = async (page, right) => {
    const open = await page.waitForFunction((wanted) => {
        const options = [...document.querySelectorAll('.flag-option')];

        if (document.getElementById('flags-picture').dataset.state !== 'shown' || options.length !== 4 || options.some(({ disabled }) => disabled)) {
            return null;
        }

        const shown = document.getElementById('flag-image').getAttribute('src');
        const answer = window.__FREE_GAME_CONFIG__.dataset.find(({ image }) => image === shown).code;

        return options.map((option) => option.dataset.optionCode)
            .find((option) => (option === answer) === wanted);
    }, right);
    await page.locator(`.flag-option[data-option-code="${await open.jsonValue()}"]`).click();
};

export const flagRound = async (page, answers) => {
    await startRound(page);

    for (const [index, right] of answers.entries()) {
        if (index > 0) {
            await page.clock.fastForward(FLAG_REVEAL_MS);
        }

        await tapFlag(page, right);
    }
};

export const loseRound = {
    colors: async (page) => {
        await tapColor(page, true);
        await tapColor(page, true);
        await tapColor(page, false);
    },
    memory: async (page) => {
        await memoryLevel(page);
        await memoryMistake(page);
    },
};

export const awaitResult = async (page) => {
    await page.clock.fastForward(5000);
    await page.locator('#resultWindow').waitFor();
    await page.clock.fastForward(PRESS_GUARD_MS);
};

const setupOption = (page, name, value) => page.locator(`.setup-option:has(input[name="${name}"][value="${value}"])`);

export const chooseMatch = async (page, { players = 2, minutes = 1 } = {}) => {
    if (await page.locator('[data-setup-step="who"]').isVisible()) {
        await setupOption(page, 'mp-mode', 'together').click();
        await page.locator('[data-setup-next]').click();
        await page.locator('[data-setup-step="match"]').waitFor();
    }

    await setupOption(page, 'mp-count', players).click();
    await setupOption(page, 'mp-minutes', minutes).click();
};

export const startMatch = async (page, choice = {}) => {
    await chooseMatch(page, choice);
    await page.locator('#ready-btn').click();
    await page.locator('.match-panel').first().waitFor();
};

export const awaitMatchResult = async (page, { minutes = 1 } = {}) => {
    await page.clock.fastForward(minutes * 60_000 + 1000);
    await page.locator('#mpResultWindow').waitFor();
    await page.clock.fastForward(PRESS_GUARD_MS);
};
