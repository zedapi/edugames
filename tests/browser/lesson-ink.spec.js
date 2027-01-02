import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

const FIXTURE = JSON.parse(readFileSync(new URL('./support/lesson-present.fixture.json', import.meta.url), 'utf8'));
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.webp': 'image/webp', '.woff2': 'font/woff2', '.mp3': 'audio/mpeg' };
const SIZES = [[320, 640], [360, 740], [390, 844], [667, 331], [740, 360], [768, 1024], [844, 390], [901, 600], [1024, 768], [1199, 700], [1200, 700], [1366, 641], [1440, 900], [1920, 1080]];

const html = (name) => `<!doctype html><html lang="uz" class="lesson-page"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
${viteTags(FIXTURE.entries)}</head><body>${FIXTURE[name]}${FIXTURE.notice}</body></html>`;

async function open(page, { size = [1600, 900], hash = '', name = 'sums', consent = true } = {}) {
    await page.setViewportSize({ width: size[0], height: size[1] });
    await page.emulateMedia({ reducedMotion: 'reduce' });

    if (consent) {
        await page.addInitScript(() => localStorage.setItem('edugames:cookie-consent', JSON.stringify({ version: '9999', analytics: false })));
    }

    await page.route('http://lesson.test/**', (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/lesson') {
            return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html(name) });
        }

        const file = pathname.startsWith('/build/') ? path.join(BUILD_DIR, pathname.slice('/build/'.length)) : path.join(ROOT, 'public', pathname);

        return existsSync(file) && statSync(file).isFile()
            ? route.fulfill({ contentType: TYPES[path.extname(file)] ?? 'application/octet-stream', body: readFileSync(file) })
            : route.fulfill({ status: 404, body: '' });
    });
    await page.goto('about:blank');
    await page.goto(`http://lesson.test/lesson${hash}`);
    await page.waitForSelector('.lesson-ready', { state: 'attached' });
}

const part = (page, name) => page.locator(`[data-part="${name}"]`);
const tool = (page, name) => page.locator(`[data-tool="${name}"], [data-ink="${name}"]`);
const at = (page) => part(page, 'count').textContent();
const said = (page) => part(page, 'said');
const settle = (page) => page.evaluate(() => new Promise((resolve) => {
    requestAnimationFrame(() => requestAnimationFrame(resolve));
}));
const press = async (page, ...keys) => {
    for (const key of keys) {
        await page.keyboard.press(key);
    }
};
const spot = async (page, [x, y]) => {
    const box = await part(page, 'surface').boundingBox();

    return [box.x + x * box.width, box.y + y * box.height];
};
const draw = async (page, from, till) => {
    const [start, end] = [await spot(page, from), await spot(page, till)];
    await page.mouse.move(...start);
    await page.mouse.down();
    await page.mouse.move(...end, { steps: 12 });
    await page.mouse.up();
    await settle(page);
};
const ink = (page) => page.locator('.lesson-surface canvas').first().evaluate((canvas) => {
    const { data } = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height);
    let count = 0;

    for (let index = 3; index < data.length; index += 4) {
        count += data[index] > 0 ? 1 : 0;
    }

    return count;
});
const colourAt = (page, [x, y], order = 0) => page.locator('.lesson-surface canvas').nth(order).evaluate((canvas, [across, down]) => [
    ...canvas.getContext('2d').getImageData(Math.round(across * canvas.width), Math.round(down * canvas.height), 1, 1).data,
], [x, y]);
const pointer = (page, type, point, more = {}) => spot(page, point).then(([clientX, clientY]) => part(page, 'surface').evaluate((surface, [name, options]) => {
    surface.dispatchEvent(new PointerEvent(name, { bubbles: true, cancelable: true, button: 0, buttons: 1, width: 10, height: 10, ...options }));
}, [type, { clientX, clientY, pointerId: 7, pointerType: 'touch', ...more }]));
const looseCapture = (page) => page.evaluate(() => {
    Element.prototype.setPointerCapture = () => {};
    Element.prototype.hasPointerCapture = () => false;
});
const LINE = [[0.2, 0.5], [0.8, 0.5]];

