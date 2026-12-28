import { spawn } from 'node:child_process';
import { createHash, createHmac, randomBytes } from 'node:crypto';
import { appendFileSync, existsSync, mkdtempSync, readFileSync, renameSync, rmSync, statSync, writeFileSync } from 'node:fs';
import http from 'node:http';
import net from 'node:net';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { BUILD_DIR, ROOT } from '../play-page.mjs';
import { renderPages } from './pages.mjs';
import { createProxy } from './proxy.mjs';
import { pictureSvg, SETS } from './sets.mjs';

const HOST = '127.0.0.1';
const PUBLIC_DIR = path.join(ROOT, 'public');
const PRELOAD = fileURLToPath(new URL('./preload.cjs', import.meta.url));
const ROOM_SERVER = path.join(ROOT, 'realtime/online-game-server.cjs');
const PEOPLE = { host: { uid: 101, name: 'Anvar' }, guest: { uid: 102, name: 'Malika' }, third: { uid: 103, name: 'Sardor' } };
const LOCALE_PATH = /^\/(uz|ru|en|de|es)(\/|$)/;

const CONTENT_TYPES = {
    '.css': 'text/css; charset=utf-8',
    '.gif': 'image/gif',
    '.html': 'text/html; charset=utf-8',
    '.ico': 'image/x-icon',
    '.jpeg': 'image/jpeg',
    '.jpg': 'image/jpeg',
    '.js': 'text/javascript; charset=utf-8',
    '.json': 'application/json; charset=utf-8',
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

const personOf = (as) => {
    if (as === 'visitor') {
        return { uid: 0, name: '' };
    }

    if (Object.hasOwn(PEOPLE, as)) {
        return PEOPLE[as];
    }

    if (! /^[A-Za-z0-9 _-]{1,32}$/.test(as)) {
        throw new Error(`A stand person is named with letters, digits, spaces, _ or -: ${as}`);
    }

    return { uid: 1000 + (createHash('sha256').update(as).digest().readUInt32BE(0) % 1_000_000), name: as };
};

const cookiesOf = (header) => Object.fromEntries(String(header ?? '')
    .split(';')
    .map((part) => part.trim().split('='))
    .filter(([name, value]) => name && value !== undefined)
    .map(([name, value]) => [name, decodeURIComponent(value)]));

const freePort = () => new Promise((resolve, reject) => {
    const server = net.createServer();

    server.on('error', reject);
    server.listen(0, HOST, () => {
        const { port } = server.address();

        server.close(() => resolve(port));
    });
});

const publicFile = (pathname) => {
    const base = pathname.startsWith('/build/') ? BUILD_DIR : PUBLIC_DIR;
    const file = path.join(PUBLIC_DIR, pathname);

    if (! file.startsWith(base + path.sep) || file.endsWith('.php') || ! existsSync(file) || ! statSync(file).isFile()) {
        return null;
    }

    return file;
};

const routeMatcher = ({ name, uri, wheres }) => {
    const names = [];
    const source = uri.split('/').map((part) => {
        const parameter = /^\{(\w+)\??\}$/.exec(part);

        if (! parameter) {
            return part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        }

        names.push(parameter[1]);

        return `(${wheres[parameter[1]] ?? '[^/]+'})`;
    }).join('/');

    return { name, names, pattern: new RegExp(`^/${source}$`) };
};

const listedSet = (set) => ({ id: set.id, title: set.name, language: set.language, visibility: 'public', questionCount: set.questions.length });

export async function startStand({ env = {}, publicRooms = false } = {}) {
    const rendered = await renderPages(publicRooms);
    const manifest = JSON.parse(readFileSync(path.join(rendered, 'manifest.json'), 'utf8'));
    const routes = manifest.routes.map(routeMatcher).sort((a, b) => a.names.length - b.names.length);
    const tokenPaths = new Set(manifest.tokenPaths.map((target) => target.split('?')[0]));
    const directory = mkdtempSync(path.join(tmpdir(), 'online-stand-'));
    const writes = path.join(directory, 'writes.jsonl');
    const tokenSecret = randomBytes(24).toString('hex');
    const internalSecret = randomBytes(24).toString('hex');
    const sessions = {};
    const contexts = new Set();
    const proxy = createProxy(HOST);
    const control = { fail: false, delayMs: 0 };
    let url = '';
    let port = 0;
    let room = null;
    let stopped = false;

    const save = (name, value) => {
        const file = path.join(directory, name);

        writeFileSync(`${file}.next`, JSON.stringify(value));
        renameSync(`${file}.next`, file);
    };

    const mintToken = (as, browser) => {
        const person = personOf(as);
        const sessionId = `stand-${browser}-${person.uid}`;
        const now = Math.floor(Date.now() / 1000);

        if (person.uid > 0 && ! (sessions[person.uid] ??= []).includes(sessionId)) {
            sessions[person.uid].push(sessionId);
            save('sessions.json', sessions);
        }

        const payload = Buffer.from(JSON.stringify({
            uid: person.uid,
            uname: person.name,
            role: person.uid > 0 ? 'user' : 'guest',
            support_admin: false,
            sid: createHmac('sha256', tokenSecret).update(sessionId).digest('hex'),
            gid: createHash('sha256').update(browser).digest('hex').slice(0, 24),
            iat: now,
            exp: now + 300,
            nonce: randomBytes(8).toString('hex'),
            aud: 'online-game',
            purpose: 'socket-auth',
        })).toString('base64url');

        return `${payload}.${createHmac('sha256', tokenSecret).update(payload).digest('hex')}`;
    };

    const send = (response, status, type, body, headers = {}) => {
        response.writeHead(status, { 'Content-Type': type, 'Cache-Control': 'no-store', ...headers });
        response.end(body);
    };

    const json = (response, status, value) => send(response, status, CONTENT_TYPES['.json'], JSON.stringify(value));

    const internal = (request, response, { pathname, searchParams }) => {
        if (request.headers['x-game-online-secret'] !== internalSecret) {
            return json(response, 403, { ok: false });
        }

        if (! (Number(searchParams.get('user_id')) > 0)) {
            return json(response, 404, { ok: false, error: manifest.refusals.user_not_found, error_code: 'user_not_found' });
        }

        if (pathname === '/api/game-online/catalog') {
            return json(response, 200, { ok: true, subjects: Object.values(SETS).map(listedSet) });
        }

        const set = Object.values(SETS).find((candidate) => pathname === `/api/game-online/content-sets/${candidate.id}`);

        if (! set) {
            return json(response, 422, { ok: false, error: manifest.refusals.set_not_found, error_code: 'set_not_found' });
        }

        if (set.fails) {
            return json(response, 500, {});
        }

        if (set.questions.length < 2) {
            return json(response, 422, { ok: false, error: manifest.refusals.too_few_questions, error_code: 'set_too_small' });
        }

        return json(response, 200, {
            ok: true,
            subject: { id: set.id, name: set.name, language: set.language },
            questions: set.questions,
        });
    };

    const page = (request, response, address, route, values) => {
        const cookies = cookiesOf(request.headers.cookie);
        const as = cookies.stand_user ?? 'visitor';
        const browser = cookies.stand_browser ?? randomBytes(16).toString('hex');
        const person = personOf(as);
        const entry = manifest.pages[`${person.uid > 0 ? 'user' : 'guest'}.${values.locale}.${route.name}`];
        const headers = cookies.stand_browser ? {} : { 'Set-Cookie': `stand_browser=${browser}; Path=/; SameSite=Lax` };
        const clean = (value) => String(value ?? '').replace(/[^A-Za-z0-9_-]/g, '');

        if (! entry) {
            return send(response, 404, 'text/plain', 'not rendered', headers);
        }

        const replace = (text) => text
            .replaceAll('__STAND_ORIGIN__', url)
            .replaceAll('__STAND_SOCKET__', url)
            .replaceAll('__STAND_NAME__', person.name)
            .replaceAll('918273', values.code ?? '918273')
            .replaceAll('standinvitetoken0000', clean(values.token ?? address.searchParams.get('invite')))
            .replaceAll('standwatchtoken0000', clean(address.searchParams.get('token') ?? address.searchParams.get('watch')));

        if (entry.status !== 200) {
            return send(response, entry.status, 'text/plain', '', { ...headers, Location: replace(entry.location) });
        }

        const html = replace(readFileSync(path.join(rendered, entry.file), 'utf8'))
            .replaceAll('__STAND_TOKEN__', () => mintToken(as, browser));

        return send(response, 200, CONTENT_TYPES['.html'], html, headers);
    };

    const handle = (request, response) => {
        const address = new URL(request.url, url);
        const pathname = decodeURIComponent(address.pathname);

        if (pathname.startsWith('/__stand/as/')) {
            const as = pathname.slice('/__stand/as/'.length);

            personOf(as);

            return send(response, 302, 'text/plain', '', {
                'Set-Cookie': `stand_user=${encodeURIComponent(as)}; Path=/; SameSite=Lax`,
                Location: `${url}/${(address.searchParams.get('next') ?? '/uz/games/online').replace(/^\/+/, '')}`,
            });
        }

        const cookies = cookiesOf(request.headers.cookie);

        if (pathname.startsWith('/socket.io/')) {
            return proxy.polling(cookies.stand_browser ?? '', request, response);
        }

        if (request.method === 'POST' && tokenPaths.has(pathname)) {
            request.resume();

            return proxy.gate(cookies.stand_browser ?? '', request, response, () => (cookies.stand_browser
                ? json(response, 200, { ok: true, token: mintToken(cookies.stand_user ?? 'visitor', cookies.stand_browser) })
                : json(response, 419, { ok: false })));
        }

        if (request.method !== 'GET' && request.method !== 'HEAD') {
            return json(response, 404, {});
        }

        if (Object.hasOwn(manifest.files, pathname)) {
            return send(response, 200, CONTENT_TYPES['.json'], readFileSync(path.join(rendered, manifest.files[pathname])));
        }

        if (pathname.startsWith('/api/game-online/')) {
            return internal(request, response, address);
        }

        for (const route of routes) {
            const match = route.pattern.exec(pathname);

            if (match) {
                return page(request, response, address, route, Object.fromEntries(route.names.map((name, index) => [name, match[index + 1]])));
            }
        }

        const picture = /^\/storage\/stand\/picture-(\d+)\.svg$/.exec(pathname);

        if (picture) {
            return send(response, 200, CONTENT_TYPES['.svg'], pictureSvg(Number(picture[1])));
        }

        const file = publicFile(pathname);

        if (file) {
            return send(response, 200, CONTENT_TYPES[path.extname(file)] ?? 'application/octet-stream', readFileSync(file));
        }

        return json(response, 404, {});
    };

    const web = http.createServer((request, response) => {
        try {
            handle(request, response);
        } catch (error) {
            send(response, 500, 'text/plain', String(error.message));
        }
    });

    web.on('upgrade', (request, socket, head) => {
        if (request.url.startsWith('/socket.io/')) {
            proxy.websocket(cookiesOf(request.headers.cookie).stand_browser ?? '', request, socket, head);
        } else {
            socket.destroy();
        }
    });

    const spawnRoomServer = () => new Promise((resolve, reject) => {
        const child = spawn(process.execPath, ['--require', PRELOAD, ROOM_SERVER], {
            cwd: directory,
            stdio: ['ignore', 'pipe', 'inherit', 'ipc'],
            env: {
                PATH: process.env.PATH,
                HOME: process.env.HOME,
                GAME_ONLINE_ENV: path.join(directory, 'absent.env'),
                GAME_ONLINE_HOST: HOST,
                GAME_ONLINE_PORT: String(port),
                GAME_ONLINE_TOKEN_SECRET: tokenSecret,
                GAME_ONLINE_INTERNAL_SECRET: internalSecret,
                GAME_ONLINE_APP_URL: url,
                GAME_ONLINE_CORS_ORIGINS: url,
                GAME_ONLINE_PUBLIC_ROOMS_ENABLED: publicRooms ? 'true' : 'false',
                LIVE_BROADCAST_ENABLED: 'false',
                ...env,
                ONLINE_STAND_DIR: directory,
            },
        });
        const timer = setTimeout(() => child.kill('SIGKILL'), 20_000);
        let output = '';

        room = child;
        child.stdout.on('data', (chunk) => {
            output += chunk;

            if (output.includes('[online-game] listening on')) {
                clearTimeout(timer);
                resolve();
            }
        });
        child.on('error', reject);
        child.on('exit', (code, signal) => {
            clearTimeout(timer);
            reject(new Error(`The room server stopped before it listened (code ${code}, signal ${signal}). Its error output is above.`));
        });
    });

    const stopRoomServer = () => new Promise((resolve) => {
        const child = room;

        room = null;

        if (! child || child.exitCode !== null || child.signalCode !== null) {
            resolve();

            return;
        }

        const timer = setTimeout(() => child.kill('SIGKILL'), 5_000);

        child.once('exit', () => {
            clearTimeout(timer);
            resolve();
        });
        child.kill('SIGTERM');
    });

    const abandon = () => {
        room?.kill('SIGKILL');
        rmSync(directory, { recursive: true, force: true });
    };

    const stop = async () => {
        if (stopped) {
            return;
        }

        stopped = true;
        await Promise.all([...contexts].map((context) => context.close().catch(() => {})));
        await stopRoomServer();
        proxy.stop();
        web.closeAllConnections();
        await new Promise((resolve) => web.close(() => resolve()));
        rmSync(directory, { recursive: true, force: true });
        process.removeListener('exit', abandon);
    };

    process.on('exit', abandon);

    try {
        await new Promise((resolve, reject) => {
            web.once('error', reject);
            web.listen(0, HOST, resolve);
        });
        url = `http://${HOST}:${web.address().port}`;

        for (let attempt = 1; ; attempt += 1) {
            port = await freePort();
            proxy.useUpstream(port);

            try {
                await spawnRoomServer();
                break;
            } catch (error) {
                if (attempt === 3) {
                    throw error;
                }
            }
        }
    } catch (error) {
        await stop();
        throw error;
    }

    const open = async (browserOrContext, { as = 'visitor', path: target = '/games/online', size = [390, 844], locale = 'uz', theme = 'light', address } = {}) => {
        personOf(as);

        let context = browserOrContext;

        if (typeof browserOrContext.newContext === 'function') {
            context = await browserOrContext.newContext({ serviceWorkers: 'block' });
            contexts.add(context);
        }

        const known = await context.cookies(url);
        const browser = known.find((cookie) => cookie.name === 'stand_browser')?.value ?? randomBytes(16).toString('hex');

        if (address) {
            proxy.useAddress(browser, address);
        }

        await context.addCookies([
            { name: 'stand_user', value: encodeURIComponent(as), url },
            { name: 'stand_browser', value: browser, url },
        ]);

        const tab = await context.newPage();
        const errors = [];

        tab.on('pageerror', (error) => errors.push(error.message));
        tab.on('console', (message) => {
            if (message.type() === 'error' && ! message.text().includes('Viewport argument key "interactive-widget"')) {
                errors.push(`${message.text()} (${message.location().url})`);
            }
        });
        await tab.setViewportSize({ width: size[0], height: size[1] });
        await tab.emulateMedia({ colorScheme: theme });
        await tab.addInitScript((mode) => {
            if (navigator.serviceWorker) {
                navigator.serviceWorker.register = () => new Promise(() => {});
            }

            if (! sessionStorage.getItem('stand:prepared')) {
                sessionStorage.setItem('stand:prepared', '1');
                localStorage.setItem('edugames:theme', mode);
                localStorage.setItem('edugames:cookie-consent', JSON.stringify({ version: '9999-12-31', analytics: false, decidedAt: '2026-01-01T00:00:00.000Z' }));
            }
        }, theme);

        const pathname = `/${target.replace(/^\/+/, '')}`;

        await tab.goto(url + (LOCALE_PATH.test(pathname) ? pathname : `/${locale}${pathname}`));

        return { page: tab, context, errors, connection: (mode) => proxy.set(browser, mode) };
    };

    const storedMatches = () => (existsSync(writes) ? readFileSync(writes, 'utf8') : '')
        .split('\n')
        .filter(Boolean)
        .map((line) => JSON.parse(line))
        .filter((entry) => entry.table === 'online_game_results' && entry.row)
        .map((entry) => entry.row);

    const failDatabase = (fail = true) => {
        control.fail = Boolean(fail);
        save('control.json', control);
    };

    const delayDatabase = (milliseconds) => {
        control.delayMs = Number(milliseconds) || 0;
        save('control.json', control);
    };

    const restartRoomServer = async () => {
        await stopRoomServer();
        await spawnRoomServer();
    };

    appendFileSync(writes, '');

    return { url, port, sets: SETS, open, stop, restartRoomServer, storedMatches, failDatabase, delayDatabase };
}
