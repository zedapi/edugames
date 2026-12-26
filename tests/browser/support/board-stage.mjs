import { expect } from '@playwright/test';
import { awaitResult, openFreeGame, startRound } from './free-game-round.mjs';

export const STAGE_SIZES = [
    [320, 568], [360, 640], [390, 664], [390, 844], [568, 320], [740, 360], [844, 390], [820, 1180], [1366, 641], [1504, 725], [1920, 953],
];

export const NEAR_SQUARE_SIZES = [[700, 640], [820, 780], [1024, 768], [768, 1024], [640, 480]];

export const LEAST_BOARD = {
    '320x568': 288, '360x640': 328, '390x664': 358, '390x844': 358, '568x320': 248, '740x360': 278, '844x390': 308,
    '820x1180': 760, '1366x641': 480, '1504x725': 561, '1920x953': 789,
};

export const freezeClock = async (page) => page.clock.pauseAt(await page.evaluate(() => Date.now() + 200));

const settleBoard = (page) => page.evaluate(() => Promise.allSettled(
    document.querySelector('.board-field').getAnimations({ subtree: true }).map(({ finished }) => finished),
));

const readFaults = (page) => page.evaluate(() => {
    const box = (node) => node.getBoundingClientRect();
    const shown = (node) => node.checkVisibility({ visibilityProperty: true, opacityProperty: true }) && box(node).width > 0;
    const all = (selector) => [...document.querySelectorAll(selector)].filter(shown);
    const meet = (a, b) => a.left < b.right - 0.5 && a.right > b.left + 0.5 && a.top < b.bottom - 0.5 && a.bottom > b.top + 0.5;
    const name = (node) => node.id || node.className;
    const shell = box(document.querySelector('.free-game-shell'));
    const board = box(document.querySelector('.board-field'));
    const cells = all('.board-field > *');
    const words = all('#status-text');
    const line = [...all('.game-line__track'), ...all('.game-line__time')];
    const buttons = [...all('.game-line__again'), ...all('.board-ready__btn')];
    const parts = [...cells, ...words, ...line, ...buttons];
    const covers = all('.view-home-btn, .view-settings-btn, #cookieConsentBanner');
    const faults = [];

    if (document.documentElement.scrollHeight > innerHeight || document.documentElement.scrollWidth > innerWidth) faults.push('the page scrolls');
    if (document.querySelector('.free-game-shell').scrollHeight > Math.ceil(shell.height)) faults.push('the stage scrolls');

    parts.forEach((part) => {
        const { left, right, top, bottom } = box(part);

        if (left < -0.5 || right > innerWidth + 0.5 || top < shell.top - 0.5 || bottom > Math.min(shell.bottom, innerHeight) + 0.5) faults.push(`cut: ${name(part)}`);
        covers.filter((cover) => meet(box(cover), box(part))).forEach((cover) => faults.push(`${name(part)} under ${name(cover)}`));
    });
    [...words, ...line, ...buttons].forEach((part, index, rest) => {
        if (meet(box(part), board)) faults.push(`${name(part)} on the board`);
        rest.slice(index + 1).filter((other) => meet(box(part), box(other))).forEach((other) => faults.push(`${name(part)} on ${name(other)}`));
    });
    [...words, ...buttons].forEach((part) => {
        if (part.scrollWidth > part.clientWidth + 1 && part.clientWidth > 0) faults.push(`words leave ${name(part)}`);
        if (parseFloat(getComputedStyle(part).fontSize) < 16) faults.push(`small words in ${name(part)}`);
    });
    buttons.filter((button) => Math.min(box(button).width, box(button).height) < 44).forEach((button) => faults.push(`small ${name(button)}`));

    const columns = new Set(cells.map((cell) => Math.round(box(cell).left))).size;
    const last = box(cells.at(-1));

    if (cells.length !== columns ** 2) faults.push(`${cells.length} cells in ${columns} columns`);
    if (Math.abs(last.right - board.right) > 1 || Math.abs(last.bottom - board.bottom) > 1) faults.push('the cells do not fill the board');
    if (cells.some((cell) => Math.abs(box(cell).width - box(cells[0]).width) > 0.5 || Math.abs(box(cell).height - box(cell).width) > 0.5)) faults.push('unequal cells');
    if (cells.some((cell) => Math.min(box(cell).width, box(cell).height) < 24)) faults.push('cells under 24 px');

    return faults;
});

