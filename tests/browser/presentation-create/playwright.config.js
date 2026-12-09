import { fileURLToPath } from 'node:url';
import { defineConfig, devices } from '@playwright/test';

export default defineConfig({
    testDir: fileURLToPath(new URL('.', import.meta.url)),
    outputDir: fileURLToPath(new URL('./.artifacts/results/', import.meta.url)),
    globalSetup: fileURLToPath(new URL('./render-fixtures.js', import.meta.url)),
    timeout: 180_000,
    expect: { timeout: 10_000 },
    fullyParallel: false,
    forbidOnly: !!process.env.CI,
    workers: 1,
    retries: 0,
    reporter: [['list']],
    use: {
        ...devices['Desktop Chrome'],
        trace: 'off',
        screenshot: 'off',
        video: 'off',
    },
});
