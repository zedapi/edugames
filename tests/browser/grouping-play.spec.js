import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

const ORIGIN = 'https://grouping-harness.test';
const CONSENT_KEY = 'edugames:cookie-consent';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2', '.woff': 'font/woff', '.mp3': 'audio/mpeg' };
const FIXTURE = JSON.parse(readFileSync(new URL('./support/grouping-play.fixture.json', import.meta.url), 'utf8'));
const payloadOf = (board) => JSON.parse(FIXTURE.boards[board].match(/data-game-payload>(.*?)<\/script>/s)[1]);
const TEXT = {
    uz: {
        start: 'Kartani tanlang, keyin guruhni bosing.',
        selected: 'Karta tanlandi. Endi guruhni bosing.',
        assign_all: 'Tekshirish uchun barcha kartalarni guruhlarga joylashtiring.',
        ready_check: 'Barcha kartalar joylashtirildi. Endi javoblarni tekshiring.',
        wrong: "Qizil kartalarni boshqa guruhga o'tkazing.",
        right: "Barcha javoblar to'g'ri.",
        check_unavailable: "Hozir tekshirib bo'lmadi. Birozdan keyin qayta urining.",
        request_failed: 'Javob kelmadi. Internetni tekshirib, qayta urining.',
        check_stale: 'Sahifa eskirgan. Uni yangilang.',
    },
    ru: {
        check_unavailable: 'Сейчас проверить не удалось. Повторите чуть позже.',
        request_failed: 'Ответ не пришёл. Проверьте интернет и повторите.',
        check_stale: 'Страница устарела. Обновите её.',
    },
};

const withPayload = (name, change, base = 'uz') => {
    FIXTURE.boards[name] = FIXTURE.boards[base].replace(/(data-game-payload>)(.*?)(<\/script>)/s, (match, open, json, close) => {
        const payload = JSON.parse(json);
        change(payload);

        return open + JSON.stringify(payload).replaceAll('<', '\\u003C') + close;
    });

    return name;
};

const html = (board) => `<!doctype html><html lang="${board.slice(0, 2)}" class="h-full"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, interactive-widget=resizes-content">
<meta name="csrf-token" content="harness">
<title>grouping board harness</title>
${viteTags(FIXTURE.entries)}
</head><body>${FIXTURE.boards[board]}</body></html>`;

const serve = (board) => (route) => {
    const url = new URL(route.request().url());

    if (url.origin !== ORIGIN) {
        return route.abort();
    }

    if (url.pathname === '/') {
        return route.fulfill({ status: 200, contentType: 'text/html', body: html(board) });
    }

    const file = url.pathname.startsWith('/build/')
        ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
        : path.join(ROOT, 'public', url.pathname);

    if (existsSync(file) && statSync(file).isFile()) {
        return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) });
    }

    return route.fulfill({ status: 404, body: '' });
};

const frames = (page) => page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));

async function open(page, board, { notice = true } = {}) {
    await page.context().route('**/*', serve(board));

    if (!notice) {
        await page.addInitScript((key) => {
            window.localStorage.setItem(key, JSON.stringify({ version: '9999-12-31', analytics: false, decidedAt: new Date(0).toISOString() }));
        }, CONSENT_KEY);
    }

    await page.goto(`${ORIGIN}/`);

    if (board !== 'uz_empty') {
        await expect(page.locator('.gg-card').first()).toBeAttached();
    }

    await expect(page.locator('#cookieConsentBanner')).toBeVisible({ visible: notice });
    await page.evaluate(() => document.fonts.ready);
    await frames(page);
}

const cards = (page) => page.locator('.gg-card:not(.gg-drag-ghost)');
const card = (page, id) => page.locator(`.gg-card[data-element-id="${id}"]`);
const poolCards = (page) => page.locator('[data-card-pool] .gg-card');
const panel = (page, index) => page.locator(`.gg-group[data-group-key="group-${index}"]`);
const panelTarget = (page, index) => panel(page, index).locator('.gg-group__target');
const tile = (page, index) => page.locator(`.gg-tile[data-group-key="group-${index}"]`);
const note = (page) => page.locator('[data-note-text]');
const check = (page) => page.locator('[data-check]');
const resultWindow = (page) => page.locator('#resultWindow');
const toSet = (page) => page.locator('#resultWindow a.game-result__action');

const reachable = (locator) => locator.evaluateAll((nodes) => nodes.filter((node) => {
    const box = node.getBoundingClientRect();

    if (box.width === 0 || box.left < 0 || box.top < 0 || box.right > innerWidth + 0.5 || box.bottom > innerHeight + 0.5) return false;

    for (let parent = node.parentElement; parent && parent !== document.body; parent = parent.parentElement) {
        if (getComputedStyle(parent).overflowY === 'visible') continue;

        const clip = parent.getBoundingClientRect();

        if (box.top < clip.top - 0.5 || box.bottom > clip.bottom + 0.5) return false;
    }

    return node.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2));
}).length);

const covered = (page) => page.evaluate(() => {
    const covers = '.gg-actions, .view-controls, #cookieConsentBanner';

    return [...document.querySelectorAll('.gg-card, .gg-tile, .gg-group__target, .gg-check, .gg-return')].flatMap((node) => {
        const box = node.getBoundingClientRect();
        const x = box.left + box.width / 2;
        const y = box.top + box.height / 2;

        if (box.width === 0 || x < 0 || y < 0 || x > innerWidth || y > innerHeight) return [];

        for (let parent = node.parentElement; parent && parent !== document.body; parent = parent.parentElement) {
            if (getComputedStyle(parent).overflowY === 'visible') continue;

            const clip = parent.getBoundingClientRect();

            if (y < clip.top || y > clip.bottom) return [];
        }

        const hit = document.elementFromPoint(x, y);
        const cover = hit?.closest(covers);

        return !cover || node.contains(hit) || cover.contains(node) && !hit.closest('.view-controls, #cookieConsentBanner')
            ? []
            : [`${node.className} "${node.textContent.trim().slice(0, 24)}" under ${cover.className || cover.id}`];
    });
});

const underCluster = (page) => page.evaluate(() => {
    const buttons = [...document.querySelectorAll('.view-controls button')].map((node) => node.getBoundingClientRect()).filter((box) => box.width > 0);

    return [...document.querySelectorAll('.gg-note, .gg-check, .gg-return')].filter((node) => {
        const box = node.getBoundingClientRect();

        return buttons.some((button) => Math.min(button.right, box.right) - Math.max(button.left, box.left) > 0.5
            && Math.min(button.bottom, box.bottom) - Math.max(button.top, box.top) > 0.5);
    }).map((node) => node.className);
});

const scrollAll = (page, end) => page.evaluate((toEnd) => {
    document.querySelectorAll('.gg-stage, .gg-bar, .gg-pool, .gg-groups').forEach((node) => {
        node.scrollTop = toEnd ? node.scrollHeight : 0;
    });
}, end);

const stubCheck = async (page, reply) => {
    const requests = [];

    await page.route('**/check', (route) => {
        const body = route.request().postDataJSON();
        requests.push({ method: route.request().method(), body });

        return reply(route, body);
    });

    return requests;
};

const graded = (isCorrect) => (route, body) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({ data: { results: body.placements.map(({ element_id: id }) => ({ element_id: id, correct: isCorrect(id) })) } }),
});

async function placeAll(page, { touch = false } = {}) {
    const stacked = await page.locator('.gg-bar').isVisible();
    const ids = await poolCards(page).evaluateAll((nodes) => nodes.map((node) => node.dataset.elementId));

    for (const [index, id] of ids.entries()) {
        const target = page.locator(stacked ? '.gg-tile' : '.gg-group__target').nth(index % 2);

        if (touch) {
            await card(page, id).tap();
            await target.tap();
        } else {
            await card(page, id).click();
            await target.click();
        }
    }

    await expect(poolCards(page)).toHaveCount(0);

    return ids;
}

const clickAt = async (page, locator) => {
    const box = await locator.boundingBox();
    await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
};

const centre = async (locator) => {
    const box = await locator.boundingBox();

    return { x: box.x + box.width / 2, y: box.y + box.height / 2 };
};

const finger = async (page) => {
    const client = await page.context().newCDPSession(page);
    const send = (type, point) => client.send('Input.dispatchTouchEvent', { type, touchPoints: point ? [point] : [] });

    return {
        down: (point) => send('touchStart', point),
        move: async (from, to, steps = 8) => {
            for (let step = 1; step <= steps; step += 1) {
                await send('touchMove', { x: from.x + ((to.x - from.x) * step) / steps, y: from.y + ((to.y - from.y) * step) / steps });
            }
        },
        up: () => send('touchEnd'),
    };
};

const SCREENS = [
    [320, 568, 4],
    [390, 844, 9],
    [667, 375, 2],
    [844, 390, 6],
    [768, 1024, 26],
    [1024, 768, 20],
    [1366, 641, 20],
    [1440, 900, 26],
];

