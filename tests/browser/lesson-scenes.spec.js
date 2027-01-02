import { readFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';
import { expect, test } from '@playwright/test';
import { ORIGIN, answer, measureLesson } from '../../scripts/check-lesson.mjs';
import { viteTags } from './support/play-page.mjs';

const FIXTURE = JSON.parse(readFileSync(new URL('./support/lesson-present.fixture.json', import.meta.url), 'utf8'));
const PHONE = [360, 740];
const LAPTOP = [1366, 768];
const SLIDE = { cards: 2, frame: 3, think: 4, explain: 5, steps: 6, mistake: 7, open: 8, line: 9, bar: 10, jumps: 13 };
const COUNT = 17;
const PART = { share: 2, add: 3, circles: 4, take: 5, hundred: 6, area: 7, around: 8, division: 9, rest: 10, round: 11, middle: 12 };
const PARTS = 15;
const EIGHT = 16;

const html = ({ scripts = true, lesson = 'scenes' } = {}) => `<!doctype html><html lang="uz" class="lesson-page${scripts ? ' lesson-live' : ''}"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
${viteTags(FIXTURE.entries, { scripts })}</head><body>${FIXTURE[lesson]}${FIXTURE.notice}</body></html>`;

async function open(page, number, { size = LAPTOP, motion = 'reduce', scripts = true, lesson = 'scenes', live = null } = {}) {
    await page.setViewportSize({ width: size[0], height: size[1] });
    await page.emulateMedia({ reducedMotion: motion });
    await page.addInitScript(() => localStorage.setItem('edugames:cookie-consent', JSON.stringify({ version: '9999', analytics: false })));
    await page.route('**/*', answer(html({ scripts, lesson })));

    if (live !== null) {
        await page.route('**/live-*.js', live);
    }

    await page.goto(`${ORIGIN}/lesson#s=${number}`);

    if (scripts) {
        await page.waitForSelector(`.ls-on[data-slide="${number}"]`);
    }
}

const at = (page) => page.locator('[data-part="count"]').textContent();
const current = (page, selector) => page.locator(`.ls-on ${selector}`);
const told = (page) => current(page, '.ls-say');
const why = (page) => current(page, '.ls-foot .ls-why');
const choice = (page, text) => current(page, '.sc-choice').getByText(text, { exact: true });
const keysOf = (page, start) => current(page, `.ls-screen-only .sc-part[data-key^="${start}"]:not(.sc-out)`).count();
const middle = async (locator) => {
    const box = await locator.boundingBox();

    return [box.x + box.width / 2, box.y + box.height / 2];
};

async function drag(page, from, till) {
    await page.mouse.move(...from);
    await page.mouse.down();
    await page.mouse.move((from[0] + till[0]) / 2, (from[1] + till[1]) / 2, { steps: 4 });
    await page.mouse.move(...till, { steps: 4 });
    await page.mouse.up();
}

test('every slide with a live scene fits at every size', async ({ browser }) => {
    const slides = [...FIXTURE.scenes.matchAll(/data-slide="(\d+)" data-kind="(\w+)"/g)].map(([, number, kind]) => `${kind}-${number}`);

    expect(slides).toHaveLength(COUNT);
    expect(await measureLesson(browser, { full: html(), slides })).toEqual([]);
});

test('without the file of the tools the lesson still goes on and explains', async ({ page }) => {
    await open(page, SLIDE.cards, { live: (route) => route.abort() });
    await current(page, '[data-card]').first().click();
    await expect(current(page, '.ls-back').first()).toBeVisible();
    await page.evaluate((number) => {
        location.hash = `#s=${number}`;
    }, SLIDE.frame);
    await expect(why(page)).toBeVisible();
    await expect(why(page)).not.toHaveClass(/ls-later/);
    await expect(why(page)).toContainText('8 + 2 + 4 = 14');
    await page.keyboard.press('ArrowRight');
    expect(await at(page)).toBe(`${SLIDE.frame + 1} / ${COUNT}`);
});

test('a slow file of the tools never shows all slides at once', async ({ page }) => {
    let arrive = null;
    const gate = new Promise((resolve) => {
        arrive = resolve;
    });
    const opening = open(page, SLIDE.frame, { live: (route) => gate.then(() => route.fallback()) });
    await page.waitForFunction(() => location.pathname === '/lesson' && performance.getEntriesByType('navigation')[0]?.loadEventEnd > 0);
    await expect(page.locator('.ls-frame:visible')).toHaveCount(1);
    arrive();
    await opening;
    await expect(page.locator('.ls-frame:visible')).toHaveCount(1);
});

for (const [lesson, size] of [['scenes', LAPTOP], ['tools', LAPTOP], ['parts', LAPTOP], ['tools', PHONE]]) {
    test(`every task is solved with motion on and no script error, ${lesson} ${size.join(' x ')}`, async ({ page }) => {
        const faults = [];
        page.on('pageerror', (error) => faults.push(error.message));
        const numbers = [...FIXTURE[lesson].matchAll(/data-slide="(\d+)" data-kind="build"/g)].map(([, number]) => Number(number));
        expect(numbers.length).toBeGreaterThan(1);
        await open(page, numbers[0], { size, lesson, motion: 'no-preference' });

        for (const number of numbers) {
            await page.evaluate((target) => {
                location.hash = `#s=${target}`;
            }, number);
            await page.waitForSelector(`.ls-on[data-slide="${number}"] .ls-drawn`);
            await expect(why(page)).toHaveClass(/ls-later/);

            for (let press = 0; press < 40 && await why(page).evaluate((node) => node.classList.contains('ls-later')); press += 1) {
                await page.keyboard.press('ArrowRight');
            }

            await expect(why(page)).not.toHaveClass(/ls-later/);
            expect(await page.locator('[data-part="count"]').textContent()).toContain(`${number} / `);
        }

        expect(faults).toEqual([]);
    });
}

test('the script and style of a lesson with three tools stay inside 40 KB over the first release', () => {
    const FIRST_RELEASE = 18864;
    const manifest = JSON.parse(readFileSync(new URL('../../public/build/manifest.json', import.meta.url), 'utf8'));
    const withImports = (key, seen = new Set()) => {
        if (!seen.has(key)) {
            seen.add(key);
            (manifest[key].imports ?? []).forEach((next) => withImports(next, seen));
        }

        return seen;
    };
    const filesOf = (keys) => new Set(keys.flatMap((key) => [...withImports(key)]).flatMap((key) => [manifest[key].file, ...(manifest[key].css ?? [])]));
    const weigh = (files) => [...files].reduce((sum, file) => sum + gzipSync(readFileSync(new URL(`../../public/build/${file}`, import.meta.url))).length, 0);
    const always = filesOf(['resources/css/lessons.css', 'resources/js/lessons/present.js', 'resources/js/lessons/live.js']);
    const tools = Object.keys(manifest).filter((key) => key.startsWith('resources/js/lessons/scenes/tools/'));
    const heaviest = tools.map((key) => weigh([...filesOf([key])].filter((file) => !always.has(file)))).sort((a, b) => b - a).slice(0, 3);

    expect(tools).toHaveLength(14);
    expect(weigh(always) + heaviest.reduce((sum, bytes) => sum + bytes, 0)).toBeLessThanOrEqual(FIRST_RELEASE + 40 * 1024);
});

const overBar = (locator) => locator.evaluateAll((nodes) => {
    const bar = document.querySelector('[data-part="bar"]').getBoundingClientRect().top;

    return nodes.map((node) => node.getBoundingClientRect()).filter((box) => box.height > 0).every((box) => box.bottom <= bar + 1);
});

for (const size of [[320, 568], [740, 360]]) {
    test(`a card opened by the key stands over the bar, ${size.join(' x ')}`, async ({ page }) => {
        await open(page, EIGHT, { size });
        await expect(current(page, '[data-card]')).toHaveCount(8);

        for (let opened = 1; opened <= 8; opened += 1) {
            await page.keyboard.press('ArrowRight');
            await expect(current(page, '[data-card]:not(.ls-shut)')).toHaveCount(opened);
            expect(await overBar(current(page, `[data-card="${opened - 1}"]`)), `card ${opened}`).toBe(true);
        }
    });
}

test('six cards fit on a phone that lies on its side', async ({ page }) => {
    await open(page, SLIDE.cards, { size: [740, 360] });
    await expect(current(page, '[data-card]')).toHaveCount(6);
    expect(await overBar(current(page, '[data-card]'))).toBe(true);
});

test('ten digits stand in one row over the bar of an upright tablet', async ({ page }) => {
    await open(page, PART.division, { lesson: 'parts', size: [768, 1024] });
    await expect(current(page, '.ls-screen-only .sc-choice')).toHaveCount(10);
    expect(await overBar(current(page, '.ls-screen-only .sc-choice'))).toBe(true);
    expect(new Set(await current(page, '.ls-screen-only .sc-choice').evaluateAll((nodes) => nodes.map((node) => Math.round(node.getBoundingClientRect().top)))).size).toBe(1);
});

test('answers longer than three signs do not stand in three columns on an upright tablet', async ({ page }) => {
    await open(page, 13, { lesson: 'sums', size: [768, 1024] });
    await expect(current(page, '.ls-three:not(.ls-brief) [data-option]')).toHaveCount(3);
    expect(new Set(await current(page, '[data-option]').evaluateAll((nodes) => nodes.map((node) => Math.round(node.getBoundingClientRect().left)))).size).toBeLessThan(3);
});

for (const size of [[1366, 768], [1920, 1080], [740, 360], [360, 740]]) {
    test(`a fraction stands in the middle of its answer button, ${size.join(' x ')}`, async ({ page }) => {
        await open(page, PART.add, { lesson: 'parts', size });
        const buttons = current(page, '.ls-screen-only .sc-choice:has(.ls-frac)');

        for (let press = 0; press < 8 && await buttons.count() === 0; press += 1) {
            await page.keyboard.press('ArrowRight');
        }

        await expect(buttons).toHaveCount(3);

        for (const [above, below] of await buttons.evaluateAll((nodes) => nodes.map((node) => {
            const [box, line, number] = [node.getBoundingClientRect(), getComputedStyle(node), node.querySelector('[data-top]').getBoundingClientRect()];

            return [number.top - box.top - parseFloat(line.borderTopWidth), box.bottom - parseFloat(line.borderBottomWidth) - number.bottom];
        }))) {
            expect(above).toBeGreaterThan(3);
            expect(below).toBeGreaterThan(3);
            expect(Math.abs(above - below)).toBeLessThan(5);
        }
    });
}

test('a thing let go outside the drawing does not stick to the mouse', async ({ page }) => {
    await open(page, SLIDE.frame, { size: LAPTOP });
    const thing = current(page, '.ls-screen-only .sc-grab').last();
    const [clientX, clientY] = await middle(thing);
    const mouse = { bubbles: true, pointerId: 1, pointerType: 'mouse', clientY };
    await thing.dispatchEvent('pointerdown', { ...mouse, button: 0, buttons: 1, clientX });
    await thing.dispatchEvent('pointermove', { ...mouse, button: -1, buttons: 0, clientX: clientX + 40 });
    await expect(page.locator('.sc-hand')).toHaveCount(0);
    await thing.dispatchEvent('pointermove', { ...mouse, button: -1, buttons: 1, clientX: clientX + 80 });
    await expect(page.locator('.sc-hand')).toHaveCount(0);
});

for (const size of [LAPTOP, PHONE]) {
    test.describe(`${size[0]} x ${size[1]}`, () => {
        test('a frame is filled by pressing alone', async ({ page }) => {
            await open(page, SLIDE.frame, { size });
            await expect(told(page)).toContainText('yana 2 ta');
            await expect(why(page)).toHaveClass(/ls-later/);

            for (let press = 0; press < 6; press += 1) {
                const [x, y] = await middle(current(page, '.ls-screen-only .sc-press[role="button"]'));
                await page.mouse.click(x, y);
            }

            await expect(why(page)).toBeVisible();
            await expect(why(page)).toContainText('8 + 2 + 4 = 14');
            await expect(current(page, '.ls-screen-only .sc-press')).toHaveCount(0);
            expect(await at(page)).toBe(`${SLIDE.frame} / ${COUNT}`);
        });

        test('a yellow counter can be dragged into the frame', async ({ page }) => {
            await open(page, SLIDE.frame, { size });
            const frame = await middle(current(page, '.ls-screen-only .sc-part[data-key="tray-0"]'));
            const shelf = await middle(current(page, '.ls-screen-only .sc-grab').last());
            await drag(page, shelf, frame);
            await expect(told(page)).toContainText('yana 1 ta');
            await drag(page, await middle(current(page, '.ls-screen-only .sc-grab').last()), [size[0] / 2, 5]);
            await expect(told(page)).toContainText('yana 1 ta');
            expect(await at(page)).toBe(`${SLIDE.frame} / ${COUNT}`);
        });

        test('a wrong landing says why and the right one goes on', async ({ page }) => {
            await open(page, SLIDE.line, { size });
            await choice(page, '17 sm').click();
            await expect(told(page)).toHaveClass(/ls-oops/);
            await expect(told(page)).toContainText("o'ngga");
            await choice(page, '77 sm').click();
            await expect(told(page)).not.toHaveClass(/ls-oops/);
            expect(await keysOf(page, 'arc-')).toBe(1);
            await choice(page, '76 sm').click();
            await expect(why(page)).toBeVisible();
            await expect(current(page, '.sc-choice')).toHaveCount(0);
        });

        test('a ten is opened before the ones are taken', async ({ page }) => {
            await open(page, SLIDE.open, { size });
            const column = (place) => current(page, `.ls-screen-only .sc-part[data-key="column-${place}"]`);
            await column(0).click({ position: { x: 12, y: 12 } });
            await expect(told(page)).toHaveClass(/ls-oops/);
            await column(1).click({ position: { x: 12, y: 12 } });
            await expect(told(page)).toContainText('7 ta olamiz');
            expect(await keysOf(page, 'ones-')).toBe(12);
            await column(0).click({ position: { x: 12, y: 12 } });
            await column(1).click({ position: { x: 12, y: 12 } });
            await expect(why(page)).toBeVisible();
        });
    });
}

test('Next alone solves every build slide and then leaves it', async ({ page }) => {
    await open(page, SLIDE.open);

    for (let number = SLIDE.open; number <= 12; number += 1) {
        expect(await at(page)).toBe(`${number} / ${COUNT}`);

        for (let press = 0; press < 12 && await why(page).evaluate((node) => node.classList.contains('ls-later')); press += 1) {
            await page.keyboard.press('ArrowRight');
        }

        await expect(why(page)).toBeVisible();
        await page.keyboard.press('ArrowRight');
    }

    expect(await at(page)).toBe(`${SLIDE.jumps} / ${COUNT}`);
});

test('the keyboard reaches the scene, Enter presses and the focus stays in it', async ({ page }) => {
    await open(page, SLIDE.bar);

    for (let press = 0; press < 20 && !await page.evaluate(() => document.activeElement?.matches('.sc-press[role="button"]')); press += 1) {
        await page.keyboard.press('Tab');
    }

    expect(await page.evaluate(() => document.activeElement.getAttribute('aria-label'))).toContain('Zuhra');
    await page.keyboard.press('Enter');
    await expect(told(page)).toContainText('Umida');
    expect(await page.evaluate(() => document.querySelector('.ls-on').contains(document.activeElement))).toBe(true);
    await current(page, '.ls-screen-only .sc-press[role="button"]').focus();
    await page.keyboard.press(' ');
    await expect(current(page, '.sc-choice')).toHaveCount(3);
    expect(await at(page)).toBe(`${SLIDE.bar} / ${COUNT}`);
});

test('Back takes the last press back, the button starts the scene again', async ({ page }) => {
    await open(page, SLIDE.frame);
    await page.keyboard.press('ArrowRight');
    await page.keyboard.press('ArrowRight');
    await expect(told(page)).toContainText('Qolgan 4 tasini');
    await page.keyboard.press('ArrowLeft');
    await expect(told(page)).toContainText('yana 1 ta');
    await page.keyboard.press('ArrowRight');
    await current(page, '.ls-again').click();
    await expect(told(page)).toContainText('yana 2 ta');
    await expect(current(page, '.ls-again')).toBeDisabled();
    expect(await at(page)).toBe(`${SLIDE.frame} / ${COUNT}`);
    await page.keyboard.press('ArrowLeft');
    expect(await at(page)).toBe(`${SLIDE.cards} / ${COUNT}`);
});

test('cards turn over and back, Next opens the next closed one', async ({ page }) => {
    await open(page, SLIDE.cards);
    const cards = current(page, '[data-card]');
    await cards.nth(1).click();
    await expect(cards.nth(1)).toHaveAttribute('aria-pressed', 'true');
    await expect(cards.nth(1).locator('.ls-back')).toBeVisible();
    await cards.nth(1).click();
    await expect(cards.nth(1)).toHaveAttribute('aria-pressed', 'false');
    await cards.nth(0).click();
    await page.keyboard.press('ArrowRight');
    await expect(cards.nth(1)).not.toHaveClass(/ls-shut/);
    await expect(current(page, '.ls-shut')).toHaveCount(4);

    for (let press = 0; press < 4; press += 1) {
        await page.keyboard.press('ArrowRight');
    }

    await expect(current(page, '.ls-shut')).toHaveCount(0);
    expect(await at(page)).toBe(`${SLIDE.cards} / ${COUNT}`);
    await page.keyboard.press('ArrowRight');
    expect(await at(page)).toBe(`${SLIDE.frame} / ${COUNT}`);
});

test('the scene follows the presses of other slides', async ({ page }) => {
    await open(page, SLIDE.steps);
    expect(await keysOf(page, 'arc-')).toBe(0);
    await page.keyboard.press('ArrowRight');
    expect(await keysOf(page, 'arc-')).toBe(1);
    await page.keyboard.press('ArrowRight');
    expect(await keysOf(page, 'arc-')).toBe(2);
    await page.keyboard.press('ArrowLeft');
    expect(await keysOf(page, 'arc-')).toBe(1);

    await open(page, SLIDE.think);
    expect(await keysOf(page, 'arc-')).toBe(0);
    await page.keyboard.press('ArrowRight');
    expect(await keysOf(page, 'arc-')).toBe(2);

    await open(page, SLIDE.mistake);
    await expect(current(page, '.ls-screen-only.ls-live')).not.toBeVisible();
    await page.keyboard.press('ArrowRight');
    await expect(current(page, '.ls-screen-only.ls-live')).toBeVisible();
    await expect(current(page, '.ls-screen-only [data-key="tag-0"]')).toHaveText('8');
});

test('an explanation plays the scene before its first line', async ({ page }) => {
    await open(page, SLIDE.explain, { motion: 'no-preference' });
    await page.keyboard.press('ArrowRight');
    await expect(page.locator('.ls-on.ls-playing')).toHaveCount(1);
    await expect(current(page, '[data-step="1"]').first()).toHaveCSS('opacity', '0');
    await expect(page.locator('.ls-playing')).toHaveCount(0);
    await expect(current(page, '[data-step="1"]').first()).toHaveCSS('opacity', '1');
    expect(await keysOf(page, 'tens-')).toBe(8);
});

test('equal jumps are drawn one by one', async ({ page }) => {
    await open(page, SLIDE.jumps);
    await expect(current(page, '[data-jump].ls-jumped')).toHaveCount(0);
    await page.keyboard.press('ArrowRight');
    await expect(current(page, '[data-jump].ls-jumped')).toHaveCount(1);
    await page.keyboard.press('ArrowRight');
    await expect(current(page, '[data-jump].ls-jumped')).toHaveCount(2);
    await page.keyboard.press('ArrowRight');
    await expect(current(page, '[data-jump].ls-jumped')).toHaveCount(5);
});

test('with motion a part travels, without it stands at once', async ({ page }) => {
    const moving = () => page.evaluate(() => document.getAnimations().filter(({ playState }) => playState === 'running').length);
    await open(page, SLIDE.frame, { motion: 'no-preference' });
    await page.keyboard.press('ArrowRight');
    expect(await moving()).toBeGreaterThan(0);
    await expect.poll(moving).toBe(0);
    await open(page, SLIDE.frame);
    await page.keyboard.press('ArrowRight');
    expect(await moving()).toBe(0);
});

test('a finger that moves inside the scene never turns the page', async ({ page }) => {
    await open(page, SLIDE.frame, { size: PHONE });
    const swipe = (selector) => page.evaluate((name) => {
        const node = document.querySelector(name);
        const touch = (x) => new Touch({ identifier: 1, target: node, clientX: x, clientY: 300 });
        node.dispatchEvent(new TouchEvent('touchstart', { touches: [touch(300)], changedTouches: [touch(300)], bubbles: true }));
        node.dispatchEvent(new TouchEvent('touchend', { touches: [], changedTouches: [touch(100)], bubbles: true }));
    }, selector);
    await swipe('.ls-on .ls-screen-only .sc-view');
    await expect(told(page)).toContainText('yana 2 ta');
    await swipe('.ls-on .ls-task');
    await expect(told(page)).toContainText('yana 1 ta');
});

test('paper shows the start of a task and the end of an explanation, cards only their fronts', async ({ page }) => {
    await open(page, SLIDE.frame);
    await page.keyboard.press('ArrowRight');
    await page.emulateMedia({ media: 'print', reducedMotion: 'reduce' });
    await page.setViewportSize({ width: 1122, height: 794 });
    const paper = (number) => page.locator(`[data-slide="${number}"] .ls-paper-only`);

    for (const number of [SLIDE.frame, SLIDE.think, SLIDE.explain, SLIDE.steps, SLIDE.mistake, SLIDE.open, SLIDE.line, SLIDE.bar]) {
        await expect(paper(number)).toBeVisible();
        await expect(page.locator(`[data-slide="${number}"] .ls-live.ls-screen-only`)).not.toBeVisible();
    }

    expect(await paper(SLIDE.frame).locator('[data-key^="dot-"]').count()).toBe(8);
    expect(await paper(SLIDE.think).locator('[data-key^="arc-"]').count()).toBe(0);
    expect(await paper(SLIDE.steps).locator('[data-key^="arc-"]').count()).toBe(2);
    expect(await page.locator('.ls-back:visible, .ls-say:visible, .ls-again:visible, .ls-foot .ls-why:visible').count()).toBe(0);
    await expect(page.locator(`[data-slide="${SLIDE.cards}"] .ls-front`).first()).toBeVisible();
    await expect(page.locator(`[data-slide="${SLIDE.jumps}"] [data-jump]`).last()).toHaveCSS('opacity', '1');
});

test('without the script the words of the picture stand in its place', async ({ page }) => {
    await open(page, 1, { scripts: false });
    await expect(page.locator(`[data-slide="${SLIDE.frame}"] .ls-alt`)).toBeVisible();
    await expect(page.locator('.ls-say:visible, .ls-again:visible, .ls-back:visible')).toHaveCount(0);
});

const TOOL = { share: 3, vases: 4, push: 5, count: 6, scale: 7, sign: 8, clock: 9, time: 10, places: 11 };
const TOOL_COUNT = 15;
const openTool = (page, number, options = {}) => open(page, number, { ...options, lesson: 'tools' });
const part = (page, key) => current(page, `.ls-screen-only .sc-part[data-key="${key}"]:not(.sc-hand)`);
const tap = async (page, key) => page.mouse.click(...await middle(part(page, key)));
const turnOf = (page, key) => part(page, key).evaluate((node) => Number(node.style.transform.match(/rotate\((-?[\d.]+)deg\)/)[1]));
const shownIn = (page, selector) => current(page, `.ls-screen-only ${selector}`);

test('the tools for sharing, measuring, weighing, time and places fit at every size', async ({ browser }) => {
    test.setTimeout(120000);
    const slides = [...FIXTURE.tools.matchAll(/data-slide="(\d+)" data-kind="(\w+)"/g)].map(([, number, kind]) => `${kind}-${number}`);

    expect(slides).toHaveLength(TOOL_COUNT);
    expect(await measureLesson(browser, { full: html({ lesson: 'tools' }), slides })).toEqual([]);
});

for (const size of [LAPTOP, PHONE]) {
    test.describe(`tools at ${size[0]} x ${size[1]}`, () => {
        test('things are shared by pressing plates, by dragging and by whole rounds', async ({ page }) => {
            await openTool(page, TOOL.share, { size });
            await tap(page, 'plate-2');
            await tap(page, 'plate-2');
            await expect(told(page)).toHaveClass(/ls-oops/);
            await expect(told(page)).toContainText("bo'sh likopchaga");
            await drag(page, await middle(part(page, 'thing-3')), await middle(part(page, 'plate-0')));
            await expect(told(page)).toContainText('4 ta');
            await expect(part(page, 'left')).toHaveText('34');

            for (const plate of [1, 3, 4, 5]) {
                await tap(page, `plate-${plate}`);
            }

            for (let round = 0; round < 5; round += 1) {
                await choice(page, 'Yana bittadan').click();
            }

            await choice(page, '30').click();
            await expect(told(page)).toContainText('Birinchi aylanadan keyin');
            await choice(page, '6').click();
            await expect(why(page)).toBeVisible();
            await expect(part(page, 'tag-5')).toHaveText('6');
        });

        test('the heap, the plates and the number left are seen at one glance', async ({ page }) => {
            await openTool(page, TOOL.share, { size });
            const boxes = await Promise.all(['left', 'thing-0', 'plate-0', 'plate-5'].map((key) => part(page, key).boundingBox()));
            const bar = await page.locator('[data-part="forward"]').boundingBox();
            expect(Math.max(...boxes.map(({ y, height }) => y + height))).toBeLessThan(bar.y);
            expect(boxes.every(({ x, width }) => x >= 0 && x + width <= size[0])).toBe(true);
        });

        test('the ruler is pushed by one press or by a drag to the right place', async ({ page }) => {
            await openTool(page, TOOL.push, { size });
            const [x, y] = await middle(part(page, 'ruler'));
            const edges = await Promise.all([0, 1].map(async (index) => (await middle(part(page, `edge-${index}`)))[0]));
            const gap = (edges[1] - edges[0]) / 6;
            await drag(page, [x, y], [x - gap * 2, y]);
            await expect(told(page)).toHaveClass(/ls-oops/);
            await expect(current(page, '.sc-choice')).toHaveCount(0);
            await drag(page, [x, y], [x + gap * 2, y + 9]);
            await expect(current(page, '.sc-choice')).toHaveCount(3);
            await current(page, '.ls-again').click();
            await tap(page, 'ruler');
            await choice(page, '8').click();
            await expect(told(page)).toContainText('Qalam uchi');
            await choice(page, '6').click();
            await expect(why(page)).toBeVisible();
            await expect(part(page, 'length')).toHaveText('6 cm');
        });

        test('gaps are counted one by one', async ({ page }) => {
            await openTool(page, TOOL.count, { size });
            const pressed = shownIn(page, '.sc-press[role="button"]');
            await expect(pressed).toHaveCount(size === PHONE ? 1 : 4);

            for (let count = 1; count <= 4; count += 1) {
                await page.mouse.click(...await middle(pressed.first()));
                expect(await keysOf(page, 'step-')).toBe(count);
            }

            await choice(page, '9').click();
            await expect(told(page)).toContainText('5 dan boshlangan');
            await choice(page, '4').click();
            await expect(why(page)).toBeVisible();
        });

        test('cubes level the balance and rewrite the line', async ({ page }) => {
            await openTool(page, TOOL.scale, { size });
            const line = () => shownIn(page, '.sc-part:is([data-key^="chip-"], [data-key^="plus-"], [data-key="sign"])').allTextContents().then((texts) => texts.join(' '));
            expect(await line()).toBe('6 + ? = 5 + 4');
            expect(await turnOf(page, 'beam')).toBe(6);
            await tap(page, 'side-right');
            await expect(told(page)).toContainText("O'ng palla og'ir");
            await tap(page, 'hand');
            expect(await line()).toBe('6 + 1 < 5 + 4');
            await drag(page, await middle(part(page, 'hand')), await middle(part(page, 'side-left')));
            expect(await turnOf(page, 'beam')).toBe(2);
            await tap(page, 'side-left');
            expect(await line()).toBe('6 + 3 = 5 + 4');
            expect(await turnOf(page, 'beam')).toBe(0);
            await expect(why(page)).toBeVisible();
        });

        test('the hands turn together by buttons and by a drag', async ({ page }) => {
            await openTool(page, TOOL.clock, { size });
            await expect(choice(page, '+1 soat')).toHaveCount(0);
            await choice(page, '+5 min').click();
            await expect(current(page, '.ls-screen-only.ls-live')).toHaveAttribute('aria-label', await told(page).textContent());
            await current(page, '.ls-again').click();
            await choice(page, '−5 min').click();
            await expect(told(page)).toContainText('oldinga yuradi');
            const before = await turnOf(page, 'hour');
            const [x, y] = await middle(part(page, 'face'));
            const radius = (await part(page, 'face').boundingBox()).width * 0.3;
            const spot = (minute) => [x + Math.sin((minute * Math.PI) / 30) * radius, y - Math.cos((minute * Math.PI) / 30) * radius];
            await page.mouse.move(...spot(40));
            await page.mouse.down();

            for (const minute of [45, 50, 55, 0, 5, 10, 14]) {
                await page.mouse.move(...spot(minute), { steps: 2 });
            }

            await page.mouse.up();
            await expect(why(page)).toBeVisible();
            await expect(part(page, 'now')).toHaveText('12:15');
            expect(await turnOf(page, 'hour') - before).toBe(17.5);
        });

        test('a figure put too early explains itself', async ({ page }) => {
            await openTool(page, TOOL.places, { size });
            await expect(current(page, '.sc-choice')).toHaveCount(10);
            await choice(page, '6').click();
            await choice(page, '7').click();
            await expect(told(page)).toHaveText("70 m da yuzlik yo'q. 7 bu o'nlik, uning xonasi keyin keladi.");

            for (const figure of ['0', '7', '0']) {
                await choice(page, figure).click();
            }

            await expect(why(page)).toBeVisible();
            await expect(part(page, 'whole')).toHaveText('6070 m');
        });
    });
}

test('Next alone solves every build slide of these tools', async ({ page }) => {
    for (const number of [TOOL.share, TOOL.push, TOOL.count, TOOL.scale, TOOL.clock, TOOL.places]) {
        await openTool(page, number);

        for (let press = 0; press < 16 && await why(page).evaluate((node) => node.classList.contains('ls-later')); press += 1) {
            await page.keyboard.press('ArrowRight');
        }

        await expect(why(page)).toBeVisible();
        expect(await at(page)).toBe(`${number} / ${TOOL_COUNT}`);
    }
});

test('with motion the beam settles after the cube has landed, without it at once', async ({ page }) => {
    await openTool(page, TOOL.scale, { motion: 'no-preference' });
    await page.keyboard.press('ArrowRight');
    expect(await keysOf(page, 'cube-left-1-')).toBe(1);
    expect(await turnOf(page, 'beam')).toBe(6);
    await expect.poll(() => turnOf(page, 'beam')).toBe(4);
    const moving = () => page.evaluate(() => document.getAnimations().filter(({ playState }) => playState === 'running').length);
    await expect.poll(moving).toBe(0);
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.keyboard.press('ArrowRight');
    expect(await turnOf(page, 'beam')).toBe(2);
    expect(await moving()).toBe(0);
});

for (const [size, least] of [[[1600, 900], 30], [PHONE, 18]]) {
    test(`no text inside the tools is under ${least} at ${size[0]} x ${size[1]}`, async ({ page }) => {
        for (const number of Object.values(TOOL)) {
            await openTool(page, number, { size });
            await expect(shownIn(page, '.sc-view text').first()).toBeVisible();
            const [text, high] = await shownIn(page, '.sc-view').evaluate((svg, wide) => {
                const unit = wide ? document.querySelector('.ls-on .ls-slide').getBoundingClientRect().width / 1600 : 1;
                const scale = svg.getScreenCTM().a / unit;

                return [...svg.querySelectorAll('text')].map((node) => [node.textContent, Number(node.getAttribute('font-size')) * scale]).sort((a, b) => a[1] - b[1])[0];
            }, size !== PHONE);
            expect(high, `slide ${number}: ${text}`).toBeGreaterThanOrEqual(least);
        }
    });
}

test('paper shows these tools at their start on tasks and done on steps', async ({ page }) => {
    await openTool(page, TOOL.share);
    await page.keyboard.press('ArrowRight');
    await page.emulateMedia({ media: 'print', reducedMotion: 'reduce' });
    await page.setViewportSize({ width: 1122, height: 794 });
    const paper = (number) => page.locator(`[data-slide="${number}"] .ls-paper-only`);

    for (const number of Object.values(TOOL)) {
        await expect(paper(number)).toBeVisible();
        await expect(page.locator(`[data-slide="${number}"] .ls-live.ls-screen-only`)).not.toBeVisible();
    }

    await expect(paper(TOOL.share).locator('[data-key="left"]')).toHaveText('36');
    await expect(paper(TOOL.vases).locator('[data-key="left"]')).toHaveText('0');
    await expect(paper(TOOL.sign).locator('[data-key="sign"]')).toHaveText('?');
    await expect(paper(TOOL.time).locator('[data-key="asked"]')).toHaveText('?');
    expect(await page.locator('.ls-say:visible, .ls-again:visible, .sc-choices:visible').count()).toBe(0);
});

const openPart = (page, name, more = {}) => open(page, PART[name], { lesson: 'parts', ...more });
const press = async (page) => page.mouse.click(...await middle(current(page, '.ls-screen-only .sc-press[role="button"]')));
const wrong = async (page, text) => {
    await expect(told(page)).toHaveClass(/ls-oops/);
    await expect(told(page)).toContainText(text);
};
const named = (page, name) => current(page, '.sc-choices').getByRole('button', { name, exact: true });

test('the slides with fractions, squares, division and rounding fit at every size', async ({ browser }) => {
    const slides = [...FIXTURE.parts.matchAll(/data-slide="(\d+)" data-kind="(\w+)"/g)].map(([, number, kind]) => `${kind}-${number}`);

    expect(slides).toHaveLength(PARTS);
    expect(await measureLesson(browser, { full: html({ lesson: 'parts' }), slides })).toEqual([]);
});

for (const size of [LAPTOP, PHONE]) {
    test.describe(`part two at ${size[0]} x ${size[1]}`, () => {
        test('things are dealt, pieces are shaded and the share is counted', async ({ page }) => {
            await openPart(page, 'share', { size });

            for (let round = 0; round < 7; round += 1) {
                await press(page);
            }

            expect(await keysOf(page, 'fill-')).toBe(2);
            await named(page, '3').click();
            await wrong(page, 'qismlar soni');
            await named(page, '10').click();
            await expect(why(page)).toBeVisible();
        });

        test('a sum of fractions is coloured and written numerator over denominator', async ({ page }) => {
            await openPart(page, 'add', { size });

            for (let piece = 0; piece < 5; piece += 1) {
                await press(page);
            }

            await expect(named(page, '5/16').locator('.ls-frac [data-top="5"][data-low="16"]')).toBeVisible();
            await named(page, '5/16').click();
            await wrong(page, '8 ta teng qismdan');
            await named(page, '5/8').click();
            await expect(why(page)).toBeVisible();
            await expect(current(page, '.ls-screen-only .sc-press')).toHaveCount(0);
        });

        test('circles are shaded and compared', async ({ page }) => {
            await openPart(page, 'circles', { size });

            for (let piece = 0; piece < 4; piece += 1) {
                await press(page);
            }

            await named(page, '<').click();
            await wrong(page, 'har biri kichikroq');
            await named(page, '>').click();
            await expect(why(page)).toBeVisible();
        });

        test('a square takes columns and cells, and no column too many', async ({ page }) => {
            await openPart(page, 'hundred', { size });
            await named(page, '0,01').click();
            await wrong(page, "yuzdan bir yo'q");

            for (let column = 0; column < 10; column += 1) {
                await named(page, '0,1').click();
            }

            await named(page, '0,1').click();
            await wrong(page, 'kataklab');

            for (let cell = 0; cell < 5; cell += 1) {
                await named(page, '0,01').click();
            }

            expect(await keysOf(page, 'column-a')).toBe(6);
            expect(await keysOf(page, 'column-b')).toBe(4);
            expect(await keysOf(page, 'cell-b')).toBe(5);
            await named(page, '<').click();
            await wrong(page, '60 va 45');
            await named(page, '>').click();
            await expect(why(page)).toBeVisible();
        });

        test('rows are laid and the way round is refused as the area', async ({ page }) => {
            await openPart(page, 'area', { size });

            for (let row = 0; row < 4; row += 1) {
                await press(page);
            }

            await named(page, '22').click();
            await wrong(page, 'atrofining uzunligi');
            await named(page, '28').click();
            await expect(why(page)).toBeVisible();
            await expect(current(page, '.ls-screen-only [data-key="calc-0"]')).toHaveText('7 · 4 = 28 dm²');
        });

        test('the zero of a quotient cannot be left out', async ({ page }) => {
            await openPart(page, 'division', { size });
            await named(page, '1').click();
            await expect(current(page, '.sc-choice')).toHaveCount(10);
            await named(page, '3').click();
            await wrong(page, "0 yozamiz, uni tashlab ketmaymiz");
            await named(page, '0').click();
            await named(page, '4').click();
            await wrong(page, 'Kichikroq raqam');
            await named(page, '2').click();
            await wrong(page, 'Kattaroq raqam');
            await named(page, '3').click();
            await expect(why(page)).toBeVisible();
            expect(await keysOf(page, 'quotient-')).toBe(3);
        });

        test('a number finds its neighbours, its side and the nearer one', async ({ page }) => {
            await openPart(page, 'round', { size });
            await named(page, '300–400').click();
            await wrong(page, 'orasida emas');
            await named(page, '200–300').click();
            await named(page, '← chapda').click();
            await wrong(page, '250 dan katta');
            await named(page, "o'ngda →").click();
            await named(page, '200').click();
            await wrong(page, '300 gacha 32');
            await named(page, '300').click();
            await expect(why(page)).toBeVisible();
        });
    });
}

test('on a wide screen the very piece that is pressed is coloured, also inside a circle', async ({ page }) => {
    await openPart(page, 'circles');
    const [x, y, r] = await page.evaluate(() => {
        const boxes = [...document.querySelectorAll('.ls-on .ls-screen-only [data-key^="piece-1-"]')].map((piece) => piece.getBoundingClientRect());
        const [left, right, top] = [Math.min(...boxes.map((box) => box.left)), Math.max(...boxes.map((box) => box.right)), Math.min(...boxes.map((box) => box.top))];

        return [(left + right) / 2, top + (right - left) / 2, (right - left) / 2];
    });
    const inside = (piece) => [x + Math.sin((Math.PI * 2 * (piece + 0.5)) / 7) * r * 0.7, y - Math.cos((Math.PI * 2 * (piece + 0.5)) / 7) * r * 0.7];
    await page.mouse.click(...inside(4));
    await expect(current(page, '.ls-screen-only [data-key="fill-1-4"]')).toHaveCount(1);
    await page.mouse.click(...inside(1));
    await expect(current(page, '.ls-screen-only [data-key="fill-1-1"]')).toHaveCount(1);
    await page.mouse.click(...inside(6));
    await wrong(page, '2 ta qism kerak');
    expect(await keysOf(page, 'fill-')).toBe(2);
});

test('Next alone solves the slides of part two', async ({ page }) => {
    for (const name of ['share', 'add', 'circles', 'hundred', 'area', 'division', 'round']) {
        await openPart(page, name);

        for (let step = 0; step < 16 && await why(page).evaluate((node) => node.classList.contains('ls-later')); step += 1) {
            await page.keyboard.press('ArrowRight');
        }

        await expect(why(page)).toBeVisible();
        expect(await at(page)).toBe(`${PART[name]} / ${PARTS}`);
    }
});

test('steps, explanations and answers move the scenes of part two', async ({ page }) => {
    await openPart(page, 'take');
    await page.keyboard.press('ArrowRight');
    expect(await keysOf(page, 'fill-')).toBe(3);
    await page.keyboard.press('ArrowRight');
    await expect(current(page, '.ls-screen-only [data-key="sum"] text')).toHaveText(['5', '9', '−', '2', '9', '=', '3', '9']);
    await openPart(page, 'around');
    await page.keyboard.press('ArrowRight');
    expect(await keysOf(page, 'side-')).toBe(4);
    await openPart(page, 'middle');
    await page.keyboard.press('ArrowRight');
    await expect(current(page, '.ls-screen-only [data-key="flag"]')).toHaveText('250 ≈ 300');
    await openPart(page, 'rest');
    await page.keyboard.press('ArrowRight');
    await expect(current(page, '.ls-screen-only [data-key="rest-2-0"]')).toHaveText('1');
});

test('with motion the brought down figure travels, without it nothing moves', async ({ page }) => {
    const moving = () => page.evaluate(() => document.getAnimations().filter(({ playState }) => playState === 'running').length);

    for (const name of ['share', 'add', 'hundred', 'area', 'division', 'round']) {
        await openPart(page, name, { motion: 'no-preference' });
        await page.keyboard.press('ArrowRight');
        expect(await moving(), name).toBeGreaterThan(0);
        await expect.poll(moving).toBe(0);
        await openPart(page, name);
        await page.keyboard.press('ArrowRight');
        expect(await moving(), name).toBe(0);
    }
});

test('no writing in part two is too small to read', async ({ page }) => {
    for (const [size, least] of [[PHONE, 18], [[1600, 900], 30]]) {
        for (const number of Object.values(PART)) {
            await page.goto('about:blank');
            await open(page, number, { lesson: 'parts', size });
            const smallest = () => page.evaluate(() => {
                const unit = window.innerWidth > 640 ? document.querySelector('.ls-on .ls-slide').getBoundingClientRect().width / 1600 : 1;
                const sizes = [...document.querySelectorAll('.ls-on .ls-screen-only .sc-view text')].filter((text) => text.textContent !== '' && text.getClientRects().length > 0).map((text) => (Number(text.getAttribute('font-size')) * text.ownerSVGElement.getScreenCTM().a) / unit);

                return sizes.length > 0 ? Math.min(...sizes) : null;
            });
            let measured = 0;

            for (let step = 0; step < 18; step += 1) {
                await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
                const found = await smallest();

                if (found !== null) {
                    measured += 1;
                    expect(found, `slide ${number} at ${size[0]} after ${step}`).toBeGreaterThanOrEqual(least - 0.1);
                }

                if (await current(page, '.ls-later:not(.ls-say)').count() === 0) {
                    break;
                }

                await page.keyboard.press('ArrowRight');
            }

            expect(measured, `slide ${number}`).toBeGreaterThan(0);
        }
    }
});

test('part two prints a task at its start and an explanation at its end', async ({ page }) => {
    await openPart(page, 'share');
    await page.keyboard.press('ArrowRight');
    await page.emulateMedia({ media: 'print', reducedMotion: 'reduce' });
    await page.setViewportSize({ width: 1122, height: 794 });
    const paper = (name) => page.locator(`[data-slide="${PART[name]}"] .ls-paper-only`);

    for (const name of Object.keys(PART)) {
        await expect(paper(name)).toBeVisible();
    }

    await expect(paper('share').locator('[data-key="left"]')).toHaveText('15');
    await expect(paper('add').locator('[data-key^="fill-"]')).toHaveCount(0);
    await expect(paper('division').locator('[data-key^="dot-"]')).toHaveCount(3);
    await expect(paper('hundred').locator('[data-key^="column-"]')).toHaveCount(0);
    await expect(paper('round').locator('[data-key="ball"]')).toHaveCount(0);
    await expect(paper('area').locator('[data-key^="row-"]')).toHaveCount(0);
    await expect(paper('around').locator('[data-key^="side-"]')).toHaveCount(4);
    await expect(paper('take').locator('[data-key^="fill-"]')).toHaveCount(3);
    await expect(page.locator('.sc-choices:visible')).toHaveCount(0);
});