test('a line is drawn, does not change the slide and presses nothing under it', async ({ page }) => {
    await open(page, { hash: '#s=9' });
    await page.getByRole('button', { name: 'Qalam', exact: true }).click();
    await expect(part(page, 'tray')).toBeVisible();
    await expect(part(page, 'bar')).not.toBeVisible();
    expect(await ink(page)).toBe(0);

    const option = await page.locator('.ls-on [data-option="0"]').boundingBox();
    await page.mouse.click(option.x + option.width / 2, option.y + option.height / 2);
    await settle(page);
    const dot = await ink(page);
    expect(dot).toBeGreaterThan(20);
    await expect(page.locator('.ls-on .ls-yes, .ls-on .ls-no')).toHaveCount(0);

    await draw(page, ...LINE);
    expect(await ink(page)).toBeGreaterThan(dot + 2000);
    expect((await colourAt(page, [0.5, 0.5])).slice(0, 3)).toEqual([0x14, 0x18, 0x3a]);
    expect(await at(page)).toBe('9 / 16');
});

test('ink belongs to its slide and stays in place when the window changes', async ({ page }) => {
    await open(page, { hash: '#s=3' });
    await press(page, 'p');
    await draw(page, ...LINE);
    const first = await ink(page);
    await press(page, 'End');
    expect(await ink(page)).toBe(0);
    await press(page, 'Home');
    expect(await ink(page)).toBe(0);
    await page.evaluate(() => {
        location.hash = '#s=3';
    });
    await expect.poll(() => ink(page)).toBe(first);

    await page.setViewportSize({ width: 1280, height: 720 });
    await settle(page);
    expect((await colourAt(page, [0.5, 0.5]))[3]).toBe(255);
    expect((await colourAt(page, [0.5, 0.4]))[3]).toBe(0);

    await page.setViewportSize({ width: 390, height: 844 });
    await settle(page);
    expect(await ink(page)).toBe(0);
    await page.setViewportSize({ width: 1600, height: 900 });
    await settle(page);
    expect(await ink(page)).toBe(first);
});

test('undo, redo and clear work by button and by key', async ({ page }) => {
    await open(page);
    await press(page, 'p');
    await expect(tool(page, 'undo')).toBeDisabled();
    await draw(page, ...LINE);
    const one = await ink(page);
    await draw(page, [0.2, 0.7], [0.8, 0.7]);
    const two = await ink(page);
    expect(two).toBeGreaterThan(one);

    await tool(page, 'undo').click();
    expect(await ink(page)).toBe(one);
    await tool(page, 'redo').click();
    expect(await ink(page)).toBe(two);
    await tool(page, 'clear').click();
    expect(await ink(page)).toBe(0);
    await expect(said(page)).toHaveText('Yozuvlar tozalandi');
    await press(page, 'z');
    expect(await ink(page)).toBe(two);
    await press(page, 'z');
    expect(await ink(page)).toBe(one);
    await press(page, 'Shift+Z');
    expect(await ink(page)).toBe(two);
    await press(page, 'Delete');
    expect(await ink(page)).toBe(0);
});

test('the eraser cuts a line where it passes', async ({ page }) => {
    await open(page);
    await press(page, 'p');
    await draw(page, ...LINE);
    await press(page, 'e');
    await draw(page, [0.5, 0.3], [0.5, 0.7]);
    expect((await colourAt(page, [0.5, 0.5]))[3]).toBe(0);
    expect((await colourAt(page, [0.3, 0.5]))[3]).toBe(255);
    expect((await colourAt(page, [0.7, 0.5]))[3]).toBe(255);
    await press(page, 'z');
    expect((await colourAt(page, [0.5, 0.5]))[3]).toBe(255);
});

