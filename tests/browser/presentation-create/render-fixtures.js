import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

export default function renderFixtures() {
    const repoRoot = fileURLToPath(new URL('../../../', import.meta.url));
    const fixtures = fileURLToPath(new URL('./.artifacts/fixtures', import.meta.url));

    execFileSync(process.env.PHP_BINARY || 'php', ['artisan', 'test', '--filter=PresentationCreateBrowserFixturesTest'], {
        cwd: repoRoot,
        env: { ...process.env, PRESENTATION_CREATE_FIXTURE_DIR: fixtures },
        stdio: 'inherit',
    });
}
