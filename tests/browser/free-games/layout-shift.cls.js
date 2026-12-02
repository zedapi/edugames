import { writeFile } from 'node:fs/promises';
import { expect, test } from '@playwright/test';

// The CLS reserves under test are CSS delivered through @vite — the status
// slot (`page.css` .leaderboard-status-slot) and the <=1023px leaderboard
// height (`page.css` @media .leaderboard-scroll) — so only the layout-shift
// score itself can go red when either rule is deleted; an HTTP-body assertion
// stays green with both gone.

const LOCALE = process.env.FREE_GAMES_LOCALE || 'uz';
const GAMES = ['colors', 'memory'];

// Desktop carries Google's 0.1 budget with headroom: green is ~0.004-0.023
// (sidebar submenu boot collapse plus the desktop leaderboard growth), while
// re-introducing the app-shell margin transition scores ~0.21. The tablet
// profile is where both CSS reserves score, so it pins ~0.000 tightly enough
// that deleting either reserve rule fails it.
const CLS_BOUNDS = {
    'cls-desktop-1440': 0.05,
    'cls-tablet-1023': 0.001,
};
const SETTLE_MS = 1_800;

async function installLayoutShiftObserver(page) {
    await page.addInitScript(() => {
        window.__layoutShifts = [];

        const describe = (node) => (node && node.nodeType === 1
            ? {
                tag: node.tagName.toLowerCase(),
                id: node.id || null,
                className: typeof node.className === 'string' ? node.className.slice(0, 80) : null,
            }
            : null);

        new PerformanceObserver((list) => {
            for (const entry of list.getEntries()) {
                window.__layoutShifts.push({
                    value: entry.value,
                    hadRecentInput: entry.hadRecentInput,
                    startTime: Math.round(entry.startTime),
                    sources: (entry.sources || []).map((source) => describe(source.node)),
                });
            }
        }).observe({ type: 'layout-shift', buffered: true });
    });
}

for (const game of GAMES) {
    test(`${game} loads without layout shift while the leaderboard populates`, async ({ page }, testInfo) => {
        await installLayoutShiftObserver(page);

        await page.goto(`/${LOCALE}/games/${game}`, { waitUntil: 'domcontentloaded' });
        await page.locator('[data-free-game-page]').waitFor();

        await expect(page.locator('#leaderboard-list .leaderboard-item').first()).toBeVisible();
        await expect(page.locator('#leaderboard-status')).toBeHidden();
        await expect(page.locator('#leaderboard-card')).toBeInViewport();

        await page.waitForTimeout(SETTLE_MS);

        const shifts = await page.evaluate(() => window.__layoutShifts);
        const scored = shifts.filter((entry) => !entry.hadRecentInput);
        const cls = scored.reduce((sum, entry) => sum + entry.value, 0);

        const diagnostics = { viewport: page.viewportSize(), cls, entries: scored };
        const diagnosticsPath = testInfo.outputPath(`${game}-${testInfo.project.name}-layout-shifts.json`);
        await writeFile(diagnosticsPath, JSON.stringify(diagnostics, null, 2), 'utf8');
        await testInfo.attach(`${game}-${testInfo.project.name}-layout-shifts.json`, {
            path: diagnosticsPath,
            contentType: 'application/json',
        });

        const bound = CLS_BOUNDS[testInfo.project.name];
        expect(bound, `no CLS bound defined for project ${testInfo.project.name}`).toBeDefined();
        expect(cls, `CLS ${cls.toFixed(4)} — entries: ${JSON.stringify(scored)}`).toBeLessThanOrEqual(bound);
    });
}