test('the marker lies under the pen and is not darker where it crosses itself', async ({ page }) => {
    await open(page);
    await press(page, 'p');
    await draw(page, ...LINE);
    await press(page, 'h');
    const points = [[0.3, 0.3], [0.5, 0.5], [0.7, 0.7], [0.7, 0.3], [0.5, 0.5], [0.3, 0.7]];
    await page.mouse.move(...await spot(page, points[0]));
    await page.mouse.down();

    for (const point of points.slice(1)) {
        await page.mouse.move(...await spot(page, point), { steps: 10 });
    }

    await page.mouse.up();
    await settle(page);
    expect((await colourAt(page, [0.5, 0.5])).slice(0, 3)).toEqual([0x14, 0x18, 0x3a]);
    const once = (await colourAt(page, [0.4, 0.4]))[3];
    expect(once).toBeGreaterThan(80);
    expect(once).toBeLessThan(95);
    await press(page, 'z', 'z');
    await press(page, 'Shift+Z', 'Shift+Z');
    await tool(page, 'pen').click();
    await press(page, 'e');
    await draw(page, [0.2, 0.5], [0.45, 0.5]);
    await press(page, 'z');
    expect((await colourAt(page, [0.4, 0.4]))[3]).toBe(once);
});

test('the board has ink of its own and Next first goes back to the slide', async ({ page }) => {
    await open(page, { hash: '#s=3' });
    await press(page, 'p');
    await draw(page, ...LINE);
    const slide = await ink(page);
    await press(page, 'd');
    await expect(part(page, 'board')).toBeVisible();
    await expect(tool(page, 'board')).toHaveAttribute('aria-pressed', 'true');
    expect(await ink(page)).toBe(0);
    await draw(page, [0.2, 0.3], [0.4, 0.3]);
    const board = await ink(page);
    expect(board).toBeGreaterThan(0);
    await page.getByRole('button', { name: 'Chiziqli', exact: true }).click();
    await expect(part(page, 'board')).toHaveAttribute('data-sheet', 'ruled');
    expect(await ink(page)).toBe(board);

    await part(page, 'forward').click();
    await expect(part(page, 'board')).not.toBeVisible();
    expect(await at(page)).toBe('3 / 16');
    expect(await ink(page)).toBe(slide);
    await tool(page, 'board').click();
    expect(await ink(page)).toBe(board);
    await press(page, 'Escape');
    await expect(part(page, 'board')).not.toBeVisible();
    await expect(part(page, 'tray')).toBeVisible();
});

test('the curtain moves by its grip and by its buttons and covers the slide only', async ({ page }) => {
    await open(page, { hash: '#s=3' });
    await press(page, 'p');
    await tool(page, 'curtain').click();
    const curtain = part(page, 'curtain');
    const top = async () => Math.round(((await curtain.boundingBox()).y / (await part(page, 'stage').boundingBox()).height) * 1000) / 1000;
    expect(await top()).toBeCloseTo(0.5, 1);

    const grip = await page.locator('[data-grip]').boundingBox();
    await page.mouse.move(grip.x + 40, grip.y + 20);
    await page.mouse.down();
    await page.mouse.move(grip.x + 40, grip.y + 20 - 200, { steps: 5 });
    await page.mouse.up();
    const dragged = await top();
    expect(dragged).toBeLessThan(0.3);
    await page.getByRole('button', { name: "Ko'proq ochish" }).click();
    expect(await top()).toBeCloseTo(dragged + 0.125, 2);
    await page.getByRole('button', { name: "Ko'proq yopish" }).click();
    expect(await top()).toBeCloseTo(dragged, 2);

    await press(page, 'End');
    await expect(curtain).not.toBeVisible();
    await page.evaluate(() => {
        location.hash = '#s=3';
    });
    await expect(curtain).toBeVisible();
    await tool(page, 'done').click();
    await expect(curtain).toBeVisible();

    const last = await page.locator('[data-grip]').boundingBox();
    await page.mouse.move(last.x + 40, last.y + 20);
    await page.mouse.down();
    await page.mouse.move(last.x + 40, 890, { steps: 5 });
    await page.mouse.up();
    await expect(curtain).not.toBeVisible();
    expect(await at(page)).toBe('3 / 16');
});

