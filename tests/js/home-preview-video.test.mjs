import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const appSource = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const homeSource = readFileSync(new URL('../../resources/views/pages/home.blade.php', import.meta.url), 'utf8');

function extract(name) {
    const marker = `const ${name} = () => {`;
    const start = appSource.indexOf(marker);

    assert.notEqual(start, -1, `${name} is not declared in resources/js/app.js`);

    let depth = 0;
    for (let i = start + marker.length - 1; i < appSource.length; i += 1) {
        if (appSource[i] === '{') {
            depth += 1;
        } else if (appSource[i] === '}') {
            depth -= 1;

            if (depth === 0) {
                return appSource.slice(start, i + 2);
            }
        }
    }

    throw new Error(`${name} has no balanced body`);
}

function harness({ visibility = 'visible', intersectionObserver = true, reduceMotion = false, invocations = 1 } = {}) {
    const listeners = {};
    const played = [];
    const paused = [];
    const observed = [];

    const video = {
        dataset: {},
        play() {
            played.push(context.document.visibilityState);

            return { catch() {} };
        },
        pause() {
            paused.push(true);
        },
    };

    const context = {
        document: {
            visibilityState: visibility,
            querySelectorAll: () => [video],
            addEventListener(type, handler) {
                (listeners[type] = listeners[type] || []).push(handler);
            },
        },
        window: {
            matchMedia: () => ({ matches: reduceMotion }),
        },
        HTMLVideoElement: function HTMLVideoElement() {},
    };

    Object.setPrototypeOf(video, context.HTMLVideoElement.prototype);

    if (intersectionObserver) {
        context.window.IntersectionObserver = function IntersectionObserver(callback) {
            this.observe = (target) => {
                observed.push(target);
                callback([{ isIntersecting: true, target }]);
            };
        };
    }

    context.globalThis = context;
    vm.createContext(context);
    vm.runInContext(`${extract('initHomePreviewVideos')}\nglobalThis.run = initHomePreviewVideos;`, context);

    for (let i = 0; i < invocations; i += 1) {
        context.run();
    }

    return {
        played,
        paused,
        observed,
        listenerCount: (type) => (listeners[type] || []).length,
        fire(type, visibilityState) {
            if (visibilityState !== undefined) {
                context.document.visibilityState = visibilityState;
            }

            (listeners[type] || []).forEach((handler) => handler());
        },
    };
}

describe('home preview video', () => {
    it('plays once the card is on screen in a visible tab', () => {
        const run = harness();

        assert.deepEqual(run.played, ['visible']);
    });

    it('retries when a tab that was hidden at observation time becomes visible', () => {
        const run = harness({ visibility: 'hidden' });

        assert.deepEqual(run.played, [], 'a hidden tab must not start playback');

        run.fire('visibilitychange', 'visible');

        assert.deepEqual(run.played, ['visible'], 'the only intersection callback already fired, so visibilitychange must retry it');
    });

    it('pauses when the tab is hidden again', () => {
        const run = harness();

        run.fire('visibilitychange', 'hidden');

        assert.equal(run.paused.length, 1);
    });

    it('leaves the poster in place and wires nothing under prefers-reduced-motion', () => {
        const run = harness({ reduceMotion: true });

        assert.deepEqual(run.played, []);
        assert.deepEqual(run.observed, []);
        assert.equal(run.listenerCount('visibilitychange'), 0, 'the early return must come before the listener is registered');

        run.fire('visibilitychange', 'visible');

        assert.deepEqual(run.played, [], 'the reduced-motion early return must survive the visibilitychange listener');
    });

    it('registers one listener and plays once however often the hook re-runs', () => {
        const run = harness({ invocations: 3 });

        assert.equal(run.listenerCount('visibilitychange'), 1, 'the ready flag must stop a second registration');
        assert.equal(run.observed.length, 1, 'the ready flag must stop a second observer');
        assert.deepEqual(run.played, ['visible']);
    });

    it('plays without an IntersectionObserver', () => {
        const run = harness({ intersectionObserver: false });

        assert.deepEqual(run.played, ['visible']);
    });
});

describe('home preview wiring', () => {
    it('runs on first paint and again on a bfcache restore', () => {
        assert.match(appSource, /document\.addEventListener\('DOMContentLoaded', initHomePreviewVideos\)/);
        assert.match(appSource, /window\.addEventListener\('pageshow', initHomePreviewVideos/);
    });
});

describe('home preview markup', () => {
    it('names the preview on a role-bearing wrapper, not on the video element', () => {
        const wrapper = homeSource.match(/<div\s[^>]*role="img"[^>]*>/);

        assert.ok(wrapper, 'the preview needs a role="img" wrapper, because aria-label on <video> is silent in JAWS');
        assert.match(wrapper[0], /aria-label="\{\{ __\('home\.online\.preview_alt'\) \}\}"/);

        const videoTag = homeSource.match(/<video\b[\s\S]*?>/);

        assert.ok(videoTag);
        assert.doesNotMatch(videoTag[0], /aria-label/, 'the name must not sit on the video element as well');
        assert.doesNotMatch(videoTag[0], /autoplay/);
        assert.match(videoTag[0], /poster="/);
        assert.match(videoTag[0], /preload="none"/);
    });
});