export const boardFaults = async (page) => {
    await settleBoard(page);

    return readFaults(page);
};

export const boardSide = (page) => page.locator('.board-field').evaluate((node) => Math.round(node.getBoundingClientRect().width));

export const expectWholeBoard = async (page, state, sizes = [...STAGE_SIZES, ...NEAR_SQUARE_SIZES]) => {
    for (const [width, height] of sizes) {
        await page.setViewportSize({ width, height });
        expect(await boardFaults(page), `${state} at ${width}x${height}`).toEqual([]);
        expect(await boardSide(page), `the board of ${width}x${height}`).toBeGreaterThanOrEqual(LEAST_BOARD[`${width}x${height}`] ?? 0);
    }
};

export const contrast = (one, other) => {
    const light = (colour) => {
        const [r, g, b] = colour.match(/[\d.]+/g).slice(0, 3).map((part) => Number(part) / 255)
            .map((part) => (part <= 0.04045 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4));

        return 0.2126 * r + 0.7152 * g + 0.0722 * b;
    };
    const [dark, bright] = [light(one), light(other)].sort((a, b) => a - b);

    return (bright + 0.05) / (dark + 0.05);
};

export const refuseAgain = async (page, { game, lose }) => {
    let asked = 0;
    const rounds = () => {
        asked += 1;

        return asked === 1 ? { ok: true, round_token: 'round' } : { status: 503, body: {} };
    };
    await openFreeGame(page, { game, answer: { '/rounds': rounds } });
    await startRound(page);
    await lose();
    await awaitResult(page);
    await page.locator('#result-restart-btn').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#start-notice')).toBeVisible();
    await expect(page.locator('#resultWindow')).toBeHidden();
    await expect(page.locator('#ready-btn')).toBeEnabled();
    await expect(page.locator('#ready-btn')).toBeFocused();
};

export const focusedId = (page) => page.evaluate(() => document.activeElement.id);

export const focusRing = async (page, selector, back) => {
    await page.locator(selector).evaluate((node) => {
        node.focus({ focusVisible: true });
    });
    const { style, width, colour } = await page.locator(selector).evaluate((node) => {
        const { outlineStyle, outlineWidth, outlineColor } = getComputedStyle(node);

        return { style: outlineStyle, width: parseFloat(outlineWidth), colour: outlineColor };
    });

    expect(style).toBe('solid');
    expect(width).toBeGreaterThanOrEqual(2.9);
    expect(contrast(colour, back), `the ring of ${selector} on ${back}`).toBeGreaterThanOrEqual(3);
};

export const STAGE_BACK = { light: 'rgb(255, 255, 255)', dark: 'rgb(16, 24, 40)' };

export const crosses = (page) => page.locator('.board-field > *').evaluateAll((cells) => cells.map((cell) => {
    const { content, width, clipPath, backgroundColor } = getComputedStyle(cell, '::after');

    return { cell, width: parseFloat(width), colour: backgroundColor, drawn: content !== 'none' && clipPath.startsWith('polygon') };
}).filter(({ drawn }) => drawn).map(({ cell, width, colour }) => ({
    value: cell.dataset.val, right: cell.classList.contains('reveal'), part: width / cell.getBoundingClientRect().width, width, colour,
})));

const posted = (requests, end) => requests.filter(({ method, path }) => method === 'POST' && path.endsWith(end));

export const progressOf = (requests) => posted(requests, '/progress').map(({ body }) => JSON.parse(body));

export const sentAfterStart = (requests) => requests.filter((request) => ['/progress', '/rankings'].some((end) => posted([request], end).length))
    .map(({ path }) => path.split('/').at(-1));
