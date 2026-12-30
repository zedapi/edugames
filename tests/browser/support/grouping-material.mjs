import { spawnSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { existsSync, mkdtempSync, readFileSync, readdirSync, rmSync, statSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { ROOT } from './play-page.mjs';

export const ORIGIN = 'https://edugames.test';
const PUBLIC_DIR = path.join(ROOT, 'public');
const TYPES = { '.css': 'text/css', '.js': 'text/javascript', '.json': 'application/json', '.png': 'image/png', '.svg': 'image/svg+xml', '.webp': 'image/webp', '.woff2': 'font/woff2', '.mp3': 'audio/mpeg' };
export const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');

let directory = null;

export const materialPages = () => {
    if (directory) {
        return directory;
    }

    directory = mkdtempSync(path.join(tmpdir(), 'grouping-material-'));
    process.on('exit', () => rmSync(directory, { recursive: true, force: true }));

    const run = spawnSync(process.env.GAME_PAGES_PHP ?? (existsSync('/usr/bin/php83') ? '/usr/bin/php83' : 'php'), ['vendor/bin/pest', 'tests/Feature/GroupingMaterialPagesRenderTest.php'], {
        cwd: ROOT,
        encoding: 'utf8',
        timeout: 120_000,
        maxBuffer: 32 * 1024 * 1024,
        env: {
            ...process.env,
            APP_ENV: 'testing',
            APP_KEY: process.env.APP_KEY || `base64:${randomBytes(32).toString('base64')}`,
            DB_CONNECTION: 'sqlite',
            DB_DATABASE: ':memory:',
            REDIS_PORT: '1',
            GROUPING_MATERIAL_OUT: directory,
        },
    });

    if (run.status !== 0 || readdirSync(directory).length === 0) {
        throw new Error(`Rendering the grouping pages failed (status ${run.status}).\n${run.stdout ?? ''}\n${run.stderr ?? ''}`);
    }

    return directory;
};

const publicFile = (pathname) => {
    const file = path.join(PUBLIC_DIR, decodeURIComponent(pathname));

    return file.startsWith(PUBLIC_DIR + path.sep) && !file.endsWith('.php') && existsSync(file) && statSync(file).isFile() ? file : null;
};

export const openMaterialPage = async (page, name, { size = [1440, 900], theme = 'light', search = '', upload = null, photo = PNG, edit = (html) => html, boot = null } = {}) => {
    const html = edit(readFileSync(path.join(materialPages(), `${name}.html`), 'utf8'));
    const errors = [];
    const posts = [];

    page.on('pageerror', (error) => errors.push(error.message));
    await page.setViewportSize({ width: size[0], height: size[1] });
    await page.emulateMedia({ colorScheme: theme });
    await page.addInitScript((mode) => {
        if (navigator.serviceWorker) {
            navigator.serviceWorker.register = () => new Promise(() => {});
        }

        localStorage.setItem('edugames:theme', mode);
        localStorage.setItem('edugames:cookie-consent', JSON.stringify({ version: '9999-12-31', analytics: false, decidedAt: '2026-01-01T00:00:00.000Z' }));
    }, theme);

    if (boot) {
        await page.addInitScript(boot.script, boot.value);
    }

    await page.routeWebSocket(/.*/, (socket) => socket.close());
    await page.route('**/*', async (route) => {
        const request = route.request();
        const url = new URL(request.url());

        if (url.origin !== ORIGIN) {
            return route.abort();
        }

        if (request.method() === 'GET' && url.pathname === '/page') {
            return route.fulfill({ contentType: 'text/html', body: html });
        }

        if (request.method() === 'POST' && url.pathname.endsWith('/questions/image/upload') && upload) {
            return upload(route, request);
        }

        if (request.method() === 'POST' && /\/games(\/[0-9a-f-]+)?$/.test(url.pathname)) {
            posts.push(request.postData() ?? '');

            return route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>saved</title>' });
        }

        if (/\/images?\//.test(url.pathname) && !publicFile(url.pathname)) {
            return route.fulfill({ contentType: 'image/png', body: photo });
        }

        const file = request.method() === 'GET' ? publicFile(url.pathname) : null;

        return file
            ? route.fulfill({ contentType: TYPES[path.extname(file)] ?? 'application/octet-stream', body: readFileSync(file) })
            : route.fulfill({ status: request.method() === 'GET' ? 404 : 200, contentType: 'application/json', body: '{}' });
    });

    await page.goto(`${ORIGIN}/page${search}`);

    return { errors, posts };
};

export const builderState = (page, read) => page.evaluate((source) => {
    const root = document.querySelector('[x-data^="groupingBuilder"]');

    return new Function('builder', `return (${source})(builder)`)(window.Alpine.$data(root));
}, read.toString());

export const builderReady = async (page) => {
    await page.waitForFunction(() => window.Alpine?.$data(document.querySelector('[x-data^="groupingBuilder"]'))?.serverSyncReady === true);
};
