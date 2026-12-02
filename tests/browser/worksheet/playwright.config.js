import { fileURLToPath } from 'node:url';
import { defineConfig, devices } from '@playwright/test';

const repoRoot = fileURLToPath(new URL('../../../', import.meta.url));
const externalBaseUrl = process.env.WORKSHEET_BASE_URL;
const baseURL = externalBaseUrl || 'http://127.0.0.1:8126';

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
        viewport: { width: 1440, height: 900 },
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        video: 'off',
    },
    projects: [
        { name: 'signin', testMatch: '**/*.setup.js' },
        {
            name: 'worksheet',
            testMatch: '**/*.spec.js',
            dependencies: ['signin'],
            use: { storageState: fileURLToPath(new URL('./.artifacts/state.json', import.meta.url)) },
        },
    ],
    webServer: externalBaseUrl
        ? undefined
        : {
            command: 'php artisan serve --host=127.0.0.1 --port=8126',
            cwd: repoRoot,
            url: baseURL,
            reuseExistingServer: true,
            timeout: 90_000,
        },
});
