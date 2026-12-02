import { fileURLToPath } from 'node:url';
import { defineConfig, devices } from '@playwright/test';

const repoRoot = fileURLToPath(new URL('../../../', import.meta.url));
const externalBaseUrl = process.env.PLAY_VIEW_CONTROLS_BASE_URL;
const baseURL = externalBaseUrl || 'http://127.0.0.1:8128';

export default defineConfig({
    testDir: fileURLToPath(new URL('.', import.meta.url)),
    testMatch: '**/*.touch.js',
    outputDir: fileURLToPath(new URL('./.artifacts/', import.meta.url)),
    timeout: 120_000,
    expect: { timeout: 15_000 },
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
    projects: [320, 360, 390].map((width) => ({
        name: `mobile-${width}`,
        use: {
            ...devices['Pixel 5'],
            viewport: { width, height: 800 },
            deviceScaleFactor: 3,
            hasTouch: true,
            isMobile: true,
        },
    })),
    webServer: externalBaseUrl
        ? undefined
        : {
            command: 'php artisan serve --host=127.0.0.1 --port=8128',
            cwd: repoRoot,
            url: baseURL,
            reuseExistingServer: true,
            timeout: 90_000,
        },
});