test('the first screenful holds both groups and enough cards with the notice standing', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 568 });
    await open(page, 'uz');

    for (const [width, height, minimum] of SCREENS) {
        await page.setViewportSize({ width, height });
        await scrollAll(page, false);
        await frames(page);

        await expect.poll(() => reachable(page.locator('.gg-tile, .gg-group__target').filter({ visible: true })), { message: `${width}x${height} groups` }).toBe(2);
        await expect.poll(() => reachable(poolCards(page)), { message: `${width}x${height} cards` }).toBeGreaterThanOrEqual(minimum);
    }
});

test('with the notice closed every card fits a laptop without a pool scroll', async ({ page }) => {
    await page.setViewportSize({ width: 1024, height: 768 });
    await open(page, 'uz', { notice: false });

    for (const [width, height] of [[1024, 768], [1366, 641]]) {
        await page.setViewportSize({ width, height });
        await frames(page);

        await expect.poll(() => reachable(poolCards(page)), { message: `${width}x${height}` }).toBe(26);
        expect(await page.locator('.gg-pool').evaluate((node) => node.scrollHeight - node.clientHeight), `${width}x${height}`).toBeLessThanOrEqual(1);
    }

    await page.setViewportSize({ width: 568, height: 320 });
    await frames(page);
    await expect.poll(() => reachable(poolCards(page))).toBeGreaterThanOrEqual(2);
});

test('the action row, the cluster and the notice cover nothing at either end of any scroller', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 568 });
    await open(page, 'uz');
    const placed = await poolCards(page).first().getAttribute('data-element-id');
    await card(page, placed).click();
    await tile(page, 0).click();
    await card(page, placed).click();
    await expect(page.locator('[data-return-selected]')).toBeVisible();

    for (const [width, height] of [[320, 568], [390, 844], [844, 390], [1366, 641]]) {
        await page.setViewportSize({ width, height });
        await frames(page);

        for (const end of [false, true]) {
            await scrollAll(page, end);
            expect(await covered(page), `${width}x${height} ${end ? 'end' : 'start'}`).toEqual([]);
        }

        expect(await reachable(page.locator('.gg-check, .gg-return')), `${width}x${height} actions`).toBe(2);
        expect(await underCluster(page), `${width}x${height} cluster`).toEqual([]);
    }
});

async function placeAndReturn(page, target, press) {
    const [first, second] = await poolCards(page).evaluateAll((nodes) => nodes.slice(0, 2).map((node) => node.dataset.elementId));
    const counts = page.locator('[data-group-key="group-0"] [data-group-count]');

    await expect(note(page)).toHaveText(TEXT.uz.start);
    await press(card(page, first));
    await expect(note(page)).toHaveText(TEXT.uz.selected);
    await press(target);
    await expect(panel(page, 0).locator(`[data-element-id="${first}"]`)).toBeVisible();
    await expect(counts).toHaveText(['1', '1']);
    await expect(note(page)).toHaveText(TEXT.uz.start);

    await press(card(page, second));
    await press(card(page, first));
    await expect(panel(page, 0).locator(`[data-element-id="${first}"]`)).toHaveAttribute('aria-pressed', 'true');
    await expect(card(page, second)).toHaveAttribute('aria-pressed', 'false');
    await expect(poolCards(page).and(card(page, second))).toHaveCount(1);
    await expect(counts).toHaveText(['1', '1']);

    await press(page.locator('[data-return-selected]'));
    await expect(poolCards(page).and(card(page, first))).toHaveCount(1);
    await expect(card(page, first)).toBeFocused();
    await expect(counts).toHaveText(['0', '0']);
    await expect(page.locator('[data-return-selected]')).toBeHidden();
}

test.describe('a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

    test('a tapped card goes to a tapped bar tile and comes back', async ({ page }) => {
        await open(page, 'uz');
        await placeAndReturn(page, tile(page, 0), (locator) => locator.tap());
    });

    test('a swipe that starts on a card scrolls the stage and places nothing', async ({ page }) => {
        await open(page, 'uz');
        await expect(page.locator('.gg-stage')).toHaveAttribute('data-scrolls', '');
        const touch = await finger(page);
        const from = await centre(poolCards(page).nth(4));

        await touch.down(from);
        await touch.move(from, { x: from.x, y: from.y - 250 });
        await touch.up();

        await expect.poll(() => page.locator('.gg-stage').evaluate((node) => node.scrollTop)).toBeGreaterThan(50);
        await expect(poolCards(page)).toHaveCount(26);
        await expect(page.locator('.gg-card[aria-pressed="true"]')).toHaveCount(0);
    });

    test('a card held still near the lower edge does not scroll the stage and is selected on release', async ({ page }) => {
        await open(page, 'uz');
        const stage = page.locator('.gg-stage');
        await expect(stage).toHaveAttribute('data-scrolls', '');
        const id = await stage.evaluate((node) => {
            const bottom = node.getBoundingClientRect().bottom - 30;
            const middle = (item) => item.getBoundingClientRect().top + item.getBoundingClientRect().height / 2;
            const item = [...node.querySelectorAll('[data-card-pool] .gg-card')].find((candidate) => middle(candidate) >= bottom);
            node.scrollTop = middle(item) - bottom;

            return item.dataset.elementId;
        });
        await frames(page);
        const from = await centre(card(page, id));
        const state = await stage.evaluate((node) => ({ top: node.scrollTop, room: node.scrollHeight - node.clientHeight - node.scrollTop, edge: node.getBoundingClientRect().bottom }));
        expect(state.edge - from.y).toBeLessThanOrEqual(60);
        expect(state.room).toBeGreaterThan(50);

        const touch = await finger(page);
        await touch.down(from);
        await expect(page.locator('.gg-drag-ghost')).toBeVisible();
        await page.waitForTimeout(700);
        expect(await stage.evaluate((node) => node.scrollTop)).toBe(state.top);
        await touch.up();

        await expect(card(page, id)).toHaveAttribute('aria-pressed', 'true');
        expect(await stage.evaluate((node) => node.scrollTop)).toBe(state.top);
    });

    test('a held card drags to a bar tile', async ({ page }) => {
        await open(page, 'uz');
        await expect(page.locator('.gg-stage')).toHaveAttribute('data-scrolls', '');
        const touch = await finger(page);
        const id = await poolCards(page).first().getAttribute('data-element-id');
        const from = await centre(card(page, id));

        await touch.down(from);
        await expect(page.locator('.gg-drag-ghost')).toBeVisible();
        await touch.move(from, await centre(tile(page, 0)));
        await touch.up();

        await expect(panel(page, 0).locator(`[data-element-id="${id}"]`)).toBeAttached();
        await expect(tile(page, 0).locator('[data-group-count]')).toHaveText('1');
        await expect(page.locator('.gg-drag-ghost')).toHaveCount(0);
        expect(await page.locator('.gg-stage').evaluate((node) => node.scrollTop)).toBe(0);
    });
});

test.describe('a touch board', () => {
    test.use({ viewport: { width: 1440, height: 900 }, hasTouch: true });

    test('a sideways drag from the pool to a panel places the card', async ({ page }) => {
        await open(page, 'uz');
        const id = await poolCards(page).first().getAttribute('data-element-id');
        const from = await centre(card(page, id));
        const box = await panel(page, 0).boundingBox();
        const touch = await finger(page);

        await touch.down(from);
        await touch.move(from, { x: box.x + box.width / 2, y: from.y });
        await touch.up();

        await expect(panel(page, 0).locator(`[data-element-id="${id}"]`)).toBeVisible();
        await expect(panel(page, 0).locator('[data-group-count]')).toHaveText('1');
    });
});

