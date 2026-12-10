import { fileURLToPath } from 'node:url';
import { defineConfig, devices } from '@playwright/test';

/*
 * Server-backed, so CI ignores it (tests/browser/playwright.config.js testIgnore).
 * It needs a panel account holding `admin.access` and `users.view`, passed as
 * ADMIN_QA_USERNAME and ADMIN_QA_PASSWORD:
 *
 *   against staging — `set -a; . /root/.secrets/staging-admin.env; set +a`, which also
 *   sets ADMIN_BASE_URL and makes the run drive the deployed panel;
 *   locally — seed an admin (DatabaseSeeder bootstraps one from SUPERADMIN_EMAIL and
 *   SUPERADMIN_PASSWORD) and export the two variables before running.
 *
 * Without ADMIN_BASE_URL the config boots `php artisan serve` on port 8128.
 */

const repoRoot = fileURLToPath(new URL('../../../', import.meta.url));
const externalBaseUrl = process.env.ADMIN_BASE_URL;
const baseURL = externalBaseUrl || 'http://127.0.0.1:8128';
const storageState = fileURLToPath(new URL('./.artifacts/state.json', import.meta.url));

export default defineConfig({
    testDir: fileURLToPath(new URL('.', import.meta.url)),
    outputDir: fileURLToPath(new URL('./.artifacts/', import.meta.url)),
    timeout: 120_000,
    expect: { timeout: 15_000 },
    fullyParallel: false,
    forbidOnly: !!process.env.CI,
    workers: 1,
    retries: 0,
    reporter: [['list']],
    use: {
        ...devices['Desktop Chrome'],
        baseURL,
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        video: 'off',
    },
    projects: [
        { name: 'signin', testMatch: '**/*.setup.js' },
        {
            name: 'desktop',
            testMatch: '**/*.spec.js',
            dependencies: ['signin'],
            use: { storageState, viewport: { width: 1440, height: 900 } },
        },
        {
            name: 'phone',
            testMatch: '**/*.spec.js',
            dependencies: ['signin'],
            use: { storageState, viewport: { width: 390, height: 844 } },
        },
        {
            // The panel follows the system scheme: Filament writes `dark` on <html> from
            // the media query, so the scheme is set on the context, not in localStorage.
            name: 'dark',
            testMatch: '**/*.spec.js',
            dependencies: ['signin'],
            use: { storageState, viewport: { width: 1440, height: 900 }, colorScheme: 'dark' },
        },
    ],
    webServer: externalBaseUrl
        ? undefined
        : {
            command: 'php artisan serve --host=127.0.0.1 --port=8128',
            cwd: repoRoot,
            url: baseURL,
            reuseExistingServer: !process.env.CI,
            timeout: 90_000,
        },
});
