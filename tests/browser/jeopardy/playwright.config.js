import { fileURLToPath } from 'node:url';
import { defineConfig, devices } from '@playwright/test';

const repoRoot = fileURLToPath(new URL('../../../', import.meta.url));
const externalBaseUrl = process.env.JEOPARDY_BASE_URL;
const baseURL = externalBaseUrl || 'http://127.0.0.1:8125';

export default defineConfig({
    testDir: fileURLToPath(new URL('.', import.meta.url)),
    testMatch: '**/*.spec.js',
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
        viewport: { width: 1440, height: 900 },
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        video: 'off',
    },
    webServer: externalBaseUrl
        ? undefined
        : {
            command: 'php artisan serve --host=127.0.0.1 --port=8125',
            cwd: repoRoot,
            url: baseURL,
            reuseExistingServer: true,
            timeout: 90_000,
        },
});
