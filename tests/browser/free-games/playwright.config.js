import { fileURLToPath } from 'node:url';
import { defineConfig, devices } from '@playwright/test';

const repoRoot = fileURLToPath(new URL('../../../', import.meta.url));
const externalBaseUrl = process.env.FREE_GAMES_BASE_URL;
const baseURL = externalBaseUrl || 'http://127.0.0.1:8123';

export default defineConfig({
    testDir: fileURLToPath(new URL('.', import.meta.url)),
    testMatch: '**/*.touch.js',
    outputDir: fileURLToPath(new URL('./.artifacts/', import.meta.url)),
    timeout: 240_000,
    expect: { timeout: 20_000 },
    fullyParallel: false,
    forbidOnly: !!process.env.CI,
    workers: 1,
    retries: 0,
    reporter: [['list']],
    use: {
        baseURL,
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        video: 'off',
    },
    projects: [
        ...[320, 360, 390].map((width) => ({
            name: `mobile-${width}`,
            use: {
                ...devices['Pixel 5'],
                viewport: { width, height: 740 },
                hasTouch: true,
                isMobile: true,
            },
        })),
        {
            name: 'cls-desktop-1440',
            testMatch: '**/*.cls.js',
            use: { ...devices['Desktop Chrome'], viewport: { width: 1440, height: 900 } },
        },
        {
            name: 'cls-tablet-1023',
            testMatch: '**/*.cls.js',
            use: { ...devices['Desktop Chrome'], viewport: { width: 1023, height: 1600 } },
        },
    ],
    webServer: externalBaseUrl
        ? undefined
        : {
            command: 'php artisan serve --host=127.0.0.1 --port=8123',
            cwd: repoRoot,
            url: baseURL,
            reuseExistingServer: true,
            timeout: 90_000,
        },
});
