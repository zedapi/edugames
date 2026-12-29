import './style.css';
import { createBrush } from './draw.js';
import { createPace } from './pace.js';
import { SCENES } from './scenes.js';

const TALL_QUERY = '(max-aspect-ratio: 20/21), (max-width: 479.98px)';
const FRAME_MS = 30;
const MAX_STEP_S = 0.1;
const MAX_RATIO = 1.5;

const PART_URLS = import.meta.glob('../../images/game-scenes/*.webp', { eager: true, query: '?url', import: 'default' });

const pictures = new Map();

const picture = (url) => {
    let entry = pictures.get(url);
    if (!entry) {
        const image = new Image();
        const done = new Promise((resolve) => {
            image.onload = () => resolve(true);
            image.onerror = () => {
                pictures.delete(url);
                resolve(false);
            };
        });
        image.src = url;
        entry = { image, done };
        pictures.set(url, entry);
    }
    return entry;
};

const partPicture = (name) => picture(PART_URLS[`../../images/game-scenes/${name}.webp`]);

export function createPlayer(config) {
    const root = document.documentElement;
    const layer = document.createElement('div');
    layer.className = 'game-scene';
    layer.setAttribute('aria-hidden', 'true');
    layer.hidden = true;
    const canvas = document.createElement('canvas');
    layer.append(canvas);
    root.append(layer);

    const ctx = canvas.getContext('2d');
    const tallScreen = window.matchMedia(TALL_QUERY);
    const pace = createPace();
    const stage = {
        ctx,
        width: 0,
        height: 0,
        tall: tallScreen.matches,
        plate: null,
        part: (name) => partPicture(name).image,
        canvas: (width, height) => Object.assign(document.createElement('canvas'), { width, height }),
    };

    let brush = null;
    let id = null;
    let scene = null;
    let still = false;
    let visible = false;
    let ready = false;
    let failed = false;
    let slow = false;
    let token = 0;
    let time = 0;
    let ratio = 0;
    let request = 0;
    let drawnAt = null;
    let seenAt = null;

    const setState = (state) => {
        layer.dataset.sceneState = state;
    };

    const stop = () => {
        if (request) cancelAnimationFrame(request);
        request = 0;
    };

    const clear = () => {
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        stage.width = 0;
        stage.height = 0;
    };

    const fail = () => {
        failed = true;
        stop();
        clear();
        setState('failed');
    };

    const fit = () => {
        const width = layer.clientWidth;
        const height = layer.clientHeight;
        const next = Math.min(window.devicePixelRatio || 1, MAX_RATIO);
        if (!width || !height || (width === stage.width && height === stage.height && next === ratio)) return false;
        stage.width = width;
        stage.height = height;
        ratio = next;
        canvas.width = Math.round(width * next);
        canvas.height = Math.round(height * next);
        ctx.setTransform(next, 0, 0, next, 0, 0);
        return true;
    };

    const draw = () => {
        try {
            brush ??= createBrush(stage);
            ctx.globalAlpha = 1;
            ctx.clearRect(0, 0, stage.width, stage.height);
            scene.draw(brush, time);
            return true;
        } catch {
            fail();
            return false;
        }
    };

    const tick = (now) => {
        request = requestAnimationFrame(tick);
        const gap = seenAt === null ? 0 : now - seenAt;
        seenAt = now;
        let spent = null;
        if (drawnAt === null) {
            drawnAt = now;
        } else if (now - drawnAt >= FRAME_MS) {
            time += Math.min((now - drawnAt) / 1000, MAX_STEP_S);
            drawnAt = now;
            const before = performance.now();
            if (!draw()) return;
            spent = performance.now() - before;
        }
        if (pace.frame(now, gap, spent)) {
            slow = true;
            stop();
            setState('slow');
        }
    };

    const run = () => {
        stop();
        if (!visible || !ready || failed) return;
        if (still && !slow) time = scene.still;
        fit();
        if (!stage.width || !draw()) return;
        setState(slow ? 'slow' : still ? 'still' : 'moving');
        if (still || slow || document.hidden) return;
        drawnAt = null;
        seenAt = null;
        pace.reset(performance.now());
        request = requestAnimationFrame(tick);
    };

    const load = () => {
        const mine = ++token;
        stop();
        ready = false;
        failed = false;
        clear();
        setState('loading');
        stage.tall = tallScreen.matches;
        brush?.clearCuts();
        const source = config.scenes[id]?.[stage.tall ? 'tall' : 'wide'];
        if (!source) {
            fail();
            return;
        }
        const plate = picture(source);
        stage.plate = plate.image;
        const names = (stage.tall && scene.tallParts) || scene.parts;
        Promise.all([plate.done, ...names.map((name) => partPicture(name).done)]).then(([plateLoaded]) => {
            if (mine !== token) return;
            if (!plateLoaded) {
                fail();
                return;
            }
            ready = true;
            run();
        });
    };

    const refit = () => {
        if (!visible) return;
        if (tallScreen.matches !== stage.tall) load();
        else if (ready && !failed && fit()) run();
    };

    const fullScreenElement = () => document.fullscreenElement || document.webkitFullscreenElement || null;

    const place = () => {
        const full = fullScreenElement();
        if (full && full !== root) {
            if (layer.parentNode !== full) full.prepend(layer);
        } else if (layer.parentNode !== root) {
            root.append(layer);
        }
    };

    new ResizeObserver(refit).observe(layer);
    tallScreen.addEventListener?.('change', refit);
    document.addEventListener('fullscreenchange', place);
    document.addEventListener('webkitfullscreenchange', place);
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) stop();
        else if (!still && !slow) run();
    });
    place();

    const hide = () => {
        visible = false;
        stop();
        layer.hidden = true;
    };

    const show = (nextId, options) => {
        if (!Object.hasOwn(SCENES, nextId) || !Object.hasOwn(config.scenes, nextId)) {
            hide();
            return;
        }
        const nextStill = Boolean(options?.still);
        const sameChoice = nextId === id;
        const unchanged = sameChoice && visible && nextStill === still;
        still = nextStill;
        visible = true;
        layer.hidden = false;
        if (!sameChoice) {
            id = nextId;
            scene = SCENES[id];
            time = scene.still;
            layer.dataset.scene = id;
            load();
            return;
        }
        if (tallScreen.matches !== stage.tall) load();
        else if (!unchanged) run();
    };

    return { show, hide };
}