test('the keys belong to the open tray, and Escape leaves one thing at a time', async ({ page }) => {
    await open(page);
    const tray = part(page, 'tray');
    await press(page, 'h', 'd', 'c', 'Delete', 'Control+p');
    await expect(tray).not.toBeVisible();
    await press(page, 'p');
    await expect(tray).toBeVisible();
    await expect(tray).toBeFocused();
    await expect(tool(page, 'pen')).toHaveAttribute('aria-pressed', 'true');
    await press(page, 'h');
    await expect(tool(page, 'mark')).toHaveAttribute('aria-pressed', 'true');
    await expect(said(page)).toHaveText('Marker');
    await press(page, 'Control+e', 'Alt+e');
    await expect(tool(page, 'mark')).toHaveAttribute('aria-pressed', 'true');
    await press(page, 'l');
    await expect(tool(page, 'laser')).toHaveAttribute('aria-pressed', 'true');
    await press(page, 'c', 'd');
    await expect(tool(page, 'curtain')).toBeDisabled();
    await press(page, 'Escape');
    await expect(part(page, 'board')).not.toBeVisible();
    await expect(part(page, 'curtain')).toBeVisible();
    await press(page, 'Escape');
    await expect(part(page, 'curtain')).not.toBeVisible();
    await expect(tray).toBeVisible();
    await press(page, 'Escape');
    await expect(tray).not.toBeVisible();
    await expect(page.locator('[data-lesson-deck]')).toBeFocused();

    await page.locator('.lesson-pen').focus();
    await press(page, 'Enter');
    await expect(tray).toBeFocused();
    await press(page, 'ArrowRight', 'ArrowRight');
    expect(await at(page)).toBe('2 / 16');
    await press(page, 'p');
    await expect(tray).not.toBeVisible();
    await expect(page.locator('.lesson-pen')).toBeFocused();
});

test('with the overview open nothing of the pen acts', async ({ page }) => {
    await open(page, { hash: '#s=3' });
    await press(page, 'p');
    await draw(page, ...LINE);
    const drawn = await ink(page);
    await press(page, 'o');
    await expect(part(page, 'over')).toBeVisible();
    await press(page, 'z', 'Delete', 'd', 'p');
    await expect(part(page, 'tray')).toBeVisible();
    await expect(part(page, 'board')).not.toBeVisible();
    await press(page, 'Escape');
    await expect(part(page, 'over')).not.toBeVisible();
    await expect(part(page, 'tray')).toBeVisible();
    expect(await ink(page)).toBe(drawn);
    await press(page, 'z');
    expect(await ink(page)).toBe(0);
});

test('the pen does not open behind the list of slides', async ({ page }) => {
    await open(page, { hash: '#s=3' });
    await press(page, 'o');
    await expect(part(page, 'over')).toBeVisible();
    await page.evaluate(() => document.querySelector('.lesson-pen').click());
    await expect(part(page, 'tray')).not.toBeVisible();
    await press(page, 'Escape');
    await part(page, 'back').click();
    expect(await at(page)).toBe('2 / 16');
});

test('the pointer leaves a red trail that is kept nowhere', async ({ page }) => {
    await open(page);
    await press(page, 'p', 'l');
    await draw(page, [0.3, 0.5], [0.6, 0.5]);
    expect((await colourAt(page, [0.58, 0.5], 1))[0]).toBeGreaterThan(200);
    await expect.poll(async () => (await colourAt(page, [0.45, 0.5], 1))[3], { timeout: 3000 }).toBe(0);
    expect(await ink(page)).toBe(0);
    await expect(tool(page, 'undo')).toBeDisabled();
});

test('the bars stay while the tray is open', async ({ page }) => {
    await page.clock.install();
    await open(page);
    await press(page, 'p');
    await page.clock.runFor(4000);
    await expect(page.locator('[data-lesson-deck]')).not.toHaveClass(/is-idle/);
    await press(page, 'p');
    await page.clock.runFor(4000);
    await expect(page.locator('[data-lesson-deck]')).toHaveClass(/is-idle/);
});

test('a palm that spreads while it rubs gives back what it took', async ({ page }) => {
    await open(page);
    await looseCapture(page);
    await press(page, 'p');
    await pointer(page, 'pointerdown', [0.2, 0.3]);
    await pointer(page, 'pointermove', [0.6, 0.3]);
    await pointer(page, 'pointerup', [0.6, 0.3]);
    const drawn = await ink(page);
    await tool(page, 'rub').click();
    const rub = async (first, then) => {
        await pointer(page, 'pointerdown', [0.3, 0.3], { width: first, height: first });
        await pointer(page, 'pointermove', [0.4, 0.3], { width: then, height: then });
        await pointer(page, 'pointerup', [0.4, 0.3], { width: then, height: then });
        await settle(page);

        return ink(page);
    };

    expect(await rub(90, 90)).toBe(drawn);
    expect(await rub(10, 90)).toBe(drawn);
    await press(page, 'z');
    expect(await ink(page)).toBe(0);
    await press(page, 'Shift+Z');
    expect(await ink(page)).toBe(drawn);
    expect(await rub(10, 10)).toBeLessThan(drawn);
});

