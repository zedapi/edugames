import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

export default function renderFixtures() {
    const root = fileURLToPath(new URL('../../../', import.meta.url));
    const fixtures = fileURLToPath(new URL('./.artifacts/fixtures', import.meta.url));
    execFileSync(process.env.PHP_BINARY || 'php', ['artisan', 'test', '--filter=SearchBrowserFixturesTest'], {
        cwd: root,
        env: { ...process.env, APP_ENV: 'testing', DB_CONNECTION: 'sqlite', DB_DATABASE: ':memory:', BROADCAST_CONNECTION: 'null', CACHE_STORE: 'array', SESSION_DRIVER: 'array', SEARCH_BROWSER_FIXTURE_DIR: fixtures },
        stdio: 'inherit',
    });
}