test.describe('a computer', () => {
    test.use({ viewport: { width: 1440, height: 900 } });

    test('a clicked card goes to a clicked panel and comes back', async ({ page }) => {
        await open(page, 'uz');
        await placeAndReturn(page, panelTarget(page, 0), (locator) => locator.click());
    });

    test('an early check sends nothing and the ready check is the one solid button that sends once', async ({ page }) => {
        const requests = await stubCheck(page, graded(() => false));
        await open(page, 'uz');
        const solid = () => page.locator('.grouping-game').evaluate((root) => {
            const probe = document.createElement('span');
            probe.style.background = 'var(--color-brand-500)';
            root.append(probe);
            const brand = getComputedStyle(probe).backgroundColor;
            probe.remove();

            return [...root.querySelectorAll('button, a, [role="button"]')]
                .filter((node) => node.getClientRects().length > 0 && getComputedStyle(node).backgroundColor === brand)
                .map((node) => node.className);
        });

        await clickAt(page, check(page));
        await expect(note(page)).toHaveText(TEXT.uz.assign_all);
        expect(await solid()).toEqual([]);
        expect(requests).toHaveLength(0);

        const ids = await placeAll(page);
        await expect(page.locator('.gg-pool')).toBeHidden();
        expect(await solid()).toEqual(['gg-check']);
        await check(page).click();
        await expect(note(page)).toHaveText(TEXT.uz.wrong);

        expect(requests).toHaveLength(1);
        expect(requests[0].method).toBe('POST');
        expect(Object.keys(requests[0].body)).toEqual(['placements']);
        expect(requests[0].body.placements.map((item) => item.element_id).sort()).toEqual(ids.map(Number).sort());
        expect(new Set(requests[0].body.placements.map((item) => Object.keys(item).sort().join()))).toEqual(new Set(['element_id,group_key']));
    });

    test('a moved card loses its mark while the other red cards and the line stay', async ({ page }) => {
        await stubCheck(page, graded((id) => id % 2 === 0));
        await open(page, 'uz');
        const ids = await placeAll(page);
        await check(page).click();
        await expect(note(page)).toHaveText(TEXT.uz.wrong);

        const wrong = ids.map(Number).filter((id) => id % 2 === 1).sort();
        const marked = () => page.locator('.gg-card.is-incorrect').evaluateAll((nodes) => nodes.map((node) => Number(node.dataset.elementId)).sort());
        const move = async (id) => {
            const from = await card(page, id).evaluate((node) => node.closest('.gg-group').dataset.groupKey);
            await card(page, id).click();
            await panelTarget(page, from === 'group-0' ? 1 : 0).click();
        };
        expect(await marked()).toEqual(wrong);
        await expect(page.locator('.gg-card.is-incorrect .gg-card__status svg')).toHaveCount(wrong.length);

        const [first, ...rest] = wrong;
        await move(first);
        expect(await marked()).toEqual(rest);
        await expect(card(page, first).locator('.gg-card__status svg')).toHaveCount(0);
        await expect(page.locator('.gg-card.is-correct')).toHaveCount(ids.length - wrong.length);
        await expect(note(page)).toHaveText(TEXT.uz.wrong);

        for (const id of rest) await move(id);

        await expect(page.locator('.gg-card.is-incorrect')).toHaveCount(0);
        await expect(note(page)).toHaveText(TEXT.uz.ready_check);
    });

    test('a dragged red card stays under the pointer without shaking', async ({ page }) => {
        let red;
        await stubCheck(page, graded((id) => id !== red));
        await open(page, 'uz');
        red = Number((await placeAll(page))[0]);
        await check(page).click();
        await expect(card(page, red)).toHaveClass(/is-incorrect/);

        const from = await centre(card(page, red));
        const to = { x: from.x - 220, y: from.y + 60 };
        await page.mouse.move(from.x, from.y);
        await page.mouse.down();
        await page.mouse.move(to.x, to.y, { steps: 4 });

        const ghost = page.locator('.gg-drag-ghost');
        await expect(ghost).toBeVisible();
        expect(await ghost.evaluate((node) => getComputedStyle(node).animationName)).toBe('none');
        await expect.poll(async () => {
            const at = await centre(ghost);

            return Math.max(Math.abs(at.x - to.x), Math.abs(at.y - to.y));
        }, { timeout: 1000 }).toBeLessThanOrEqual(4);
        await page.mouse.up();
    });

    test('a check with a placed card still selected reads wrong and keeps nothing selected', async ({ page }) => {
        await stubCheck(page, graded((id) => id % 2 === 0));
        await open(page, 'uz');
        const [first] = await placeAll(page);
        await card(page, first).click();
        await expect(note(page)).toHaveText(TEXT.uz.selected);
        await check(page).click();

        await expect(note(page)).toHaveText(TEXT.uz.wrong);
        await expect(page.locator('.gg-card[aria-pressed="true"]')).toHaveCount(0);
    });

    for (const [status, key] of [[419, 'check_stale'], [422, 'check_stale'], [404, 'check_stale'], [429, 'check_unavailable'], [500, 'check_unavailable'], [null, 'request_failed']]) {
        test(`a check answered ${status ?? 'with nothing'} reads ${key}`, async ({ page }) => {
            await stubCheck(page, (route) => (status === null ? route.abort() : route.fulfill({ status, contentType: 'application/json', body: '{}' })));
            await open(page, 'uz');
            await placeAll(page);
            await check(page).click();

            await expect(note(page)).toHaveText(TEXT.uz[key]);
        });
    }

    test('an accepted answer that is not JSON reads check_unavailable', async ({ page }) => {
        await stubCheck(page, (route) => route.fulfill({ status: 200, contentType: 'text/html', body: '<p>ok</p>' }));
        await open(page, 'uz');
        await placeAll(page);
        await check(page).click();

        await expect(note(page)).toHaveText(TEXT.uz.check_unavailable);
    });

    test('playing again by keyboard leaves focus on a card in the pool', async ({ page }) => {
        await stubCheck(page, graded(() => true));
        await open(page, 'uz');
        await placeAll(page);
        await check(page).click();
        const again = page.locator('[data-play-again]');
        await expect(again).toBeVisible();
        await page.waitForTimeout(300);
        await again.focus();
        await page.keyboard.press('Enter');

        await expect(poolCards(page)).toHaveCount(26);
        await expect(page.locator('[data-card-pool] .gg-card:focus')).toHaveCount(1);
    });
});

