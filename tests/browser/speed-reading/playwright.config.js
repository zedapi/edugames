import { defineConfig, devices } from '@playwright/test';

/**
 * Manual-only, like the other directories CI ignores: it drives a deployed host
 * rather than a served harness, because the thing under test is how the four
 * speed-reading screens lay out at real viewport widths.
 *
 *   SPEED_READING_BASE_URL=https://lara.edugames.uz \
 *   SPEED_READING_EMAIL=... SPEED_READING_PASSWORD=... \
 *   npx playwright test --config=tests/browser/speed-reading/playwright.config.js
 *
 * Without the credentials the authenticated screens are skipped and the public
 * ones still run.
 */
export default defineConfig({
    testDir: '.',
    outputDir: '../../../test-results/speed-reading',
    fullyParallel: false,
    retries: 0,
    workers: 1,
    reporter: [['list']],
    use: {
        ...devices['Desktop Chrome'],
        baseURL: process.env.SPEED_READING_BASE_URL || 'https://lara.edugames.uz',
        trace: 'off',
        screenshot: 'off',
        video: 'off',
    },
});
