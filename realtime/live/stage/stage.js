import { drawFrameCode, encodeFrameCode, SCENE_CODES } from './frame-code.js';
import { isStale, isValidState, LOCALES } from './state.js';
import { createView } from './view.js';

const POLL_MS = 100;
const TIMEOUT_MS = 400;
const RETRY_MS = 500;

const draw = createView(document.getElementById('stage'));
const strip = document.getElementById('frame-code').getContext('2d', { alpha: false });

let requests = 0;
let painted = null;
let waiting = null;

async function fetchJson(url, timeout) {
    const response = await fetch(url, {
        cache: 'no-store',
        credentials: 'omit',
        redirect: 'error',
        signal: AbortSignal.timeout(timeout),
    });
    if (!response.ok) {
        throw new Error(String(response.status));
    }
    return response.json();
}

async function retry(task) {
    for (;;) {
        try {
            return await task();
        } catch {
            await new Promise((resolve) => setTimeout(resolve, RETRY_MS));
        }
    }
}

async function loadWords() {
    const entries = await Promise.all(LOCALES.map(async (locale) => [locale, await fetchJson(`locales/${locale}.json`, 5000)]));
    return Object.fromEntries(entries);
}

async function loadFonts() {
    const loaded = await Promise.all(['700 64px Onest', '600 64px Onest'].map((font) => document.fonts.load(font, 'Aa Яя 09')));
    if (loaded.some((faces) => faces.length === 0)) {
        throw new Error('font');
    }
}

function paint(words) {
    const next = waiting;
    waiting = null;
    const code = encodeFrameCode({ ...next.state, scene: SCENE_CODES[next.state.scene] });
    draw(next.state, words[next.state.locale]);
    drawFrameCode(strip, code);
    painted = next;
}

async function poll(words) {
    requests += 1;
    const order = requests;
    let state;
    try {
        state = await fetchJson('state', TIMEOUT_MS);
    } catch {
        return;
    }
    const next = { state, order };
    if (!isValidState(state) || isStale(next, painted) || isStale(next, waiting)) {
        return;
    }
    if (!waiting) {
        requestAnimationFrame(() => paint(words));
    }
    waiting = next;
}

const [words] = await Promise.all([
    retry(loadWords),
    retry(loadFonts),
    retry(() => Promise.all([...document.images].map((image) => image.decode()))),
]);

setInterval(() => poll(words), POLL_MS);
poll(words);
