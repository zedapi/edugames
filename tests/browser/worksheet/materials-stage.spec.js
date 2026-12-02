import { expect, test } from '@playwright/test';

const BUILDERS = [
    { name: 'worksheet', url: '/uz/materials/worksheet/create', submit: '.material-primary-submit', spinner: '.material-action__spinner' },
    { name: 'crossword', url: '/uz/materials/crossword/create', submit: '.crossword-create-submit', spinner: '.crossword-create-submit__spinner' },
    { name: 'math-crossword', url: '/uz/materials/math-crossword/create', submit: '.crossword-create-submit', spinner: '.crossword-create-submit__spinner' },
];

async function openBuilder(page, url) {
    await page.setViewportSize({ width: 1280, height: 1000 });
    await page.goto(url, { waitUntil: 'domcontentloaded' });
    await page.waitForFunction(() => Boolean(window.Alpine));
    await page.locator('.material-workspace-main').waitFor();
}

for (const builder of BUILDERS) {
    test(`${builder.name}: the empty preview is one clean panel with an icon`, async ({ page }) => {
        await openBuilder(page, builder.url);

        const stage = await page.locator('.material-workspace-main').evaluate((panel) => {
            const dashed = [...panel.querySelectorAll('*')]
                .filter((node) => node.getClientRects().length > 0)
                .filter((node) => {
                    const style = window.getComputedStyle(node);

                    return [style.borderTopStyle, style.borderRightStyle, style.borderBottomStyle, style.borderLeftStyle]
                        .includes('dashed');
                })
                .map((node) => node.className.toString());
            const framed = [...panel.querySelectorAll('*')]
                .filter((node) => node.getClientRects().length > 0)
                .filter((node) => {
                    const style = window.getComputedStyle(node);

                    return parseFloat(style.borderTopWidth) > 0 && style.borderTopStyle !== 'none';
                })
                .map((node) => node.className.toString());
            const empty = panel.querySelector('.material-stage-empty');

            return {
                dashed,
                framed,
                hasEmptyState: Boolean(empty),
                icon: Boolean(empty?.querySelector('svg')),
                iconAboveText: empty
                    ? empty.querySelector('svg').getBoundingClientRect().bottom <= empty.querySelector('p').getBoundingClientRect().top + 1
                    : false,
            };
        });

        expect(stage.hasEmptyState, `${builder.name}: the preview uses the shared empty state`).toBe(true);
        expect(stage.dashed, `${builder.name}: no dashed frame inside the preview panel`).toEqual([]);
        expect(stage.framed.length, `only one frame may wrap the preview (${stage.framed.join(' | ')})`).toBeLessThanOrEqual(1);
        expect(stage.icon, `${builder.name}: the empty state carries an icon`).toBe(true);
        expect(stage.iconAboveText, `${builder.name}: the icon sits above the message`).toBe(true);
    });

    test(`${builder.name}: the generate button disables and spins while busy`, async ({ page }) => {
        await openBuilder(page, builder.url);

        const button = page.locator(builder.submit).first();
        await expect(button).toBeEnabled();
        await expect(button.locator(builder.spinner)).toBeHidden();

        await page.evaluate(() => {
            window.Alpine.$data(document.querySelector('.material-page')).busy = true;
        });

        await expect(button, `${builder.name}: a busy builder refuses a second click`).toBeDisabled();
        await expect(button.locator(builder.spinner), `${builder.name}: the button reports the work`).toBeVisible();
        await expect(button).toHaveAttribute('aria-busy', 'true');
    });
}
