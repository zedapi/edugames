import { expect, test } from '@playwright/test';

const HUB_URL = '/uz/games/jeopardy';
const SET_URL = /\/games\/[0-9a-f-]{36}$/i;
const PLAY_URL = /\/games\/jeopardy\/[0-9a-f-]{36}$/i;
const AUDIO_REQUEST = /\.(mp3|wav)(\?|$)/i;

const fileName = (url) => url.split('/').pop().split('?')[0];

const hrefsMatching = (page, selector, pattern) => page.locator(selector).evaluateAll(
    (nodes, source) => nodes
        .map((node) => node.getAttribute('href') || '')
        .filter((href) => new RegExp(source, 'i').test(href.split('?')[0])),
    pattern.source,
);

async function findPlayableBoard(page) {
    await page.goto(HUB_URL, { waitUntil: 'domcontentloaded' });

    const cards = await hrefsMatching(page, 'a[href*="/games/"]', SET_URL);

    for (const card of cards.slice(0, 6)) {
        await page.goto(card, { waitUntil: 'domcontentloaded' });
        const [play] = await hrefsMatching(page, 'a[href*="/games/jeopardy/"]', PLAY_URL);
        if (!play) continue;

        await page.goto(play, { waitUntil: 'domcontentloaded' });
        const playable = await page.locator('#questionGrid .zk-value-cell:not([disabled])').count();
        if (playable > 0) return play;
    }

    return '';
}

test('warms the board clips only when the first question opens', async ({ page }) => {
    const boardUrl = await findPlayableBoard(page);
    test.skip(boardUrl === '', 'no public jeopardy set with a playable board exists in this database');

    const audioRequests = [];
    page.on('request', (request) => {
        const url = request.url();
        if (AUDIO_REQUEST.test(url.split('#')[0])) audioRequests.push(url);
    });

    await page.goto(boardUrl, { waitUntil: 'domcontentloaded' });
    await page.locator('#questionGrid .zk-value-cell').first().waitFor();
    await page.waitForTimeout(3_000);

    const beforeGesture = [...new Set(audioRequests.map(fileName))].sort();

    expect(
        beforeGesture.filter((file) => file !== 'intro.mp3'),
        'only the intro jingle may load before the board is used',
    ).toEqual([]);

    const cold = await page.evaluate(() => [...document.querySelectorAll('audio')]
        .map((element) => element.preload)
        .filter((preload) => preload === 'auto'));
    expect(cold, 'no clip in the markup may preload').toEqual([]);

    await page.locator('#questionGrid .zk-value-cell:not([disabled])').first().click();
    await expect(page.locator('#questionModal')).toBeVisible();
    await page.waitForTimeout(3_000);

    const afterGesture = [...new Set(audioRequests.map(fileName))].sort();

    expect(afterGesture, 'opening a question warms the clip the modal plays').toContain('join.mp3');
    expect(afterGesture.length).toBeGreaterThan(beforeGesture.length);
    expect(
        afterGesture.filter((file) => file.endsWith('.wav')),
        'join.wav is retired',
    ).toEqual([]);
});