test('the slide stays where it is when the pen opens on a phone', async ({ page }) => {
    await open(page, { size: [390, 844] });
    const top = () => page.locator('.ls-on .ls-slide').evaluate((slide) => Math.round(slide.getBoundingClientRect().top));
    const before = await top();
    await page.locator('[data-pen]:visible').first().click();
    await expect(page.locator('[data-lesson-deck]')).toHaveClass(/is-pen/);
    expect(await top()).toBe(before);
    await expect(page.locator('.lesson-top')).toBeHidden();
    await press(page, 'p');
    await expect(page.locator('[data-lesson-deck]')).not.toHaveClass(/is-pen/);
    expect(await top()).toBe(before);
});

test('a cancelled touch, a palm and a finger after a pen', async ({ page }) => {
    await open(page);
    await looseCapture(page);
    await press(page, 'p');
    await pointer(page, 'pointerdown', [0.2, 0.3]);
    await pointer(page, 'pointermove', [0.4, 0.3]);
    await pointer(page, 'pointercancel', [0.4, 0.3]);
    const cancelled = await ink(page);
    expect(cancelled).toBeGreaterThan(500);
    await pointer(page, 'pointermove', [0.4, 0.8]);
    expect(await ink(page)).toBe(cancelled);

    await pointer(page, 'pointerdown', [0.2, 0.6], { width: 90 });
    await pointer(page, 'pointermove', [0.4, 0.6], { width: 90 });
    await pointer(page, 'pointerup', [0.4, 0.6], { width: 90 });
    await pointer(page, 'pointerdown', [0.2, 0.6], { button: 2 });
    await pointer(page, 'pointerup', [0.4, 0.6], { button: 2 });
    expect(await ink(page)).toBe(cancelled);

    await pointer(page, 'pointerdown', [0.2, 0.7], { pointerId: 9, pointerType: 'pen' });
    await pointer(page, 'pointermove', [0.4, 0.7], { pointerId: 9, pointerType: 'pen' });
    await pointer(page, 'pointerup', [0.4, 0.7], { pointerId: 9, pointerType: 'pen' });
    const penned = await ink(page);
    expect(penned).toBeGreaterThan(cancelled);
    const finger = async () => {
        await pointer(page, 'pointerdown', [0.6, 0.6]);
        await pointer(page, 'pointermove', [0.8, 0.6]);
        await pointer(page, 'pointerup', [0.8, 0.6]);
    };
    await finger();
    expect(await ink(page)).toBe(penned);
    await tool(page, 'pen').click();
    await finger();
    expect(await ink(page)).toBeGreaterThan(penned);

    await pointer(page, 'pointerdown', [0.3, 0.7], { pointerId: 9, pointerType: 'pen', button: 5, buttons: 32 });
    await pointer(page, 'pointerup', [0.3, 0.7], { pointerId: 9, pointerType: 'pen', button: 5 });
    await settle(page);
    expect((await colourAt(page, [0.3, 0.7]))[3]).toBe(0);
});

test('two hands draw two lines at once and a change of slide ends them', async ({ page }) => {
    await open(page, { hash: '#s=3' });
    await looseCapture(page);
    await press(page, 'p');
    await pointer(page, 'pointerdown', [0.2, 0.2], { pointerId: 1 });
    await pointer(page, 'pointerdown', [0.2, 0.8], { pointerId: 2 });
    await pointer(page, 'pointermove', [0.5, 0.2], { pointerId: 1 });
    await pointer(page, 'pointermove', [0.5, 0.8], { pointerId: 2 });
    await press(page, 'End');
    expect(await ink(page)).toBe(0);
    await pointer(page, 'pointermove', [0.8, 0.2], { pointerId: 1 });
    await page.evaluate(() => {
        location.hash = '#s=3';
    });
    await expect.poll(() => ink(page)).toBeGreaterThan(0);
    expect((await colourAt(page, [0.3, 0.2]))[3]).toBe(255);
    expect((await colourAt(page, [0.3, 0.8]))[3]).toBe(255);
    expect((await colourAt(page, [0.7, 0.2]))[3]).toBe(0);
});

