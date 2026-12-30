import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { BUILD_DIR, ROOT, viteTags } from './play-page.mjs';

export const ORIGIN = 'https://grouping-harness.test';

const CONSENT_KEY = 'edugames:cookie-consent';
const RULES_KEY = 'edugames:grouping:rules';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2', '.woff': 'font/woff', '.mp3': 'audio/mpeg' };
const FIXTURE = JSON.parse(readFileSync(new URL('./grouping-play.fixture.json', import.meta.url), 'utf8'));
const PAYLOAD = /(data-game-payload>)(.*?)(<\/script>)/s;
const COLOURS = ['emerald', 'blue', 'violet', 'amber', 'rose', 'cyan', 'lime', 'orange'];

export const payloadOf = (board) => JSON.parse(FIXTURE.boards[board].match(PAYLOAD)[2]);

export const labelsOf = (board) => payloadOf(board).labels;

export const variant = (name, change, base = 'uz') => {
    const payload = payloadOf(base);

    change(payload);
    FIXTURE.boards[name] = FIXTURE.boards[base].replace(PAYLOAD, (match, open, json, close) => open + JSON.stringify(payload).replaceAll('<', '\\u003C') + close);

    return name;
};

export const group = (index, name, picture = '') => ({
    id: 100 + index,
    key: `group-${index}`,
    name,
    color: COLOURS[index % COLOURS.length],
    background_url: picture,
    background_srcset: '',
});

export const card = (index, text, image = '', unavailable = false) => ({
    id: 200 + index,
    type: image || unavailable ? 'image' : 'text',
    text,
    image_url: image,
    image_thumb_url: image,
    image_srcset: '',
    image_unavailable: unavailable,
});

export const sized = (groups, cards, { names = null, texts = null, base = 'uz', picture = () => '' } = {}) => {
    const words = payloadOf('uz').elements.map(({ text }) => text);
    const name = `${base}_${groups}x${cards}_${names?.join('') ?? ''}${texts?.join('') ?? ''}${picture(0)}`;

    return variant(name, (payload) => {
        payload.groups = Array.from({ length: groups }, (_, index) => group(index, names?.[index % names.length] ?? `${index + 1}-guruh`, picture(index)));
        payload.elements = Array.from({ length: cards }, (_, index) => card(index, texts?.[index % texts.length] ?? words[index % words.length]));
        payload.second_order = payload.elements.map(({ id }) => id).reverse();
    }, base);
};

const html = (board, theme) => `<!doctype html><html lang="${board.slice(0, 2)}" class="h-full${theme === 'dark' ? ' dark' : ''}" data-game-bg="meadow" data-game-bg-scope="page" data-game-bg-active=""><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
<meta name="csrf-token" content="harness">
<title>grouping board harness</title>
${viteTags(FIXTURE.entries)}
</head><body>${FIXTURE.boards[board]}</body></html>`;

const serve = (board, { theme, files }) => (route) => {
    const url = new URL(route.request().url());

    if (url.origin !== ORIGIN) return route.abort();
    if (url.pathname === '/') return route.fulfill({ status: 200, contentType: 'text/html', body: html(board, theme) });

    const file = files?.(url.pathname) ?? (url.pathname.startsWith('/build/')
        ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
        : path.join(ROOT, 'public', url.pathname));

    return existsSync(file) && statSync(file).isFile()
        ? route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) })
        : route.fulfill({ status: 404, body: '' });
};

export const frames = (page, count = 2) => page.evaluate((left) => new Promise((resolve) => {
    const step = () => {
        left -= 1;
        if (left < 0) resolve();
        else requestAnimationFrame(step);
    };

    step();
}), count);

