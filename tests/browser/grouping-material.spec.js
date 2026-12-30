import { expect, test } from '@playwright/test';
import { builderReady, builderState, openMaterialPage, ORIGIN, PNG } from './support/grouping-material.mjs';

const FILE = { name: 'hovli.png', mimeType: 'image/png', buffer: PNG };
const card = (page, index) => page.locator('article:has([data-group-preview])').nth(index);
const dialog = (page) => page.locator('[data-picture-dialog] [role="dialog"]');
const panel = (page) => page.locator('[data-picture-dialog] [role="tabpanel"]').filter({ visible: true });
const tile = (page, key) => panel(page).locator(`[data-picture="${key}"]`);
const field = (page, name) => page.locator(`input[type="hidden"][name="${name}"]`);
const accepted = (uuid) => ({ contentType: 'application/json', body: JSON.stringify({ data: { media_uuid: uuid, preview_url: `/uz/image/${uuid}`, original_name: `${uuid}.png`, state: 'ready' } }) });

const openBuilder = async (page, options = {}) => {
    const opened = await openMaterialPage(page, options.name ?? 'edit.uz', options);
    await builderReady(page);

    return opened;
};

test.describe('our pictures in the builder', () => {
    test('opens on the chosen picture, moves by keyboard and gives the focus back', async ({ page }) => {
        const { errors } = await openBuilder(page);
        const opener = card(page, 0).locator('[data-group-pictures]');

        await opener.focus();
        await page.keyboard.press('Enter');
        await expect(dialog(page)).toBeVisible();
        await expect(tile(page, 'savanna')).toBeFocused();
        await expect(tile(page, 'savanna')).toHaveAttribute('aria-pressed', 'true');

        await page.keyboard.press('Shift+Tab');
        await page.keyboard.press('Shift+Tab');
        await page.keyboard.press('Shift+Tab');
        await expect(page.locator('[data-picture-dialog] [role="tab"][aria-selected="true"]')).toBeFocused();
        await page.keyboard.press('ArrowRight');
        await expect(page.locator('[data-picture-dialog] [data-tab-key="seasons"]')).toBeFocused();
        await expect(panel(page)).toHaveAttribute('id', 'groupPictures-seasons');
        await page.keyboard.press('Tab');
        await expect(tile(page, '')).toBeFocused();
        await page.keyboard.press('Tab');
        await page.keyboard.press('Space');
        await expect(tile(page, 'spring')).toHaveAttribute('aria-pressed', 'true');

        for (let step = 0; step < 14; step += 1) {
            await page.keyboard.press('Tab');
            expect(await page.evaluate(() => document.querySelector('[data-picture-dialog]').contains(document.activeElement))).toBe(true);
        }

        await page.keyboard.press('Escape');
        await expect(dialog(page)).toBeHidden();
        await expect(opener).toBeFocused();
        await expect(field(page, 'groups[0][picture]')).toHaveValue('spring');
        await expect(card(page, 0).locator('[data-group-preview] img')).toHaveAttribute('src', /spring-600/);
        await expect(card(page, 0).locator('[data-group-picture-name]')).toHaveText('Bahor');
        expect(errors).toEqual([]);
    });

    test('offers the colour first in every tab and saves an empty key for it', async ({ page }) => {
        await openBuilder(page);
        await card(page, 0).locator('[data-group-pictures]').click();

        for (const tab of await page.locator('[data-picture-dialog] [role="tab"]').all()) {
            await tab.click();
            await expect(panel(page)).toHaveAttribute('id', `groupPictures-${await tab.getAttribute('data-tab-key')}`);
            await expect(panel(page).locator('[data-picture]').first()).toHaveAttribute('data-picture', '');
        }

        await tile(page, '').click();
        await page.locator('[data-picture-done]').click();
        await expect(field(page, 'groups[0][picture]')).toHaveValue('');
        await expect(field(page, 'groups[0][remove_background]')).toHaveValue('1');
        await expect(card(page, 0).locator('[data-group-preview] img')).toHaveCount(0);
    });

    test('a finished upload clears our key, ours drops the upload', async ({ page }) => {
        await openBuilder(page, { upload: (route) => route.fulfill(accepted('mine')) });

        await card(page, 0).locator('input[type="file"]').setInputFiles(FILE);
        await expect(field(page, 'groups[0][temp_background_uuid]')).toHaveValue('mine');
        await expect(field(page, 'groups[0][picture]')).toHaveValue('');

        await card(page, 0).locator('[data-group-pictures]').click();
        await tile(page, 'jungle').click();
        await page.keyboard.press('Escape');
        await expect(field(page, 'groups[0][picture]')).toHaveValue('jungle');
        await expect(field(page, 'groups[0][remove_background]')).toHaveValue('1');
        expect(await builderState(page, (builder) => builder.groups[0].tempId)).toBe('');
    });

    test('an upload that finishes late does not replace the picture chosen meanwhile', async ({ page }) => {
        let finish;
        const late = new Promise((resolve) => { finish = resolve; });
        let answered;
        const done = new Promise((resolve) => { answered = resolve; });
        await openBuilder(page, { upload: async (route) => { await late; await route.fulfill(accepted('late')); answered(); } });

        await card(page, 0).locator('input[type="file"]').setInputFiles(FILE);
        await expect(card(page, 0).locator('[data-group-picture-name]')).toHaveText(/Yuklanmoqda/);
        await card(page, 0).locator('[data-group-pictures]').click();
        await tile(page, 'polar').click();
        finish();
        await done;
        await page.waitForTimeout(150);
        await page.keyboard.press('Escape');

        await expect(field(page, 'groups[0][picture]')).toHaveValue('polar');
        await expect(card(page, 0).locator('[data-group-preview] img')).toHaveAttribute('src', /polar-600/);
        expect(await builderState(page, (builder) => [builder.groups[0].tempId, builder.groups[0].uploading])).toEqual(['', false]);
    });

    test('a failed upload leaves the earlier picture on the screen and in the form', async ({ page }) => {
        await openBuilder(page, { upload: (route) => route.fulfill({ status: 422, contentType: 'application/json', body: JSON.stringify({ message: 'Rasm qabul qilinmadi' }) }) });

        await card(page, 0).locator('input[type="file"]').setInputFiles(FILE);
        await expect(card(page, 0).locator('[data-group-picture-error]')).toHaveText('Rasm qabul qilinmadi');
        await expect(field(page, 'groups[0][picture]')).toHaveValue('savanna');
        await expect(field(page, 'groups[0][remove_background]')).toHaveValue('0');
        await expect(card(page, 0).locator('[data-group-preview] img')).toHaveAttribute('src', /savanna-600/);
    });

    test('an upload that is still being checked keeps its name, its note and the remove button', async ({ page }) => {
        await openBuilder(page, { upload: (route) => route.fulfill({ contentType: 'application/json', body: JSON.stringify({ data: { media_uuid: 'aaaaaaaa-1111-4111-8111-111111111111', preview_url: '', original_name: 'rasm.png', state: 'processing' } }) }) });
        await page.evaluate(() => {
            window.edugamesWatchTemporaryImage = async () => ({ state: 'processing', previewUrl: '', message: '' });
        });

        await card(page, 0).locator('input[type="file"]').setInputFiles(FILE);
        await expect(card(page, 0).locator('[data-group-picture-name]')).toHaveText('rasm.png');
        await expect(card(page, 0).getByText('Rasm tekshirilmoqda…')).toBeVisible();
        await card(page, 0).locator('[data-group-picture-remove]').click();
        await expect(card(page, 0).getByText('Rasm tekshirilmoqda…')).toBeHidden();
        await expect(card(page, 0).locator('[data-group-picture-name]')).toHaveText('');
        expect(await builderState(page, (builder) => builder.groups[0].tempId)).toBe('');
    });

    test('warns at both rows of one card in two groups and still saves', async ({ page }) => {
        const { posts } = await openBuilder(page);
        const warnings = page.locator('[data-same-card]:visible');

        await expect(warnings).toHaveCount(0);
        await page.locator('textarea[name="questions[1][text]"]').fill('Karta 1');
        await expect(warnings).toHaveCount(2);
        await expect(warnings.first()).toHaveText('Elementlar 1, 2 bir xil, guruhlari esa har xil');

        await page.locator('form[action*="/games"] button[type="submit"]:visible').first().click();
        await expect.poll(() => posts.length).toBe(1);
        expect(posts[0]).toContain('savanna');
    });

    test('keeps the picture and the ground in the draft', async ({ page }) => {
        await openBuilder(page);
        await page.locator('[data-ground="tea"]').click();
        await card(page, 1).locator('[data-group-pictures]').click();
        await page.locator('[data-picture-dialog] [data-tab-key="places"]').click();
        await tile(page, 'market').click();
        await page.keyboard.press('Escape');

        expect(await builderState(page, (builder) => {
            const draft = builder.buildDraftPayload();

            return [draft.metadata.ground, draft.groups.map((group) => group.picture)];
        })).toEqual(['tea', ['savanna', 'market', '']]);
        await expect(page.locator('input[name="ground"]:checked')).toHaveValue('tea');
    });

    for (const [width, height] of [[320, 640], [390, 844], [844, 390], [768, 1024], [1440, 900]]) {
        test(`the window fits ${width}x${height}`, async ({ page }) => {
            await openBuilder(page, { size: [width, height] });
            await card(page, 0).locator('[data-group-pictures]').click();
            await expect(tile(page, 'savanna')).toBeInViewport({ ratio: 0.6 });
            await page.waitForTimeout(250);

            expect(await page.evaluate(() => {
                const root = document.querySelector('[data-picture-dialog] [role="dialog"]');
                const box = root.getBoundingClientRect();
                const panel = root.querySelector('[data-picture-scroll]');
                const small = [...root.querySelectorAll('button')].filter((button) => button.offsetParent && Math.min(button.offsetWidth, button.offsetHeight) < 40);

                return {
                    inside: box.left >= 0 && box.top >= 0 && box.right <= innerWidth && box.bottom <= innerHeight,
                    sideways: panel.scrollWidth > panel.clientWidth || document.documentElement.scrollWidth > innerWidth,
                    small: small.map((button) => button.textContent.trim()),
                };
            })).toEqual({ inside: true, sideways: false, small: [] });
        });
    }
});

