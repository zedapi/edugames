import { spawnSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { existsSync, mkdtempSync, readdirSync, readFileSync, rmSync, statSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { BUILD_DIR, ROOT } from './play-page.mjs';

const ORIGIN = 'https://edugames.test';
const PUBLIC_DIR = path.join(ROOT, 'public');
const LOCALES = 'uz,ru,de,en,es';

const CONTENT_TYPES = {
    '.css': 'text/css; charset=utf-8',
    '.gif': 'image/gif',
    '.html': 'text/html; charset=utf-8',
    '.ico': 'image/x-icon',
    '.jpeg': 'image/jpeg',
    '.jpg': 'image/jpeg',
    '.js': 'text/javascript; charset=utf-8',
    '.json': 'application/json',
    '.mjs': 'text/javascript; charset=utf-8',
    '.mp3': 'audio/mpeg',
    '.mp4': 'video/mp4',
    '.ogg': 'audio/ogg',
    '.png': 'image/png',
    '.svg': 'image/svg+xml',
    '.ttf': 'font/ttf',
    '.wasm': 'application/wasm',
    '.wav': 'audio/wav',
    '.webmanifest': 'application/manifest+json',
    '.webp': 'image/webp',
    '.woff': 'font/woff',
    '.woff2': 'font/woff2',
};

const rendered = new Map();

export const gamePages = (settings = {}) => {
    const key = JSON.stringify(settings);

    if (rendered.has(key)) {
        return rendered.get(key);
    }

    const directory = mkdtempSync(path.join(tmpdir(), 'game-pages-'));
    process.on('exit', () => rmSync(directory, { recursive: true, force: true }));

    const php = process.env.GAME_PAGES_PHP ?? (existsSync('/usr/bin/php83') ? '/usr/bin/php83' : 'php');
    const run = spawnSync(php, ['vendor/bin/pest', '--filter=GamePlayPagesRenderTest'], {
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
            GAME_PAGES_OUT: directory,
            GAME_PAGES_LOCALES: process.env.GAME_PAGES_LOCALES || LOCALES,
            ...settings,
        },
    });

    if (run.status !== 0 || readdirSync(directory).length === 0) {
        throw new Error(`Rendering the game pages failed (status ${run.status}).\n${run.error?.message ?? ''}\n${run.stdout ?? ''}\n${run.stderr ?? ''}`);
    }

    rendered.set(key, directory);

    return directory;
};

const publicFile = (pathname) => {
    let decoded;

    try {
        decoded = decodeURIComponent(pathname);
    } catch {
        return null;
    }

    const base = decoded.startsWith('/build/') ? BUILD_DIR : PUBLIC_DIR;
    const file = path.join(PUBLIC_DIR, decoded);

    if (!file.startsWith(base + path.sep) || file.endsWith('.php') || !existsSync(file) || !statSync(file).isFile()) {
        return null;
    }

    return file;
};

const isEnvelope = (reply) => Number.isInteger(reply?.status)
    && Object.keys(reply).every((key) => key === 'status' || key === 'body');

export const openGame = async (page, { game, locale = 'uz', theme = 'light', size = [390, 844], consent = 'accepted', settings = {}, answer = {}, edit = (source) => source }) => {
    const html = edit(readFileSync(path.join(gamePages(settings), `${game}.${locale}.html`), 'utf8'));
    const address = `${ORIGIN}/${locale}/games/${game}`;
    const requests = [];
    const errors = [];

    page.on('pageerror', (error) => errors.push(error.message));

    await page.setViewportSize({ width: size[0], height: size[1] });
    await page.emulateMedia({ colorScheme: theme });
    await page.addInitScript(({ theme: mode, accepted }) => {
        if (navigator.serviceWorker) {
            navigator.serviceWorker.register = () => new Promise(() => {});
        }

        localStorage.setItem('edugames:theme', mode);

        if (accepted) {
            localStorage.setItem('edugames:cookie-consent', JSON.stringify({ version: '9999-12-31', analytics: false, decidedAt: '2026-01-01T00:00:00.000Z' }));
        }
    }, { theme, accepted: consent === 'accepted' });

    await page.routeWebSocket(/.*/, (socket) => socket.close());
    await page.route('**/*', async (route) => {
        const request = route.request();
        const url = new URL(request.url());

        if (url.origin !== ORIGIN) {
            return route.abort();
        }

        const method = request.method();

        if (method === 'GET') {
            if (request.url() === address) {
                return route.fulfill({ contentType: CONTENT_TYPES['.html'], body: html });
            }

            const file = publicFile(url.pathname);

            if (file) {
                return route.fulfill({ contentType: CONTENT_TYPES[path.extname(file)] ?? 'application/octet-stream', body: readFileSync(file) });
            }
        }

        const suffix = Object.keys(answer).find((key) => url.pathname.endsWith(key));
        requests.push({ method, path: url.pathname, body: request.postData(), expected: suffix !== undefined });

        if (suffix === undefined) {
            return route.fulfill({ status: method === 'GET' ? 404 : 500, contentType: 'application/json', body: '{}' });
        }

        const reply = typeof answer[suffix] === 'function' ? await answer[suffix](request) : answer[suffix];
        const { status, body } = isEnvelope(reply) ? reply : { status: 200, body: reply };

        return route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body ?? {}) });
    });

    await page.goto(address);

    return { requests, errors };
};
