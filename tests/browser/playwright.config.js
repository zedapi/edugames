import { defineConfig, devices } from '@playwright/test';

export default defineConfig({
    testDir: '.',
    // The ignored directories are manual-only: each has its own config whose
    // webServer boots `php artisan serve` against the local seeded database,
    // which CI does not provision. CI runs only this config (`npm run
    // test:browser`). Run them by hand:
    // npx playwright test --config=tests/browser/<dir>/playwright.config.js
    // blog-compact.spec.js is the same kind of spec without a directory of its
    // own: it drives http://127.0.0.1:8000 rather than a served harness, so it
    // needs that server too. Run it the same way, by path.
    testIgnore: ['account-support/**', 'admin-dashboard/**', 'app-shell/**', 'blog-compact.spec.js', 'builder-limit/**', 'chess/**', 'free-games/**', 'jeopardy/**', 'mental-arithmetic/**', 'presentation-create/**', 'presentation-deck/**', 'pricing/**', 'search/**', 'speed-reading/**', 'tug-of-war/**', 'worksheet/**'],
    outputDir: '../../test-results',
    fullyParallel: false,
    forbidOnly: !!process.env.CI,
    retries: 0,
    workers: 1,
    reporter: [['list']],
    use: {
        trace: 'off',
        screenshot: 'off',
        video: 'off',
    },
    projects: [
        { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
        { name: 'grouping-webkit', testMatch: ['grouping-play*.spec.js'], grep: /@engines/, timeout: 60_000, use: { ...devices['Desktop Safari'] } },
        { name: 'grouping-firefox', testMatch: ['grouping-play*.spec.js'], grep: /@engines/, timeout: 60_000, use: { ...devices['Desktop Firefox'] } },
        { name: 'webkit', testMatch: ['live-broadcast-hide.spec.js', 'online-tug-*.spec.js'], grep: /@turn/, use: { ...devices['Desktop Safari'] } },
    ],
});
