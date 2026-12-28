import { spawn } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';
import { existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, renameSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { BUILD_DIR, ROOT } from '../play-page.mjs';

const RENDER_TEST = 'tests/Feature/OnlineTugPagesRenderTest.php';
const LOCALES = 'uz,ru,en,de,es';
const SOURCES = ['resources/views', 'resources/data', 'lang', 'routes', 'app', 'config', 'bootstrap/app.php', RENDER_TEST];
const CACHE = path.join(tmpdir(), 'edugames-online-stand');

const files = (target) => {
    if (! existsSync(target)) {
        return [];
    }

    try {
        return readdirSync(target, { withFileTypes: true })
            .flatMap((entry) => files(path.join(target, entry.name)));
    } catch (error) {
        if (error.code === 'ENOTDIR') {
            return [target];
        }

        throw error;
    }
};

const cacheKey = (publicRooms) => {
    const hash = createHash('sha256').update(JSON.stringify({ publicRooms, root: ROOT }));
    const manifest = path.join(BUILD_DIR, 'manifest.json');

    if (! existsSync(manifest)) {
        throw new Error('public/build/manifest.json is missing: run `npm run build` before the online stand.');
    }

    for (const file of [...SOURCES.flatMap((source) => files(path.join(ROOT, source))), manifest].sort()) {
        hash.update(path.relative(ROOT, file)).update(readFileSync(file));
    }

    return hash.digest('hex').slice(0, 24);
};

const runRender = (directory, publicRooms) => new Promise((resolve, reject) => {
    const php = process.env.GAME_PAGES_PHP ?? (existsSync('/usr/bin/php83') ? '/usr/bin/php83' : 'php');
    const child = spawn(php, ['vendor/bin/pest', RENDER_TEST], {
        cwd: ROOT,
        timeout: 120_000,
        env: {
            ...process.env,
            APP_ENV: 'testing',
            APP_KEY: process.env.APP_KEY || `base64:${randomBytes(32).toString('base64')}`,
            APP_URL: 'https://stand.edugames.invalid',
            ASSET_URL: '',
            CDN_MEDIA_ENABLED: 'false',
            DB_CONNECTION: 'sqlite',
            DB_DATABASE: ':memory:',
            REDIS_PORT: '1',
            GAME_ONLINE_APP_URL: 'https://stand.edugames.invalid',
            GAME_ONLINE_SOCKET_URL: 'https://stand-socket.edugames.invalid',
            GAME_ONLINE_SOCKET_PATH: '/socket.io',
            GAME_ONLINE_TOKEN_SECRET: randomBytes(24).toString('hex'),
            GAME_ONLINE_PUBLIC_ROOMS_ENABLED: publicRooms ? 'true' : 'false',
            LIVE_BROADCAST_ENABLED: 'false',
            ONLINE_STAND_OUT: directory,
            ONLINE_STAND_LOCALES: LOCALES,
        },
    });
    let output = '';

    child.stdout.on('data', (chunk) => { output += chunk; });
    child.stderr.on('data', (chunk) => { output += chunk; });
    child.on('error', reject);
    child.on('close', (status) => {
        if (status !== 0 || ! existsSync(path.join(directory, 'manifest.json'))) {
            reject(new Error(`Rendering the online tug pages failed (status ${status}).\n${output}`));

            return;
        }

        resolve();
    });
});

export const renderPages = async (publicRooms) => {
    const target = path.join(CACHE, cacheKey(publicRooms));

    if (! existsSync(path.join(target, 'manifest.json'))) {
        mkdirSync(CACHE, { recursive: true });
        const scratch = mkdtempSync(path.join(CACHE, 'render-'));

        try {
            await runRender(scratch, publicRooms);
            renameSync(scratch, target);
        } catch (error) {
            if (! existsSync(path.join(target, 'manifest.json'))) {
                throw error;
            }
        } finally {
            rmSync(scratch, { recursive: true, force: true });
        }
    }

    return target;
};