test.describe('the ground of the set on the play page', () => {
    const SETS = 'edugames:game:background:sets';
    const GENERAL = 'edugames:game:background';
    const standing = (page) => page.evaluate(() => document.documentElement.getAttribute('data-game-bg'));
    const uuidOf = (page) => page.evaluate(() => window.__GAME_BG__.set.id);
    const kept = (page) => page.evaluate((key) => JSON.parse(localStorage.getItem(key) ?? 'null'), SETS);
    const back = (page) => page.locator('[data-game-bg-teacher-row]');
    const choose = (page, id) => page.evaluate((chosen) => document.querySelector(`[data-game-bg-value="${chosen}"]`).click(), id);
    const openGrounds = async (page) => {
        await page.locator('[data-view-settings]').click();
        await page.locator('[data-view-panel] [data-settings-page]').click();
        await expect(page.locator('#gameBgPage')).toBeVisible();
    };

    test('follows the five steps', async ({ page }) => {
        await openMaterialPage(page, 'play-teacher');
        expect(await standing(page)).toBe('ocean');
        const id = await uuidOf(page);

        await page.evaluate(([general]) => localStorage.setItem(general, 'forest'), [GENERAL]);
        await page.reload();
        expect(await standing(page)).toBe('ocean');

        await page.evaluate(([sets, set]) => localStorage.setItem(sets, JSON.stringify({ [set]: 'tea' })), [SETS, id]);
        await page.reload();
        expect(await standing(page)).toBe('tea');

        await page.goto(`${ORIGIN}/page?bg=space`);
        expect(await standing(page)).toBe('space');
    });

    for (const name of ['play-free', 'play-unknown']) {
        test(`${name}: without a teacher's ground the general choice and then the default stand`, async ({ page }) => {
            await openMaterialPage(page, name);
            expect(await standing(page)).toBe('meadow');

            await page.evaluate(([general, sets]) => {
                localStorage.setItem(general, 'forest');
                localStorage.setItem(sets, JSON.stringify({ any: 'tea' }));
            }, [GENERAL, SETS]);
            await page.reload();
            expect(await standing(page)).toBe('forest');
        });
    }

    test('keeps the change of the player for this set only and gives the teacher\'s ground back', async ({ page }) => {
        const { errors } = await openMaterialPage(page, 'play-teacher');
        const id = await uuidOf(page);
        await openGrounds(page);
        await expect(back(page)).toBeHidden();

        await page.locator('[data-game-bg-value="forest"]').click();
        expect(await standing(page)).toBe('forest');
        expect(await kept(page)).toEqual({ [id]: 'forest' });
        expect(await page.evaluate((key) => localStorage.getItem(key), GENERAL)).toBeNull();
        await expect(back(page)).toBeVisible();

        await page.reload();
        expect(await standing(page)).toBe('forest');
        await openGrounds(page);
        await back(page).click();
        expect(await standing(page)).toBe('ocean');
        expect(await kept(page)).toEqual({});
        await expect(back(page)).toBeHidden();
        await expect(page.locator('[data-game-bg-value="ocean"]')).toBeFocused();
        await expect(page.locator('[data-game-bg-value="ocean"]')).toHaveAttribute('aria-pressed', 'true');

        await choose(page, 'mix');
        expect(await kept(page)).toEqual({ [id]: 'mix' });
        await page.reload();
        await expect(page.locator('html')).toHaveAttribute('data-game-bg-mix', '');
        expect(errors).toEqual([]);
    });

    test('remembers the last fifty sets', async ({ page }) => {
        await openMaterialPage(page, 'play-teacher');
        const id = await uuidOf(page);
        await page.evaluate((key) => localStorage.setItem(key, JSON.stringify(Object.fromEntries(Array.from({ length: 50 }, (_, i) => [`set-${i}`, 'tea'])))), SETS);
        await choose(page, 'forest');
        const names = Object.keys(await kept(page));

        expect(names).toHaveLength(50);
        expect(names[0]).toBe('set-1');
        expect(names.at(-1)).toBe(id);
    });

    test('holds the choice for the open page when the device keeps nothing', async ({ page }) => {
        const { errors } = await openMaterialPage(page, 'play-teacher', { boot: { script: () => {
            const refuse = () => { throw new DOMException('refused', 'SecurityError'); };
            Storage.prototype.setItem = refuse;
            Storage.prototype.getItem = refuse;
        } } });
        expect(await standing(page)).toBe('ocean');
        await choose(page, 'forest');
        expect(await standing(page)).toBe('forest');
        expect(await page.evaluate(() => window.__GAME_BG__.set.choice)).toBe('forest');
        expect(errors).toEqual([]);
    });

    test('in a set without a teacher\'s ground the change stays general', async ({ page }) => {
        await openMaterialPage(page, 'play-free');
        await openGrounds(page);
        await page.locator('[data-game-bg-value="forest"]').click();

        expect(await page.evaluate((key) => localStorage.getItem(key), GENERAL)).toBe('forest');
        expect(await kept(page)).toBeNull();
        await expect(back(page)).toHaveCount(0);
    });
});
