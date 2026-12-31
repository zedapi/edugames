import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

/**
 * A grouping set projects the group name onto the right side of every pair, so several right cards
 * read the same and are interchangeable on the board, yet only the card holding the matching pair id
 * scored: an equally correct choice cost a move and the points of a wrong turn. The two identical
 * cards cannot be told apart from the markup — that is the finding — so the shuffle is seeded and
 * the case measures the whole board: four interchangeable cards must close it in four turns.
 */

const DECK = [1, 2, 3, 4].map((number) => ({
    id: `g${number}`,
    left: { type: 'text', value: `QA-LEFT-0${number}` },
    right: { type: 'text', value: 'QA-GROUP-A' },
}));

const MIXED = [
    { id: 'm1', left: { type: 'text', value: 'QA-LEFT-01' }, right: { type: 'text', value: 'QA-GROUP-A' } },
    { id: 'm2', left: { type: 'text', value: 'QA-LEFT-02' }, right: { type: 'text', value: 'QA-GROUP-B' } },
];

const SHARED = [
    ['ALPHA', 'XRAY'],
    ['ALPHA', 'YARD'],
    ['BRAVO', 'XRAY'],
    ['CHARLIE', 'ZULU'],
    ['DELTA', 'WHISKY'],
].map(([left, right], index) => ({
    id: `r${index + 1}`,
    left: { type: 'text', value: `QA-${left}` },
    right: { type: 'text', value: `QA-${right}` },
}));

const open = async (page, deck) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.addInitScript(([pairs, seed]) => {
        let value = seed;
        Math.random = () => (value = (value * 16807) % 2147483647) / 2147483647;

        let boot;

        Object.defineProperty(window, '__MATCH_PAIRS__', {
            get: () => boot,
            set: (value) => { boot = { ...value, pairs }; },
        });
        HTMLMediaElement.prototype.play = () => Promise.resolve();
    }, [deck, 20261231]);

    return openGame(page, { game: 'match-pairs', answer: { '/plays': { ok: true } } });
};

const card = (page, text) => page.locator('.mp-card', { hasText: text });
const openLabel = (page) => page.locator('.mp-card:not(.is-matched)', { hasText: 'QA-GROUP-A' });

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test('closes a board of interchangeable cards in one turn each', async ({ page }) => {
    await open(page, DECK);

    for (const number of [1, 2, 3, 4]) {
        await card(page, `QA-LEFT-0${number}`).click();
        await expect(card(page, `QA-LEFT-0${number}`)).toHaveClass(/is-flipped/);
        await openLabel(page).first().click();
        await expect(card(page, `QA-LEFT-0${number}`)).toHaveClass(/is-matched/);
    }

    await expect(page.locator('.mp-card:not(.is-matched)')).toHaveCount(0);
});

test('still refuses a card that reads differently', async ({ page }) => {
    await open(page, MIXED);

    await card(page, 'QA-LEFT-01').click();
    await card(page, 'QA-GROUP-B').click();
    await page.waitForTimeout(1400);

    await expect(card(page, 'QA-LEFT-01')).not.toHaveClass(/is-matched/);
    await expect(card(page, 'QA-GROUP-B')).not.toHaveClass(/is-matched/);
});

test('accepts a shared combination once and still closes the board', async ({ page }) => {
    await open(page, SHARED);

    const unmatched = (text) => page.locator('.mp-card:not(.is-matched)', { hasText: text }).first();
    const turn = async (left, right) => {
        await expect(page.locator('.mp-card.is-flipped:not(.is-matched)')).toHaveCount(0);
        await unmatched(left).click();
        await unmatched(right).click();
    };
    const matched = page.locator('.mp-card.is-matched');

    await turn('QA-ALPHA', 'QA-XRAY');
    await expect(matched).toHaveCount(2);

    await turn('QA-ALPHA', 'QA-XRAY');
    await expect(page.locator('.mp-card.is-mismatch')).toHaveCount(2);
    await expect(page.locator('.mp-card.is-flipped:not(.is-matched)')).toHaveCount(0);
    await expect(matched).toHaveCount(2);

    let closed = 2;

    for (const [left, right] of [['QA-ALPHA', 'QA-YARD'], ['QA-BRAVO', 'QA-XRAY'], ['QA-CHARLIE', 'QA-ZULU'], ['QA-DELTA', 'QA-WHISKY']]) {
        await turn(left, right);
        closed += 2;
        await expect(matched).toHaveCount(closed);
    }

    await expect(page.locator('.mp-card:not(.is-matched)')).toHaveCount(0);
    await expect(page.locator('#mpWinModal')).toBeVisible();
});
