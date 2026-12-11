import { fileURLToPath } from 'node:url';
import { defineConfig, devices } from '@playwright/test';

export default defineConfig({
    testDir: fileURLToPath(new URL('.', import.meta.url)),
    outputDir: fileURLToPath(new URL('./.artifacts/results/', import.meta.url)),
    globalSetup: fileURLToPath(new URL('./render-fixtures.js', import.meta.url)),
    workers: 1,
    use: { ...devices['Desktop Chrome'], trace: 'off' },
});
