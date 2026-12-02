import { fileURLToPath } from 'node:url';
import { defineConfig, devices } from '@playwright/test';

const repoRoot = fileURLToPath(new URL('../../../', import.meta.url));
const externalBaseUrl = process.env.MENTAL_ARITHMETIC_BASE_URL;
const baseURL = externalBaseUrl || 'http://127.0.0.1:8124';

export default defineConfig({
    testDir: fileURLToPath(new URL('.', import.meta.url)),
    testMatch: '**/*.spec.js',
    outputDir: fileURLToPath(new URL('./.artifacts/', import.meta.url)),
    timeout: 180_000,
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
        { name: 'laptop-1366', use: { ...devices['Desktop Chrome'], viewport: { width: 1366, height: 768 } } },
        { name: 'desktop-1920', use: { ...devices['Desktop Chrome'], viewport: { width: 1920, height: 1080 } } },
        // Below 768px the stage is not scaled at all, so this project covers the
        // flow fallback and the two-row header rather than the fit.
        { name: 'phone-390', use: { ...devices['Pixel 5'], viewport: { width: 390, height: 780 }, hasTouch: true, isMobile: true } },
    ],
    webServer: externalBaseUrl
        ? undefined
        : {
            command: 'php artisan serve --host=127.0.0.1 --port=8124',
            cwd: repoRoot,
            url: baseURL,
            reuseExistingServer: true,
            timeout: 90_000,
        },
});