for (const [width, height, touch] of [[390, 844, true], [1366, 641, false]]) {
    test.describe(`the only red card at ${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: touch, isMobile: touch });

        test('is brought into sight by the check', async ({ page }) => {
            let red;
            await stubCheck(page, graded((id) => id !== red));
            await open(page, 'uz');
            red = Number((await placeAll(page, { touch })).at(-1));
            await scrollAll(page, false);
            expect(await reachable(card(page, red))).toBe(0);

            if (touch) await check(page).tap();
            else await check(page).click();

            await expect(card(page, red)).toHaveClass(/is-incorrect/);
            await expect.poll(() => reachable(card(page, red))).toBe(1);

            if (touch) {
                const bar = await page.locator('.gg-bar').boundingBox();
                expect((await card(page, red).boundingBox()).y).toBeGreaterThanOrEqual(bar.y + bar.height - 0.5);
            }
        });
    });
}

for (const [board, width, height, touch] of [['uz', 390, 844, true], ['ru', 1440, 900, false]]) {
    test.describe(`a refused check at ${width}x${height} (${board})`, () => {
        test.use({ viewport: { width, height }, hasTouch: touch, isMobile: touch });

        test('a server error and a lost connection each show their own line in sight', async ({ page }) => {
            let answer = (route) => route.fulfill({ status: 503, body: '' });
            await stubCheck(page, (route) => answer(route));
            await open(page, board);
            await placeAll(page, { touch });

            for (const key of ['check_unavailable', 'request_failed']) {
                if (key === 'request_failed') answer = (route) => route.abort();

                if (touch) await check(page).tap();
                else await check(page).click();

                await expect(note(page)).toHaveText(TEXT[board][key]);
                await expect(note(page)).toBeInViewport({ ratio: 1 });
                expect(await reachable(page.locator('.gg-note'))).toBe(1);
                await expect(page.locator('.gg-card.is-incorrect, .gg-card.is-correct')).toHaveCount(0);
            }
        });
    });
}

test('a solved board opens the shared window and Escape leaves it solved with play again on the main button', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await stubCheck(page, graded(() => true));
    await open(page, 'uz', { notice: false });
    await placeAll(page);
    await check(page).click();

    const dialog = resultWindow(page);
    const { labels } = payloadOf('uz');
    await expect(dialog).toBeVisible();
    await expect(dialog).toHaveAttribute('data-tone', 'won');
    await expect(dialog.locator('[data-result-eyebrow]')).toHaveText('O\'yin tugadi');
    await expect(dialog.locator('[data-result-title]')).toHaveText(labels.complete_title);
    await expect(dialog.locator('[data-result-message]')).toHaveText(labels.complete_text);
    await expect(dialog.locator('[data-result-total], [data-result-facts], .game-result__trophy')).toHaveCount(0);
    await expect(page.locator('.game-result__confetti span')).toHaveCount(36);
    await expect(page.locator('[data-play-again]')).toBeFocused();
    expect(await toSet(page).getAttribute('href')).toMatch(/^\/uz\/games\/[0-9a-f-]{36}$/);

    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(note(page)).toHaveText(TEXT.uz.right);
    await expect(poolCards(page)).toHaveCount(0);
    await expect(check(page)).toHaveText(labels.again);
    await expect(check(page)).toBeFocused();
});

test('every action of the window is whole and free at four sizes in five languages', async ({ page }) => {
    await stubCheck(page, graded(() => true));

    for (const language of ['uz', 'ru', 'en', 'de', 'es']) {
        await page.setViewportSize({ width: 1366, height: 768 });
        await open(page, withPayload(`${language}_few`, (payload) => { payload.elements.length = 2; }, language), { notice: false });
        await placeAll(page);
        await check(page).click();
        await expect(resultWindow(page)).toBeVisible();

        for (const [width, height] of [[320, 568], [390, 844], [740, 360], [1366, 768]]) {
            await page.setViewportSize({ width, height });
            await frames(page);

            const at = `${language} ${width}x${height}`;
            expect(await reachable(resultWindow(page).locator('.game-result__action, .game-result__close')), at).toBe(4);
            expect(await resultWindow(page).evaluate((node) => [node.scrollHeight - node.clientHeight, node.scrollWidth - node.clientWidth]), at).toEqual([0, 0]);
            expect(await resultWindow(page).locator('.gg-result-art').evaluate((node) => {
                const box = node.getBoundingClientRect();

                return [node.naturalWidth > 0, box.height === 0 ? null : Math.abs(box.width / box.height - 560 / 413) < 0.01];
            }), at).toEqual([true, height < 480 ? null : true]);
        }
    }
});

for (const [width, height] of [[320, 568], [390, 844], [600, 340], [1440, 900]]) {
    test(`the open card leaves the check free and a press on it shows its line at ${width}x${height}`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await open(page, 'uz', { notice: false });
        await page.locator('[data-view-settings]').click();
        await expect(page.locator('[data-view-controls]')).toHaveClass(/is-open/);
        await page.evaluate(() => Promise.all(document.querySelector('.view-controls').getAnimations({ subtree: true }).map((animation) => animation.finished)));

        const [sheet, button] = [await page.locator('[data-view-panel]').boundingBox(), await check(page).boundingBox()];
        expect(sheet.y + sheet.height).toBeLessThanOrEqual(button.y);
        expect(sheet.y).toBeGreaterThanOrEqual(0);
        expect(await reachable(check(page))).toBe(1);

        await clickAt(page, check(page));
        await expect(page.locator('[data-view-panel]')).toBeHidden();
        await expect(note(page)).toHaveText(TEXT.uz.assign_all);
        expect(await reachable(note(page))).toBe(1);
    });
}

test('a press moves a card, a group that takes it and the check, and a drag moves nothing', async ({ page }) => {
    await page.addInitScript(() => {
        const real = Element.prototype.animate;
        window.moved = [];
        Element.prototype.animate = function (frames, options) {
            if (frames[0]?.scale !== undefined) window.moved.push(this.classList[0]);

            return real.call(this, frames, options);
        };
    });
    await page.setViewportSize({ width: 1440, height: 900 });
    await open(page, 'uz', { notice: false });
    const moved = () => page.evaluate(() => window.moved.splice(0));
    const [first, second] = await poolCards(page).evaluateAll((nodes) => nodes.slice(0, 2).map((node) => node.dataset.elementId));

    await panelTarget(page, 0).click();
    expect(await moved()).toEqual([]);
    await card(page, first).click();
    await panelTarget(page, 0).click();
    await clickAt(page, check(page));
    expect(await moved()).toEqual(['gg-card', 'gg-group', 'gg-check']);
    await card(page, first).click();
    await panelTarget(page, 0).click();
    expect(await moved()).toEqual(['gg-card']);
    await page.keyboard.press('Escape');
    await card(page, first).click();
    await moved();

    const from = await centre(card(page, second));

    for (const to of [{ x: from.x + 24, y: from.y + 8 }, await centre(panel(page, 1))]) {
        await page.mouse.move(from.x, from.y);
        await page.mouse.down();
        await page.mouse.move(to.x, to.y, { steps: 6 });
        await page.mouse.up();
        await frames(page);
        await expect(card(page, second)).toHaveAttribute('aria-pressed', 'false');
        expect(await moved()).toEqual([]);
    }

    await expect(panel(page, 1).locator(`[data-element-id="${second}"]`)).toBeVisible();
});

test.describe('the rendered page', () => {
    test.beforeAll(() => {
        test.setTimeout(150_000);
        gamePages();
    });

    const results = (request) => ({ data: { results: request.postDataJSON().placements.map(({ element_id: id }) => ({ element_id: id, correct: true })) } });

    test('a round ends in the window, plays again clean and each row of the card does its work', async ({ page }) => {
        await page.addInitScript(() => {
            window.tones = 0;
            const real = AudioContext.prototype.createOscillator;
            AudioContext.prototype.createOscillator = function () {
                window.tones += 1;

                return real.call(this);
            };
        });
        const { requests, errors } = await openGame(page, { game: 'grouping', size: [1366, 768], answer: { '/check': results, '/plays': { ok: true } } });
        const total = await poolCards(page).count();
        const sound = page.locator('[data-sound]');
        const screen = page.locator('[data-fullscreen]');
        const openCard = async () => {
            await page.locator('[data-view-settings]').click();
            await expect(page.locator('[data-view-controls]')).toHaveClass(/is-open/);
        };

        await placeAll(page);
        await check(page).click();
        await expect(page.locator('[data-play-again]')).toBeFocused();
        await expect(page.locator('[data-correct]')).toHaveText(String(total));
        expect(await page.evaluate(() => window.tones)).toBe(1);
        await page.waitForTimeout(300);
        await page.locator('[data-play-again]').click();
        await expect(resultWindow(page)).toBeHidden();
        await expect(poolCards(page)).toHaveCount(total);
        await expect(page.locator('[data-correct], [data-mistakes]')).toHaveText(['0', '0']);
        await expect(page.locator('[data-progress]')).toHaveText('0%');
        await expect(page.locator('.gg-card.is-correct')).toHaveCount(0);

        await openCard();
        await expect(page.locator('[data-view-panel]').locator('.game-settings__row, .view-group--background').locator('.game-settings__label')).toHaveText(['Ovoz', 'To\'liq ekran', 'Qayta boshlash', 'Fon', 'Fon harakati']);
        await expect(sound).toHaveAttribute('aria-checked', 'true');
        await sound.click();
        await expect(sound).toHaveAttribute('aria-checked', 'false');
        await screen.click();
        await expect(screen).toHaveAttribute('aria-checked', 'true');
        await screen.click();
        await expect(screen).toHaveAttribute('aria-checked', 'false');
        await page.locator('[data-view-panel] [data-settings-page]').click();
        await page.locator('[data-view-panel] [data-game-bg-value="ocean"]').click();
        await expect(page.locator('html')).toHaveAttribute('data-game-bg', 'ocean');
        await page.locator('[data-view-panel] [data-settings-back]').click();
        await page.locator('.game-settings__head [data-settings-close]').click();
        await expect(page.locator('[data-view-panel]')).toBeHidden();

        await placeAll(page);
        await openCard();
        await page.locator('[data-restart]').click();
        await expect(poolCards(page)).toHaveCount(total);
        await page.keyboard.press('Escape');
        await expect(page.locator('[data-view-panel]')).toBeHidden();

        await placeAll(page);
        await page.evaluate(() => {
            const text = document.querySelector('[data-note-text]');
            new MutationObserver((records, observer) => {
                if (document.querySelectorAll('.gg-card.is-correct').length === 0) return;

                observer.disconnect();
                document.querySelector('[data-view-settings]').click();
                window.cardWasOpen = document.querySelector('[data-view-settings]').getAttribute('aria-expanded');
            }).observe(text, { childList: true, characterData: true, subtree: true });
        });
        await check(page).click();
        await expect(resultWindow(page)).toBeVisible();
        expect(await page.evaluate(() => window.cardWasOpen)).toBe('true');
        await expect(page.locator('[data-view-settings]')).toHaveAttribute('aria-expanded', 'false');
        await expect(page.locator('[data-play-again]')).toBeFocused();
        expect(await page.evaluate(() => window.tones)).toBe(1);
        expect(requests.filter(({ path: name }) => name.endsWith('/check'))).toHaveLength(2);
        expect(errors).toEqual([]);
    });
});

const WIDTHS = [[320, 568], [360, 800], [390, 844], [414, 896], [568, 390], [640, 800], [667, 390], [740, 390], [768, 1024], [844, 390], [1023, 768], [1024, 768], [1279, 800], [1280, 800], [1366, 641], [1440, 900]];

for (const board of ['de', 'uz']) {
    test(`no width scrolls sideways or breaks a button label (${board})`, async ({ page }) => {
        await page.setViewportSize({ width: 320, height: 568 });
        await open(page, board);
        const id = await poolCards(page).first().getAttribute('data-element-id');
        await card(page, id).click();
        await tile(page, 0).click();
        await card(page, id).click();
        await expect(page.locator('[data-return-selected]')).toBeVisible();
        expect(await page.locator('[data-return-selected]').textContent()).toBe(payloadOf(board).labels.return_selected);

        for (const [width, height] of WIDTHS) {
            await page.setViewportSize({ width, height });
            await frames(page);

            const layout = await page.evaluate(() => {
                const spill = (node) => node.scrollWidth - node.clientWidth;
                const lines = (node) => {
                    const walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
                    const tops = new Set();

                    while (walker.nextNode()) {
                        const range = document.createRange();
                        range.selectNodeContents(walker.currentNode);
                        [...range.getClientRects()].filter((box) => box.width > 1).forEach((box) => tops.add(Math.round(box.top)));
                    }

                    return tops.size;
                };
                const buttons = [...document.querySelectorAll('.gg-check, .gg-return')];

                return {
                    document: spill(document.documentElement),
                    stage: spill(document.querySelector('.gg-stage')),
                    lines: buttons.map(lines),
                    cut: buttons.filter((node) => spill(node) > 0 || node.getBoundingClientRect().right > innerWidth).map((node) => node.className),
                };
            });

            expect(layout, `${width}x${height}`).toEqual({ document: 0, stage: 0, lines: [1, 1], cut: [] });
        }
    });
}

test('eight groups never take more than half the stage and stay reachable in the bar', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await open(page, 'uz_many');
    const bar = page.locator('.gg-bar');
    const tiles = page.locator('.gg-tile');
    await expect(tiles).toHaveCount(8);

    for (const [width, height, scrolls] of [[390, 844, false], [320, 568, true]]) {
        await page.setViewportSize({ width, height });
        await bar.evaluate((node) => { node.scrollTop = 0; });
        await frames(page);

        const size = await bar.evaluate((node) => ({
            bar: node.getBoundingClientRect().height,
            stage: node.parentElement.getBoundingClientRect().height,
            hidden: node.scrollHeight - node.clientHeight,
        }));
        expect(size.bar, `${width}x${height}`).toBeLessThanOrEqual(size.stage / 2 + 0.5);
        if (scrolls) expect(size.hidden, `${width}x${height}`).toBeGreaterThan(0);

        const seen = new Set();
        const collect = async () => {
            for (let index = 0; index < 8; index += 1) {
                if (await reachable(tiles.nth(index))) seen.add(index);
            }
        };
        const box = await bar.boundingBox();
        await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
        await collect();

        for (let step = 0; step < 20; step += 1) {
            const before = await bar.evaluate((node) => node.scrollTop);

            if (before + 1 >= size.hidden) break;

            await page.mouse.wheel(0, 40);
            await expect.poll(() => bar.evaluate((node) => node.scrollTop)).toBeGreaterThan(before);
            await collect();
        }

        expect([...seen].sort(), `${width}x${height}`).toEqual([0, 1, 2, 3, 4, 5, 6, 7]);
        expect(await page.locator('.gg-stage').evaluate((node) => node.scrollTop), `${width}x${height}`).toBe(0);
    }
});

test('a closed guest gate makes the board and the action row inert', async ({ page }) => {
    await open(page, 'uz_gate');

    await expect(page.locator('.gg-stage')).toHaveAttribute('inert', '');
    await expect(page.locator('.gg-actions')).toHaveAttribute('inert', '');
});

test('an unfinished set shows only the way back', async ({ page }) => {
    await open(page, 'uz_empty');

    await expect(page.locator('.gg-stage')).toBeHidden();
    await expect(page.locator('.gg-actions')).toBeHidden();
    await expect(page.locator('.gg-empty__back')).toBeVisible();
    expect(await reachable(page.locator('.gg-empty__back'))).toBe(1);
});

test('a group photo that is missing leaves a tinted ground that still takes a card', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    const [broken] = payloadOf('uz').groups;
    let refused = 0;
    await page.route((url) => url.pathname === broken.background_url, (route) => {
        refused += 1;

        return route.fulfill({ status: 404, body: '' });
    });
    await open(page, 'uz');

    await expect.poll(() => refused).toBeGreaterThan(0);
    await expect(panel(page, 0).locator('img')).toHaveCount(0);
    await expect(tile(page, 0).locator('img')).toHaveCount(0);
    const blank = panel(page, 0).locator('.gg-media--blank');
    await expect(blank).toBeVisible();
    expect(await blank.evaluate((node) => getComputedStyle(node).backgroundColor)).not.toBe('rgba(0, 0, 0, 0)');
    await expect(panel(page, 1).locator('img')).toHaveCount(1);

    const id = await poolCards(page).first().getAttribute('data-element-id');
    await card(page, id).click();
    await blank.click();
    await expect(panel(page, 0).locator(`[data-element-id="${id}"]`)).toBeVisible();
    await expect(cards(page)).toHaveCount(26);
});

test('a dark board prints dark words on white paper without its controls', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await open(page, 'uz');
    const id = await poolCards(page).first().getAttribute('data-element-id');
    await card(page, id).click();
    await panelTarget(page, 0).click();
    await page.evaluate(() => document.documentElement.classList.add('dark'));
    await page.emulateMedia({ media: 'print' });
    await frames(page);

    const channels = (selector, property) => page.locator(selector).first().evaluate((node, name) => {
        const context = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
        context.fillStyle = getComputedStyle(node)[name];
        context.fillRect(0, 0, 1, 1);

        return [...context.getImageData(0, 0, 1, 1).data];
    }, property);

    for (const selector of ['body', '.grouping-game', '.gg-group', '.gg-group .gg-card']) {
        expect(await channels(selector, 'backgroundColor'), `${selector} ground`).toEqual([255, 255, 255, 255]);
        expect(Math.max(...(await channels(selector, 'color')).slice(0, 3)), `${selector} words`).toBeLessThan(80);
    }

    expect(Math.max(...(await channels('.gg-group__title', 'color')).slice(0, 3))).toBeLessThan(80);
    await expect(page.locator('.gg-actions, .gg-bar, .gg-pool, .view-controls').filter({ visible: true })).toHaveCount(0);
});

test('a card reached by keyboard is never left behind the group bar', async ({ page }) => {
    test.setTimeout(60000);
    await page.setViewportSize({ width: 390, height: 844 });
    await open(page, 'uz');

    for (const [board, width, height] of [['uz', 390, 844], ['uz', 640, 512], ['uz', 320, 568], ['uz', 740, 360], ['uz_many', 390, 844], ['uz_many', 320, 568], ['uz_image', 320, 568]]) {
        await page.context().unrouteAll();
        await page.setViewportSize({ width, height });
        await open(page, board);
        await poolCards(page).last().focus();
        const hidden = [];

        for (let step = await poolCards(page).count(); step > 1; step -= 1) {
            await page.keyboard.press('Shift+Tab');
            const seen = await page.evaluate(() => {
                const node = document.activeElement;
                const box = node.getBoundingClientRect();
                const bar = document.querySelector('.gg-bar').getBoundingClientRect();
                const scroller = node.closest(bar.height ? '.gg-stage' : '.gg-pool').getBoundingClientRect();
                const top = bar.height ? bar.bottom : scroller.top;

                return {
                    visible: Math.min(box.bottom, scroller.bottom) - Math.max(box.top, top),
                    wanted: Math.min(box.height, scroller.bottom - top - 12),
                };
            });

            if (seen.visible < seen.wanted - 1) hidden.push(seen);
        }

        expect(hidden, `${board} ${width}x${height}`).toEqual([]);
    }
});

test('a card picture that fails to load says so once and the card can still be sorted', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    const { elements, labels } = payloadOf('uz_image');
    const dead = [elements[2], elements[4]];
    await page.route((url) => dead.some((element) => url.pathname === element.image_url), (route) => route.fulfill({ status: 404, body: '' }));
    await open(page, 'uz_image');

    for (const element of dead) {
        const broken = card(page, element.id);
        await expect(broken.locator('img')).toHaveCount(0);
        await expect(broken.locator('.gg-card__image-unavailable')).toHaveText(labels.image_unavailable);
    }

    await expect(card(page, dead[1].id).getByText(dead[1].text)).toHaveCount(1);

    const bare = card(page, dead[0].id);
    const position = await bare.evaluate((node) => [...node.parentElement.children].indexOf(node) + 1);
    await expect(bare.locator('.gg-card__label')).toHaveText(String(position));
    await bare.click();
    await panelTarget(page, 0).click();
    await expect(panel(page, 0).locator(`[data-element-id="${dead[0].id}"] .gg-card__label`)).toHaveText(String(position));
});

test('the group a card already sits in is not offered as a target', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await open(page, 'uz');
    const id = await poolCards(page).first().getAttribute('data-element-id');
    await card(page, id).click();
    await panelTarget(page, 0).click();
    await card(page, id).click();

    const outline = (index) => panel(page, index).evaluate((node) => getComputedStyle(node).borderTopStyle);
    const { labels } = payloadOf('uz');
    expect([await outline(0), await outline(1)]).toEqual(['solid', 'dashed']);
    await expect(panelTarget(page, 0)).not.toHaveAttribute('aria-label', new RegExp(`^${labels.drop_here}`));
    await expect(panelTarget(page, 1)).toHaveAttribute('aria-label', new RegExp(`^${labels.drop_here}`));

    await card(page, id).click();
    const from = await centre(card(page, id));
    await page.mouse.move(from.x, from.y);
    await page.mouse.down();
    await page.mouse.move(from.x + 40, from.y + 40, { steps: 4 });
    await expect(page.locator('.gg-drag-ghost')).toBeVisible();
    expect([await outline(0), await outline(1)]).toEqual(['solid', 'dashed']);
    await page.mouse.up();
});

test('after a win the main button plays again', async ({ page }) => {
    const requests = await stubCheck(page, graded(() => true));
    await open(page, 'uz');
    await placeAll(page);
    await check(page).click();
    await expect(resultWindow(page)).toBeVisible();
    await page.keyboard.press('Escape');

    const { labels } = payloadOf('uz');
    await expect(check(page)).toHaveText(labels.again);
    await check(page).click();

    await expect(poolCards(page)).toHaveCount(26);
    await expect(check(page)).toHaveText(labels.check);
    await expect(page.locator('[data-card-pool] .gg-card:focus')).toHaveCount(1);
    expect(requests).toHaveLength(1);
});

test('a second press on a winning check sends nothing and leaves one dialog to close', async ({ page }) => {
    const requests = await stubCheck(page, graded(() => true));
    await open(page, 'uz', { notice: false });
    await placeAll(page);
    await page.evaluate((line) => {
        const text = document.querySelector('[data-note-text]');
        new MutationObserver((records, observer) => {
            if (text.textContent !== line) return;

            observer.disconnect();
            window.pressedAgain = !document.querySelector('#resultWindow').checkVisibility();
            document.querySelector('[data-check]').click();
        }).observe(text, { childList: true, characterData: true, subtree: true });
    }, TEXT.uz.right);
    await check(page).click();
    await expect.poll(() => page.evaluate(() => window.pressedAgain)).toBe(true);

    const dialog = resultWindow(page);
    await expect(dialog).toBeVisible();
    await page.waitForTimeout(600);
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();

    expect(requests).toHaveLength(1);
    expect(await page.evaluate(() => document.body.style.overflow)).toBe('');
    const before = await page.evaluate(() => document.activeElement.outerHTML);
    await page.keyboard.press('Shift+Tab');
    expect(await page.evaluate(() => document.activeElement.outerHTML)).not.toBe(before);
});

test('a press on a card, a group or the check inside the opening delay does nothing', async ({ page }) => {
    const requests = await stubCheck(page, graded(() => true));
    await page.clock.install();
    await open(page, 'uz', { notice: false });
    const [first] = await placeAll(page);
    await page.clock.pauseAt(new Date(await page.evaluate(() => Date.now() + 1000)));
    await check(page).click();
    await expect(note(page)).toHaveText(TEXT.uz.right);
    await card(page, first).click();
    await expect(page.locator('.gg-card[aria-pressed="true"]')).toHaveCount(0);
    await panelTarget(page, 1).click();
    const from = await centre(card(page, first));
    const to = await centre(panel(page, 1));
    await page.mouse.move(from.x, from.y);
    await page.mouse.down();
    await page.mouse.move(to.x, to.y, { steps: 6 });
    await page.mouse.up();
    await check(page).click();
    await expect(panel(page, 0).locator(`[data-element-id="${first}"]`)).toHaveCount(1);
    expect(await resultWindow(page).isHidden()).toBe(true);
    await page.clock.runFor(1000);
    await page.clock.resume();

    await expect(resultWindow(page)).toBeVisible();
    expect(requests).toHaveLength(1);
    await page.keyboard.press('Escape');
    await expect(resultWindow(page)).toBeHidden();
    await expect(note(page)).toHaveText(TEXT.uz.right);
    expect(await page.evaluate(() => document.body.style.overflow)).toBe('');
});

test('while a check is running a card stays where it is and a restart drops the late answer', async ({ page }) => {
    const held = [];
    await stubCheck(page, (route, body) => held.push(() => graded(() => false)(route, body)));
    await open(page, 'uz');
    const [first] = await placeAll(page);
    await check(page).click();
    await expect.poll(() => held.length).toBe(1);

    await card(page, first).click();
    await panelTarget(page, 1).click();
    await expect(panel(page, 0).locator(`[data-element-id="${first}"]`)).toHaveCount(1);
    await expect(page.locator('.gg-card[aria-pressed="true"]')).toHaveCount(0);

    await page.locator('[data-view-settings]').click();
    await page.locator('[data-restart]').click();
    const answered = page.waitForResponse('**/check');
    await held[0]();
    await answered;
    await frames(page);

    await expect(poolCards(page)).toHaveCount(26);
    await expect(page.locator('.gg-card.is-correct, .gg-card.is-incorrect')).toHaveCount(0);
    await expect(note(page)).toHaveText(TEXT.uz.start);
});

for (const [name, board, day] of [
    ['a statement board sends the day of its page, also when reposted past midnight', () => withPayload('uz_day', (payload) => { payload.statement_day = '2030-01-01'; }), '2030-01-01'],
    ['a plain board sends no day, also when reposted past midnight', () => 'uz', null],
]) {
    test(name, async ({ page }) => {
        const sent = [];
        await page.clock.install({ time: new Date('2030-01-01T23:59:00+05:00') });
        await open(page, board());
        await page.route('**/session-token', (route) => route.fulfill({ status: 200, contentType: 'application/json', body: '{"token":"fresh"}' }));
        await page.route('**/check', (route) => {
            const body = route.request().postDataJSON();
            sent.push({ token: route.request().headers()['x-csrf-token'], keys: Object.keys(body), day: body.statement_day ?? null });

            return sent.length === 1
                ? route.fulfill({ status: 419, contentType: 'application/json', body: '{}' })
                : graded(() => false)(route, body);
        });
        await placeAll(page);
        await page.clock.setSystemTime(new Date('2030-01-02T00:01:00+05:00'));
        await check(page).click();

        await expect(note(page)).toHaveText(TEXT.uz.wrong);
        const keys = day === null ? ['placements'] : ['placements', 'statement_day'];
        expect(sent).toEqual([{ token: 'harness', keys, day }, { token: 'fresh', keys, day }]);
    });
}

test('a day the server no longer accepts reads as a stale page and the cards stay placed', async ({ page }) => {
    const requests = await stubCheck(page, (route) => route.fulfill({ status: 409, contentType: 'application/json', body: '{}' }));
    await open(page, withPayload('uz_day', (payload) => { payload.statement_day = '2030-01-01'; }));
    const ids = await placeAll(page);
    await check(page).click();

    await expect(note(page)).toHaveText(TEXT.uz.check_stale);
    await expect(poolCards(page)).toHaveCount(0);
    await expect(page.locator('.gg-group__placed .gg-card')).toHaveCount(ids.length);
    expect(requests).toHaveLength(1);
});

test('an answer whose body never ends is given up after fifteen seconds', async ({ page }) => {
    await page.clock.install();
    await page.addInitScript(() => {
        const real = window.fetch.bind(window);
        window.checkCalls = 0;
        window.fetch = (url, options) => {
            if (!String(url).endsWith('/check')) return real(url, options);

            window.checkCalls += 1;
            const body = new ReadableStream({
                start(controller) {
                    options.signal.addEventListener('abort', () => controller.error(new DOMException('aborted', 'AbortError')));
                },
            });

            return Promise.resolve(new Response(body, { status: 200, headers: { 'Content-Type': 'application/json' } }));
        };
    });
    await open(page, 'uz');
    await placeAll(page);
    await check(page).click();
    const { labels } = payloadOf('uz');

    await page.clock.runFor(14000);
    await expect(note(page)).toHaveText(labels.checking);
    await page.clock.runFor(2000);
    await expect(note(page)).toHaveText(TEXT.uz.request_failed);
    await expect(check(page)).not.toHaveAttribute('aria-busy', 'true');
    await expect(check(page)).toHaveText(labels.check);
    await check(page).click();
    expect(await page.evaluate(() => window.checkCalls)).toBe(2);
});

test('a press on the win window as it opens does nothing and a later one plays again', async ({ page }) => {
    await stubCheck(page, graded(() => true));
    await open(page, 'uz', { notice: false });
    await placeAll(page);
    await page.evaluate(() => {
        const modal = document.querySelector('#resultWindow');
        new MutationObserver((records, observer) => {
            if (modal.hidden) return;

            observer.disconnect();
            modal.querySelector('[data-play-again]').click();
            window.pressedEarly = true;
        }).observe(modal, { attributes: true, attributeFilter: ['hidden'] });
    });
    await check(page).click();
    await expect.poll(() => page.evaluate(() => window.pressedEarly)).toBe(true);

    await expect(resultWindow(page)).toBeVisible();
    await expect(poolCards(page)).toHaveCount(0);
    await page.waitForTimeout(300);
    await page.locator('[data-play-again]').click();
    await expect(resultWindow(page)).toBeHidden();
    await expect(poolCards(page)).toHaveCount(26);
});

test('an Enter held from the check does not press the win window', async ({ page }) => {
    await stubCheck(page, graded(() => true));
    await open(page, 'uz', { notice: false });
    await placeAll(page);
    await check(page).focus();
    await page.keyboard.down('Enter');
    await expect(page.locator('[data-play-again]')).toBeFocused();
    await page.waitForTimeout(300);
    await page.keyboard.down('Enter');
    await frames(page);

    await expect(resultWindow(page)).toBeVisible();
    await expect(poolCards(page)).toHaveCount(0);
    await page.keyboard.up('Enter');
    await page.locator('[data-result-close]').focus();
    await page.keyboard.down('Enter');
    await expect(check(page)).toBeFocused();
    await page.keyboard.down('Enter');
    await frames(page);
    await expect(poolCards(page)).toHaveCount(0);
    await page.keyboard.up('Enter');
    await page.keyboard.press('Enter');
    await expect(poolCards(page)).toHaveCount(26);
});

const holdCheck = async (page) => {
    const held = [];
    await stubCheck(page, (route, body) => held.push(() => graded(() => false)(route, body)));
    await open(page, 'uz');
    const [first] = await placeAll(page);
    await check(page).click();
    await expect.poll(() => held.length).toBe(1);

    return { held, first };
};

test('while a check is running a card cannot be dragged', async ({ page }) => {
    const { first } = await holdCheck(page);
    const from = await centre(card(page, first));
    const to = await centre(panel(page, 1));

    await page.mouse.move(from.x, from.y);
    await page.mouse.down();
    await page.mouse.move(to.x, to.y, { steps: 6 });
    await frames(page);
    await expect(page.locator('.gg-drag-ghost')).toHaveCount(0);
    await page.mouse.up();

    await expect(panel(page, 0).locator(`[data-element-id="${first}"]`)).toHaveCount(1);
});

test('while a check is running a second press sends nothing', async ({ page }) => {
    const { held } = await holdCheck(page);
    const calls = await page.evaluate(() => {
        const real = window.fetch;
        let count = 0;
        window.fetch = (...args) => {
            count += 1;

            return real(...args);
        };
        document.querySelector('[data-check]').click();
        window.fetch = real;

        return count;
    });

    expect(calls).toBe(0);
    await held[0]();
    await expect(note(page)).toHaveText(TEXT.uz.wrong);
    expect(held).toHaveLength(1);
});

test('after a win a moved card turns the main button back to the check', async ({ page }) => {
    const requests = await stubCheck(page, graded(() => true));
    await open(page, 'uz');
    const [first] = await placeAll(page);
    await check(page).click();
    await expect(resultWindow(page)).toBeVisible();
    await page.keyboard.press('Escape');
    const { labels } = payloadOf('uz');
    await expect(check(page)).toHaveText(labels.again);

    await card(page, first).click();
    await panelTarget(page, 1).click();
    await expect(panel(page, 1).locator(`[data-element-id="${first}"]`)).toHaveCount(1);
    await expect(check(page)).toHaveText(labels.check);
    await check(page).click();

    await expect.poll(() => requests.length).toBe(2);
    await expect(panel(page, 1).locator(`[data-element-id="${first}"]`)).toHaveCount(1);
});

test('a card that leaves the edge and comes back rests there again before the groups scroll', async ({ page }) => {
    await page.setViewportSize({ width: 844, height: 390 });
    await page.clock.install({ time: new Date('2030-01-01T00:00:00Z') });
    await open(page, 'uz_many', { notice: false });
    const scroller = page.locator('.gg-groups');
    const top = () => scroller.evaluate((node) => node.scrollTop);
    const box = await scroller.boundingBox();
    const near = { x: box.x + box.width / 4, y: box.y + box.height - 12 };
    const from = await centre(poolCards(page).first());
    await page.clock.pauseAt(new Date('2030-01-01T00:01:00Z'));

    await page.mouse.move(from.x, from.y);
    await page.mouse.down();
    await page.mouse.move(near.x, near.y, { steps: 4 });
    await page.clock.runFor(300);
    await page.mouse.move(near.x, box.y + box.height / 2);
    await page.clock.runFor(100);
    await page.mouse.move(near.x, near.y);
    await page.clock.runFor(300);
    expect(await top()).toBe(0);

    await page.clock.runFor(300);
    expect(await top()).toBeGreaterThan(0);
    await page.mouse.up();
});

for (const board of ['uz_three', 'uz_plain3', 'ru_plain3', 'uz_long', 'uz_image']) {
    test(`every group name is in view on a narrow phone with the notice standing (${board})`, async ({ page }) => {
        await page.setViewportSize({ width: 320, height: 568 });
        await open(page, board);
        const look = () => page.locator('.gg-bar').evaluate((bar) => {
            const frame = bar.getBoundingClientRect();
            const names = [...bar.querySelectorAll('.gg-tile__name')];

            return {
                scrolls: bar.scrollHeight - bar.clientHeight > 0,
                outside: names.filter((name) => {
                    const box = name.getBoundingClientRect();

                    return box.top < frame.top - 0.5 || box.bottom > frame.bottom + 0.5;
                }).length,
                small: names.filter((name) => parseFloat(getComputedStyle(name).fontSize) < 16).length,
                low: [...bar.querySelectorAll('.gg-tile')].filter((node) => node.getBoundingClientRect().height < 43.5).length,
            };
        });

        for (const [width, height] of [[320, 568], [360, 640], [375, 667]]) {
            await page.setViewportSize({ width, height });
            await frames(page);
            await expect.poll(look, `${width}x${height}`).toEqual({ scrolls: false, outside: 0, small: 0, low: 0 });
            expect(await splitWords(page), `${width}x${height}`).toEqual([]);
        }
    });
}

test('markup in a group or card name is shown as text', async ({ page }) => {
    const hostile = '<img src=x onerror="window.pwned=1"><b>Mushuk</b>';
    await open(page, withPayload('uz_html', (payload) => {
        payload.groups[0].name = hostile;
        payload.elements[0].text = hostile;
    }));
    const id = payloadOf('uz').elements[0].id;

    await expect(card(page, id).locator('.gg-card__label')).toHaveText(hostile);
    await expect(panel(page, 0).locator('.gg-group__title')).toHaveText(hostile);
    await expect(tile(page, 0).locator('.gg-tile__name')).toHaveText(hostile);
    await expect(page.locator('.gg-card b, .gg-group b, .gg-tile b, img[src="x"]')).toHaveCount(0);
    expect(await page.evaluate(() => window.pwned)).toBeUndefined();
});

test('the other fixture boards open without a sideways scroll and show the check', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 568 });

    for (const board of ['uz_note', 'uz_long', 'uz_image', 'uz_three']) {
        await page.context().unrouteAll();
        await open(page, board);

        expect(await page.evaluate(() => [document.documentElement, document.querySelector('.gg-stage')].map((node) => node.scrollWidth - node.clientWidth)), board).toEqual([0, 0]);
        await expect(check(page), board).toBeInViewport({ ratio: 1 });
    }
});

test('empty groups give their photos the tray until the first card lands', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await open(page, 'uz', { notice: false });
    const photos = () => page.locator('.gg-group__target .gg-media').evaluateAll((nodes) => nodes.map((node) => Math.round(node.getBoundingClientRect().height)));
    const settled = async (grown) => {
        await expect.poll(async () => (await photos())[0] > 300).toBe(grown);
        await expect.poll(async () => new Set(await photos()).size).toBe(1);
    };

    await settled(true);
    const id = await poolCards(page).first().getAttribute('data-element-id');
    await card(page, id).click();
    await panelTarget(page, 1).click();
    await settled(false);
    await card(page, id).click();
    await page.locator('[data-return-selected]').click();
    await settled(true);

    const from = await centre(card(page, id));
    const to = await centre(panel(page, 1));
    await page.mouse.move(from.x, from.y);
    await page.mouse.down();
    await page.mouse.move(to.x, to.y, { steps: 6 });
    await settled(true);
    await page.mouse.up();

    await expect(panel(page, 1).locator(`[data-element-id="${id}"]`)).toBeVisible();
    await settled(false);
    await page.locator('[data-view-settings]').click();
    await page.locator('[data-restart]').click();
    await settled(true);
});

const NAMES = ['Uy hayvonlari', 'Yovvoyi hayvonlar', 'Umurtqasizlar', 'Umurtqalilar', 'Существительные', 'Прилагательные', 'Местоимения', 'Haustiere auf dem Bauernhof', 'Sustantivos'];
const splitWords = (page) => page.evaluate(() => [...document.querySelectorAll('.gg-tile__name, .gg-group__title')].flatMap((node) => {
    if (!node.getClientRects().length) return [];

    const walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
    const split = [];

    while (walker.nextNode()) {
        const text = walker.currentNode;

        for (const match of text.textContent.matchAll(/\S+/g)) {
            const range = document.createRange();
            range.setStart(text, match.index);
            range.setEnd(text, match.index + match[0].length);
            const boxes = [...range.getClientRects()].filter((box) => box.width > 1);
            const lines = new Set(boxes.map((box) => Math.round(box.top))).size;

            if (lines > 1) split.push(`${match[0]} in ${node.clientWidth}px`);
        }
    }

    return split;
}));

for (const [board, size] of [['uz_plain2', 2], ['uz_plain3', 3], ['ru_plain2', 2], ['ru_plain3', 3], ['uz_many', 8], ['uz', 2], ['uz_three', 3]]) {
    test(`no group name breaks inside a word (${board})`, async ({ page }) => {
        test.setTimeout(90000);
        const split = [];

        for (let first = 0; first < NAMES.length; first += size) {
            FIXTURE.boards[`${board}_named`] = FIXTURE.boards[board].replace(/(data-game-payload>)(.*?)(<\/script>)/s, (match, open, json, close) => {
                const payload = JSON.parse(json);
                payload.groups.forEach((group, index) => {
                    group.name = NAMES[(first + index) % NAMES.length];
                });

                return open + JSON.stringify(payload) + close;
            });
            await page.context().unrouteAll();
            await page.setViewportSize({ width: 390, height: 844 });
            await open(page, `${board}_named`);

            for (const [width, height] of [[320, 568], [360, 800], [390, 844], [430, 932], [470, 900], [768, 1024], [820, 1180], [740, 360], [844, 390], [1024, 768], [1366, 768], [1440, 900], [1728, 1117], [1920, 1080]]) {
                await page.setViewportSize({ width, height });

                for (const count of ['0', '26']) {
                    await frames(page);
                    await page.locator('[data-group-count]').evaluateAll((nodes, value) => nodes.forEach((node) => {
                        node.textContent = value;
                    }), count);
                    split.push(...(await splitWords(page)).map((word) => `${width}x${height} (${count}) ${word}`));
                }
            }
        }

        expect(split).toEqual([]);
    });
}

for (const board of ['uz', 'uz_plain2', 'uz_three', 'uz_many']) {
    test(`picking up a card moves no group tile (${board})`, async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await open(page, board, { notice: false });
        const boxes = () => page.locator('.gg-tile').evaluateAll((nodes) => nodes.map((node) => {
            const box = node.getBoundingClientRect();
            const name = node.querySelector('.gg-tile__name').getBoundingClientRect();

            return [box.x, box.y, box.width, box.height, name.x, name.y, name.width].map((value) => Math.round(value * 2) / 2);
        }));

        for (const [width, height] of [[320, 568], [360, 800], [390, 844], [412, 915], [470, 900]]) {
            await page.setViewportSize({ width, height });
            await frames(page);
            const before = await boxes();

            await poolCards(page).first().click();
            await expect(page.locator('#groupingGame')).toHaveClass(/is-receiving/);
            await frames(page);
            expect(await boxes(), `${width}x${height}`).toEqual(before);
            await poolCards(page).first().click();
            await expect(page.locator('#groupingGame')).not.toHaveClass(/is-receiving/);
        }
    });
}

const threeGroups = (language) => withPayload(`${language}_three`, (payload) => {
    payload.groups = payloadOf('uz_plain3').groups.map((group, index) => ({ ...group, name: ['Tiere', 'Obst', 'Gemüse'][index] }));
}, language);

for (const [language, width, height, notice] of [['de', 375, 547, false], ['de', 360, 540, false], ['ru', 375, 690, true], ['es', 320, 540, false]]) {
    test(`the group bar holds still from pick to pick at ${width}x${height} (${language})`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await open(page, threeGroups(language), { notice });
        const bar = () => page.locator('.gg-bar').evaluate((node) => Math.round(node.getBoundingClientRect().height * 2) / 2);
        const before = await bar();
        const id = await poolCards(page).first().getAttribute('data-element-id');
        const steps = [];

        for (const target of [card(page, id), tile(page, 1), card(page, id), tile(page, 2)]) {
            await target.click();
            await frames(page);
            steps.push(await bar());
        }

        await expect(panel(page, 2).locator(`[data-element-id="${id}"]`)).toHaveCount(1);
        expect(steps).toEqual([before, before, before, before]);
    });
}

test('eight long names fit the bar at 390 without the notice and scroll with it', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const hidden = () => page.locator('.gg-bar').evaluate((node) => node.scrollHeight - node.clientHeight);

    await open(page, 'uz_many');
    expect(await hidden()).toBeGreaterThan(0);

    await page.context().unrouteAll();
    await open(page, 'uz_many', { notice: false });
    expect(await hidden()).toBe(0);
});

test('a card moved slowly along the edge does not scroll the groups away', async ({ page }) => {
    await page.setViewportSize({ width: 844, height: 390 });
    await open(page, 'uz_many', { notice: false });
    const scroller = page.locator('.gg-groups');
    const box = await scroller.boundingBox();
    const y = box.y + box.height - 12;
    const from = await centre(poolCards(page).first());

    await page.mouse.move(from.x, from.y);
    await page.mouse.down();
    await page.mouse.move(box.x + 40, y, { steps: 4 });

    for (let step = 1; step <= 8; step += 1) {
        await page.waitForTimeout(100);
        await page.mouse.move(box.x + 40 + step * 12, y);
    }

    expect(await scroller.evaluate((node) => node.scrollTop)).toBe(0);
    await page.mouse.up();
});

test('a two group board without photos keeps four rows of cards on a phone', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await open(page, 'uz_plain2', { notice: false });

    expect((await page.locator('.gg-bar').boundingBox()).height).toBeLessThanOrEqual(115);
    await expect.poll(() => reachable(poolCards(page))).toBeGreaterThanOrEqual(12);
});

test('a card dragged to a group near the edge lands in it, and resting at the edge scrolls', async ({ page }) => {
    await page.setViewportSize({ width: 844, height: 390 });
    await open(page, 'uz_many', { notice: false });
    const scroller = page.locator('.gg-groups');
    const drag = async (id, point) => {
        const from = await centre(card(page, id));
        await page.mouse.move(from.x, from.y);
        await page.mouse.down();
        await page.mouse.move(point.x, point.y, { steps: 4 });
    };
    const [first, second] = await poolCards(page).evaluateAll((nodes) => nodes.map((node) => node.dataset.elementId));
    const box = await scroller.boundingBox();
    const near = { x: box.x + box.width / 4, y: box.y + box.height - 12 };
    const under = await page.evaluate(({ x, y }) => document.elementFromPoint(x, y).closest('[data-group-key]').dataset.groupKey, near);

    await drag(first, near);
    await frames(page);
    await page.mouse.up();
    await expect(page.locator(`.gg-group[data-group-key="${under}"] [data-element-id="${first}"]`)).toHaveCount(1);
    expect(await scroller.evaluate((node) => node.scrollTop)).toBe(0);

    await drag(second, near);
    await expect.poll(() => scroller.evaluate((node) => node.scrollTop)).toBeGreaterThan(100);
    await page.mouse.up();
});

test('the win dialog has a close button after play again in the focus order', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await stubCheck(page, graded(() => true));
    await open(page, 'uz', { notice: false });
    await placeAll(page);
    await check(page).click();
    await expect(page.locator('[data-play-again]')).toBeFocused();
    const close = page.locator('[data-result-close]');
    const box = await close.boundingBox();
    expect([box.width, box.height]).toEqual([44, 44]);
    await expect(close).toHaveAttribute('aria-label', /\S/);
    await page.waitForTimeout(300);
    await close.click();

    await expect(resultWindow(page)).toBeHidden();
    expect(await page.evaluate(() => document.body.style.overflow)).toBe('');
});

for (const [width, height] of [[740, 360], [844, 390]]) {
    test(`a long group name is whole on a sideways phone at ${width}x${height}`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await open(page, 'de', { notice: false });

        for (const title of await page.locator('.gg-group__title').all()) {
            expect(await title.evaluate((node) => [node.scrollHeight - node.clientHeight, parseFloat(getComputedStyle(node).fontSize) >= 16])).toEqual([0, true]);
        }

        await expect.poll(() => reachable(poolCards(page))).toBeGreaterThanOrEqual(2);
    });
}

test('a picture without a caption is named by its position and keeps the name after a mark is cleared', async ({ page }) => {
    await stubCheck(page, graded(() => false));
    await open(page, 'uz_image');
    const { elements, labels } = payloadOf('uz_image');
    const bare = card(page, elements[2].id);
    const position = await bare.evaluate((node) => [...node.parentElement.children].indexOf(node) + 1);
    const name = labels.card_number.replace(':number', position);

    await expect(bare).toHaveAttribute('aria-label', name);

    for (const id of elements.map((element) => element.id)) {
        await card(page, id).click();
        await panelTarget(page, 0).or(tile(page, 0)).filter({ visible: true }).click();
    }

    await check(page).click();
    await expect(bare).toHaveAttribute('aria-label', `${name}. ${labels.incorrect_state}`);
    await bare.click();
    await panelTarget(page, 1).or(tile(page, 1)).filter({ visible: true }).click();
    await expect(bare).toHaveAttribute('aria-label', name);
});