export async function openBoard(page, board = 'uz', { notice = false, theme = 'light', rules = null, files = null, ready = true } = {}) {
    await page.route('**/*', serve(board, { theme, files }));
    await page.addInitScript(([consent, rulesKey, closed, kept, dark]) => {
        if (closed) localStorage.setItem(consent, JSON.stringify({ version: '9999-12-31', analytics: false, decidedAt: new Date(0).toISOString() }));
        if (kept && ! localStorage.getItem(rulesKey)) localStorage.setItem(rulesKey, JSON.stringify(kept));
        localStorage.setItem('edugames:theme', dark ? 'dark' : 'light');
    }, [CONSENT_KEY, RULES_KEY, ! notice, rules, theme === 'dark']);
    await page.goto(`${ORIGIN}/`);
    if (ready) await page.locator('.gg-card').first().waitFor({ state: 'attached' });
    await page.evaluate(() => document.fonts.ready);
    await frames(page, 3);
}

export const isRight = (id, key, groups) => key === `group-${(id - 200) % groups}`;

export const answered = (body, right) => {
    if (! body.placements) return { correct: right(body.element_id, body.group_key) };

    const results = body.placements.map(({ element_id: id, group_key: key }) => ({ element_id: id, correct: right(id, key) }));
    const correct = results.filter((result) => result.correct).length;

    return { results, correct_count: correct, incorrect_count: results.length - correct, ...(body.scope ? {} : { all_correct: correct === results.length }) };
};

export const json = (route, status, body, headers = {}) => route.fulfill({ status, contentType: 'application/json', headers, body: JSON.stringify(body) });

export async function stubCheck(page, groups = 2, reply = null) {
    const right = (id, key) => isRight(id, key, groups);
    const requests = [];

    await page.route('**/check', async (route) => {
        const body = route.request().postDataJSON();
        const index = requests.push({ body, at: Date.now() }) - 1;
        const accept = () => json(route, 200, { data: answered(body, right) });

        await (reply ? reply({ route, body, index, accept, right }) : accept());
    });

    return requests;
}

export const board = (page, team = 1) => page.locator(`.gg-board[data-team="${team}"]`);
export const trays = (page, team = 1) => board(page, team).locator('.gg-tray');
export const top = (page, team = 1) => board(page, team).locator('.gg-card[data-pos="0"]');
export const does = (page, name) => page.locator(`[data-do="${name}"]`);
export const topId = async (page, team = 1) => Number(await top(page, team).getAttribute('data-id'));

export async function start(page) {
    await page.waitForTimeout(260);
    await does(page, 'start').click();
}

const trayOf = (page, groups, id, right, team) => {
    const own = (id - 200) % groups;

    return board(page, team).locator('.gg-tray').evaluateAll((nodes, key) => nodes.findIndex((node) => node.getAttribute('aria-label').startsWith(`${key + 1}. `)), right ? own : (own + 1) % groups);
};

export async function press(page, groups, { right = true, team = 1 } = {}) {
    const id = await topId(page, team);

    await trays(page, team).nth(await trayOf(page, groups, id, right, team)).click({ position: { x: 20, y: 20 } });

    return id;
}

export async function playAll(page, groups, { team = 1, wrong = () => false } = {}) {
    const more = () => top(page, team).waitFor({ timeout: 1300 }).then(() => true, () => false);

    for (let index = 0; index < 60 && await more(); index += 1) {
        await press(page, groups, { team, right: ! wrong(index) });
        await page.waitForTimeout(40);
    }
}

export const middle = async (locator) => {
    const box = await locator.boundingBox();

    return [box.x + box.width / 2, box.y + box.height / 2];
};

export const rects = (page) => page.evaluate(() => [...document.querySelectorAll('.gg-tray, .gg-deck')].map((node) => {
    const board = node.offsetParent.getBoundingClientRect();

    return [node.className.split(' ')[0], node.closest('.gg-board').dataset.team, node.getAttribute('aria-label')?.split('.')[0] ?? '', board.x + node.offsetLeft, board.y + node.offsetTop, node.offsetWidth, node.offsetHeight].join();
}).sort());

export const seenRects = (page) => page.evaluate(() => [...document.querySelectorAll('.gg-tray, .gg-deck')].map((node) => {
    const { x, y, width, height } = node.getBoundingClientRect();

    return [x, y, width, height].join();
}));