test.describe('with a finger', () => {
    test.use({ hasTouch: true });

    const swipe = async (page, [x, y], across) => {
        const client = await page.context().newCDPSession(page);
        await client.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });

        for (let step = 1; step <= 6; step += 1) {
            await client.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + (across * step) / 6, y }] });
        }

        await client.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        await client.detach();
        await settle(page);
    };

    for (const size of [[390, 844], [1600, 900]]) {
        test(`a swipe draws with the pen and moves the lesson after it, ${size.join('x')}`, async ({ page }) => {
            await open(page, { size });
            await page.locator('[data-pen]:visible').tap();
            const shape = await part(page, 'surface').boundingBox();
            await swipe(page, [300, 300], -200);
            expect(await at(page)).toBe('1 / 16');
            const drawn = await ink(page);
            expect(drawn).toBeGreaterThan(300);
            await tool(page, 'done').tap();
            await settle(page);
            const after = await part(page, 'surface').boundingBox();
            expect([after.x, after.y, after.width]).toEqual([shape.x, shape.y, shape.width]);
            expect(await ink(page)).toBe(drawn);
            await swipe(page, [300, 300], -200);
            expect(await at(page)).toBe('2 / 16');
        });
    }
});

test('the tray fits every screen with targets that a finger can press', async ({ page }) => {
    const faults = (size, least) => page.evaluate(([width, height, small]) => {
        const nodes = [...document.querySelectorAll('.lesson-tray button, .lesson-grounds button, .lesson-grip button')].filter((node) => node.getClientRects().length > 0);
        const boxes = nodes.map((node) => [node.getAttribute('aria-label') ?? node.textContent.trim(), node.getBoundingClientRect()]);
        const found = document.documentElement.scrollWidth > width ? ['the page scrolls sideways'] : [];

        boxes.forEach(([name, box], index) => {
            if (box.left < 0 || box.right > width || box.top < 0 || box.bottom > height) {
                found.push(`${name} is cut`);
            }

            if (box.width < small || box.height < small) {
                found.push(`${name} is small`);
            }

            boxes.slice(index + 1).forEach(([other, next]) => {
                if (box.right > next.left + 0.1 && next.right > box.left + 0.1 && box.bottom > next.top + 0.1 && next.bottom > box.top + 0.1) {
                    found.push(`${name} lies over ${other}`);
                }
            });
        });

        return { found, count: boxes.length, names: boxes.filter(([name]) => !name).length };
    }, [...size, least]);

    for (const size of SIZES) {
        const least = size[0] >= 1600 ? 56 : size[0] < 768 || size[1] <= 480 ? 44 : 48;
        await open(page, { size, hash: '#s=3' });
        await press(page, 'p');
        const stage = await part(page, 'stage').boundingBox();
        const tray = await part(page, 'tray').boundingBox();

        if (size[0] > 640) {
            expect(stage.y + stage.height, `${size}`).toBeLessThanOrEqual(tray.y + 1);
        }

        for (const keys of [[], ['h'], ['d'], ['Escape', 'c']]) {
            await press(page, ...keys);
            expect(await faults(size, least), `${size} ${keys}`).toMatchObject({ found: [], names: 0 });
        }

        if (await tool(page, 'palette').isVisible()) {
            await tool(page, 'palette').click();
            expect(await faults(size, least), `${size} colours`).toMatchObject({ found: [], names: 0 });
            await page.locator('[data-of="mark"][data-colour="pink"]').click();
            await expect(tool(page, 'palette')).toBeVisible();
            await expect(said(page)).toHaveText('Pushti');
        }
    }
});

