import { fileURLToPath } from 'node:url';
import { defineConfig, devices } from '@playwright/test';

const repoRoot = fileURLToPath(new URL('../../../', import.meta.url));
const externalBaseUrl = process.env.GAME_ONLINE_BASE_URL;
const appUrl = 'http://127.0.0.1:8123';
const originPort = Number(process.env.GAME_ONLINE_ORIGIN_PORT || 8128);
const originUrl = `http://127.0.0.1:${originPort}`;
// `php artisan serve` ignores `Range`, ships no validators and compresses
// nothing, so every byte count taken through it is inflated. The specs run
// against the static origin, which mirrors deploy/nginx/cache.conf and
// deploy/nginx/gzip.conf and proxies the application to :8123.
const baseURL = externalBaseUrl || originUrl;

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
        : [
            {
                command: 'php artisan serve --host=127.0.0.1 --port=8123',
                cwd: repoRoot,
                url: appUrl,
                reuseExistingServer: true,
                timeout: 90_000,
            },
            {
                command: `node tests/browser/support/range-origin.mjs ${originPort}`,
                cwd: repoRoot,
                env: { RANGE_ORIGIN_UPSTREAM: appUrl },
                url: `${originUrl}/favicon.ico`,
                reuseExistingServer: true,
                timeout: 60_000,
            },
        ],
});
