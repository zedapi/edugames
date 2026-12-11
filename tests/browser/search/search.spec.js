import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PUBLIC = path.resolve(HERE, '../../../public');
const FIXTURES = path.join(HERE, '.artifacts/fixtures');

async function serve(page) {
    const images = [];
    await page.route('**/*', (route) => {
        const url = new URL(route.request().url());
        if (url.pathname === '/cover.webp') {
            const bytes = readFileSync(path.join(FIXTURES, 'cover.webp'));
            images.push({ path: url.pathname, bytes: bytes.length });
            const range = route.request().headers().range?.match(/^bytes=(\d+)-(\d*)$/);
            if (range) {
                const start = Number(range[1]);
                const end = range[2] ? Math.min(Number(range[2]), bytes.length - 1) : bytes.length - 1;
                return route.fulfill({ status: 206, headers: { 'Content-Type': 'image/webp', 'Content-Range': `bytes ${start}-${end}/${bytes.length}`, 'Accept-Ranges': 'bytes' }, body: bytes.subarray(start, end + 1) });
            }
            return route.fulfill({ body: bytes, contentType: 'image/webp' });
        }
        if (url.pathname === '/broken.webp') {
            images.push({ path: url.pathname, bytes: 0 });
            return route.fulfill({ status: 404, body: '' });
        }
        if (url.pathname === '/api/search') {
            return route.fulfill({ path: path.join(FIXTURES, 'dropdown.json'), contentType: 'application/json' });
        }
        if (url.pathname === '/uz/search') {
            const type = url.searchParams.get('type');
            const query = url.searchParams.get('q');
            const fixture = query === 'unfindabletopic' ? 'empty' : type === 'games' ? `games-${url.searchParams.get('page') || '1'}` : type === 'library' ? 'library-1' : 'all';
            return route.fulfill({ path: path.join(FIXTURES, `${fixture}.html`), contentType: 'text/html' });
        }
        const file = path.resolve(PUBLIC, `.${decodeURIComponent(url.pathname)}`);
        if (url.origin === 'http://localhost' && file.startsWith(`${PUBLIC}${path.sep}`) && existsSync(file) && statSync(file).isFile()) {
            return route.fulfill({ path: file });
        }
        return route.fulfill({ status: 404, body: '' });
    });
    return images;
}

for (const width of [1440, 1024, 768, 390]) {
    for (const scheme of ['light', 'dark']) {
        test(`blocks, fallback and navigation at ${width} in ${scheme}`, async ({ page }, testInfo) => {
            await page.setViewportSize({ width, height: 900 });
            await page.emulateMedia({ colorScheme: scheme });
            const images = await serve(page);
            await page.goto('http://localhost/uz/search?q=fizika');
            await page.waitForFunction(() => window.Alpine !== undefined);
            await expect(page.locator('[x-show="loaded"]')).toBeHidden();
            const consent = page.getByRole('button', { name: 'Tushunarli' });
            if (await consent.isVisible()) await consent.click();
            await expect(page.locator('html')).toHaveClass(scheme === 'dark' ? /dark/ : /^(?!.*\bdark\b).*$/);
            await expect(page.getByRole('link', { name: /Kutubxona \(24\)/ })).toBeVisible();
            await expect(page.getByRole('heading', { name: /Kutubxona \(24\)/ })).toBeVisible();
            const broken = page.locator('img[src="http://localhost/broken.webp"]');
            const placeholder = broken.locator('..');
            await placeholder.scrollIntoViewIfNeeded();
            await expect(broken).toBeHidden();
            const valid = page.locator('img[src^="http://localhost/cover.webp"]').first();
            await valid.scrollIntoViewIfNeeded();
            await expect.poll(() => valid.evaluate((img) => img.naturalWidth)).toBeGreaterThan(0);
            const box = await placeholder.boundingBox();
            expect(box.width).toBe(96);
            expect(box.height).toBe(136);
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
            expect(images.length).toBeLessThanOrEqual(21);
            expect(images.reduce((sum, image) => sum + image.bytes, 0)).toBeLessThanOrEqual(300_000);
            expect(images.find((image) => image.path === '/cover.webp').bytes).toBeLessThanOrEqual(20_000);
            for (const element of await page.locator('main input:visible, main button:visible, main nav a:visible').all()) {
                const bounds = await element.boundingBox();
                expect(bounds.x).toBeGreaterThanOrEqual(0);
                expect(bounds.x + bounds.width).toBeLessThanOrEqual(width);
            }
            await page.screenshot({ path: testInfo.outputPath(`search-${width}-${scheme}.png`), fullPage: true });
            await page.getByRole('link', { name: /O'yinlar: Barcha 24 ta natija/ }).click();
            await expect(page.getByRole('link', { name: /Keyingi/ })).toBeVisible();
            await page.getByRole('link', { name: /Keyingi/ }).click();
            await expect(page.getByRole('link', { name: /Oldingi/ })).toBeVisible();
        });
    }
}

test('shows suggestions for an empty search', async ({ page }) => {
    await serve(page);
    await page.goto('http://localhost/uz/search?q=unfindabletopic');
    await expect(page.getByText('Hech narsa topilmadi')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Kutubxona' }).first()).toBeVisible();
});

test('the header dropdown shows results and their true total', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await serve(page);
    await page.goto('http://localhost/uz/search?q=fizika');
    const input = page.getByRole('combobox').filter({ visible: true }).first();
    await input.fill('fizika');
    const panel = page.locator('.header-global-search__panel:visible').first();
    await expect(panel.getByRole('link', { name: /Barcha 49 ta natija/ })).toBeVisible();
    await expect(panel.getByText(/Fizika/).first()).toBeVisible();
});

test('a full library page stays within the cover request and byte budget', async ({ page }) => {
    const images = await serve(page);
    await page.goto('http://localhost/uz/search?q=fizika&type=library&page=1');
    await expect(page.locator('[x-show="loaded"]')).toBeHidden();
    const consent = page.getByRole('button', { name: 'Tushunarli' });
    if (await consent.isVisible()) await consent.click();
    for (const image of await page.locator('main img[src^="http://localhost/cover.webp"]').all()) {
        await image.scrollIntoViewIfNeeded();
        await expect.poll(() => image.evaluate((img) => img.naturalWidth)).toBeGreaterThan(0);
    }
    expect(images.length).toBeLessThanOrEqual(20);
    expect(images.filter((image) => image.path === '/cover.webp')).toHaveLength(19);
    expect(images.every((image) => image.bytes <= 15_000)).toBe(true);
    expect(images.reduce((sum, image) => sum + image.bytes, 0)).toBeLessThanOrEqual(300_000);
    const status = await page.evaluate(async () => (await fetch('/cover.webp', { headers: { Range: 'bytes=0-9' } })).status);
    expect(status).toBe(206);
});
