import { fileURLToPath } from 'node:url';
import { defineConfig, devices } from '@playwright/test';

const repoRoot = fileURLToPath(new URL('../../../', import.meta.url));
const externalBaseUrl = process.env.PRICING_BASE_URL;
const baseURL = externalBaseUrl || 'http://127.0.0.1:8127';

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
        { name: 'wide', use: { viewport: { width: 1440, height: 900 } } },
        { name: 'phone', use: { viewport: { width: 400, height: 860 } } },
    ],
    webServer: externalBaseUrl
        ? undefined
        : {
            command: 'php artisan serve --host=127.0.0.1 --port=8127',
            cwd: repoRoot,
            url: baseURL,
            reuseExistingServer: true,
            timeout: 90_000,
        },
});