test('the cookie notice never covers the tray', async ({ page }) => {
    for (const size of [[320, 640], [390, 844], [844, 390], [1024, 768], [1366, 641]]) {
        await open(page, { size, consent: false });
        await expect(page.locator('#cookieConsentBanner')).toBeVisible();
        await page.locator('[data-pen]:visible').click();
        const notice = await page.locator('.edugames-cookie-consent__card').boundingBox();
        const lowest = await page.locator('.lesson-tray button:visible').evaluateAll((nodes) => Math.max(...nodes.map((node) => node.getBoundingClientRect().bottom)));
        expect(lowest, `${size}`).toBeLessThanOrEqual(notice.y + 1);
        await page.evaluate(() => localStorage.clear());
    }
});

test('the ink, the tray and the curtain are not printed', async ({ page }) => {
    await open(page);
    await press(page, 'p');
    await draw(page, ...LINE);
    await press(page, 'c');
    await page.emulateMedia({ media: 'print' });

    for (const selector of ['.lesson-ink', '.lesson-surface canvas', '.lesson-curtain', '.lesson-tray', '[data-pen]', '.lesson-next']) {
        expect(await page.locator(selector).evaluateAll((nodes) => nodes.filter((node) => node.getClientRects().length > 0).length), selector).toBe(0);
    }

    await page.emulateMedia({ media: 'screen' });
    await settle(page);
    expect(await ink(page)).toBeGreaterThan(0);
});

test('ink stays where it was written when a phone slide only grows downwards, and each layout has its own', async ({ page }) => {
    await open(page, { size: [390, 700], hash: '#s=9' });
    await press(page, 'p');
    await draw(page, [0.2, 0.3], [0.8, 0.3]);
    const line = () => page.locator('.lesson-surface canvas').first().evaluate((canvas) => {
        const scale = canvas.width / canvas.clientWidth;
        const { data } = canvas.getContext('2d').getImageData(Math.round(canvas.width / 2), 0, 1, canvas.height);
        const rows = Array.from({ length: canvas.height }, (_, row) => data[row * 4 + 3]).flatMap((value, row) => (value > 0 ? [row / scale] : []));

        return rows.length === 0 ? null : rows[Math.floor(rows.length / 2)];
    });
    const before = await line();
    const height = (await part(page, 'surface').boundingBox()).height;
    expect(before).toBeGreaterThan(0);
    await page.setViewportSize({ width: 390, height: 844 });
    await settle(page);
    expect((await part(page, 'surface').boundingBox()).height).toBeGreaterThan(height * 1.1);
    expect(Math.abs(await line() - before)).toBeLessThanOrEqual(1);

    for (const size of [[768, 1024], [1600, 900]]) {
        await page.setViewportSize({ width: size[0], height: size[1] });
        await settle(page);
        expect(await ink(page), size.join('x')).toBe(0);
        await draw(page, ...LINE);
        expect(await ink(page)).toBeGreaterThan(0);
    }

    await page.setViewportSize({ width: 390, height: 700 });
    await settle(page);
    expect(Math.abs(await line() - before)).toBeLessThanOrEqual(1);
    await tool(page, 'undo').click();
    expect(await ink(page)).toBe(0);
});

