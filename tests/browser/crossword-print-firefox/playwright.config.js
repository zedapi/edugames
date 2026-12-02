import { fileURLToPath } from 'node:url';
import { defineConfig, devices } from '@playwright/test';

export default defineConfig({
    testDir: fileURLToPath(new URL('..', import.meta.url)),
    testMatch: 'crossword-board-reach.spec.js',
    grep: /printed math sheet shows every given in full/,
    outputDir: fileURLToPath(new URL('./.artifacts/results/', import.meta.url)),
    fullyParallel: false,
    forbidOnly: !!process.env.CI,
    workers: 1,
    retries: 0,
    reporter: [['list']],
    use: {
        ...devices['Desktop Firefox'],
        trace: 'off',
        screenshot: 'off',
        video: 'off',
    },
});