test.describe('two fingers', () => {
    test.use({ hasTouch: true });

    const touches = async (page) => {
        const client = await page.context().newCDPSession(page);

        return (type, ...points) => client.send('Input.dispatchTouchEvent', { type, touchPoints: points.map(([x, y], id) => ({ x, y, id })) });
    };
    const openAll = async (page) => {
        while (await page.locator('.ls-on .ls-later').count() > 0) {
            await press(page, 'ArrowRight');
        }

        await page.evaluate(() => window.scrollTo(0, 0));
        await settle(page);
    };
    const pageTop = (page) => page.evaluate(() => document.scrollingElement.scrollTop);

    test('scroll a tall slide and take the begun line back, one finger draws', async ({ page }) => {
        await open(page, { size: [360, 740], hash: '#s=7', name: 'scenes' });
        await openAll(page);
        await page.locator('[data-pen]:visible').tap();
        const touch = await touches(page);
        await touch('touchStart', [100, 500]);
        await touch('touchMove', [110, 490]);
        await touch('touchStart', [110, 490], [220, 500]);

        for (let step = 1; step <= 6; step += 1) {
            await touch('touchMove', [110, 490 - step * 20], [220, 500 - step * 20]);
        }

        await settle(page);
        expect(await pageTop(page)).toBeGreaterThan(80);
        await touch('touchEnd');
        await settle(page);
        expect(await ink(page)).toBe(0);
        await expect(tool(page, 'undo')).toBeDisabled();

        const scrolled = await pageTop(page);
        await touch('touchStart', [100, 300]);
        await touch('touchMove', [140, 360]);
        await touch('touchMove', [200, 420]);
        await touch('touchEnd');
        await settle(page);
        expect(await ink(page)).toBeGreaterThan(200);
        expect(await pageTop(page)).toBe(scrolled);
        expect(await at(page)).toBe('7 / 17');
    });

    test('draw two lines when the second comes late or nothing can scroll', async ({ page }) => {
        await open(page, { size: [360, 740], hash: '#s=7', name: 'scenes' });
        await openAll(page);
        await page.locator('[data-pen]:visible').tap();
        const touch = await touches(page);
        const lines = async (wait) => {
            await touch('touchStart', [100, 300]);
            await page.waitForTimeout(wait);
            await touch('touchStart', [100, 300], [220, 300]);
            await touch('touchMove', [100, 360], [220, 360]);
            await touch('touchMove', [100, 400], [220, 400]);
            await touch('touchEnd');
            await settle(page);
        };
        await lines(260);
        expect(await ink(page)).toBeGreaterThan(300);
        expect(await pageTop(page)).toBe(0);

        await open(page, { size: [390, 844], hash: '#s=3' });
        await page.locator('[data-pen]:visible').tap();
        await lines(0);
        expect(await ink(page)).toBeGreaterThan(300);
    });

    test('the board is not scrolled and the eraser gives back what it began to take', async ({ page }) => {
        await open(page, { size: [360, 740], hash: '#s=7', name: 'scenes' });
        await openAll(page);
        await page.locator('[data-pen]:visible').tap();
        const touch = await touches(page);
        await touch('touchStart', [100, 400]);
        await touch('touchMove', [180, 400]);
        await touch('touchMove', [260, 400]);
        await touch('touchEnd');
        await settle(page);
        const whole = await ink(page);
        await tool(page, 'rub').tap();
        await touch('touchStart', [180, 400]);
        await touch('touchMove', [190, 400]);
        await touch('touchStart', [190, 400], [260, 480]);
        await touch('touchMove', [190, 380], [260, 460]);
        await touch('touchEnd');
        await settle(page);
        await page.evaluate(() => window.scrollTo(0, 0));
        await settle(page);
        expect(await ink(page)).toBe(whole);
    });
});

test('ink over a card that scrolls moves with its text', async ({ page }) => {
    await open(page, { size: [667, 331], hash: '#s=16', name: 'scenes' });
    const panel = page.locator('.ls-on .ls-panel');
    await panel.evaluate((node) => {
        node.scrollTop = 0;
    });
    await press(page, 'p');
    await settle(page);
    const box = await panel.boundingBox();
    const surface = await part(page, 'surface').boundingBox();
    const shape = (x, y) => [(x - surface.x) / surface.width, (y - surface.y) / surface.height];
    const [left, low] = [box.x + box.width * 0.3, box.y + box.height * 0.7];
    await draw(page, shape(left, low), shape(left + 120, low));
    await draw(page, shape(Math.max(surface.x + 4, box.x - 60), low), shape(Math.max(surface.x + 30, box.x - 20), low));
    const over = (y, x = left + 60) => colourAt(page, shape(x, y)).then((colour) => colour[3]);
    const beside = Math.max(surface.x + 17, box.x - 40);
    expect(await over(low)).toBeGreaterThan(0);
    expect(await over(low, beside)).toBeGreaterThan(0);

    const moved = await panel.evaluate((node) => {
        node.scrollTop = 40;

        return node.scrollTop;
    });
    expect(moved).toBe(40);
    await settle(page);
    expect(await over(low)).toBe(0);
    expect(await over(low - 40)).toBeGreaterThan(0);
    expect(await over(low, beside)).toBeGreaterThan(0);

    await draw(page, shape(left, low), shape(left + 120, low));
    await panel.evaluate((node) => {
        node.scrollTop = 0;
    });
    await settle(page);
    expect(await over(low)).toBeGreaterThan(0);
});
