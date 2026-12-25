import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const PARTIAL = readFileSync(
    new URL('../../resources/views/partials/cookie-consent.blade.php', import.meta.url),
    'utf8',
);

function consentScript() {
    const match = PARTIAL.match(/<script nonce="\{\{ \$cspNonce \}\}">([\s\S]*?)<\/script>/);

    assert.notEqual(match, null, 'cookie consent script block not found');

    return match[1].replace(/@json\(.*\);/, "'2026-01-01';");
}

function run(config, { installSinks = true } = {}) {
    const goals = { yandex: [], google: [] };
    const listeners = {};
    const scripts = [];

    const element = () => ({
        hidden: true,
        offsetHeight: 0,
        classList: { toggle() {} },
        contains: () => false,
        hasAttribute: () => true,
        setAttribute() {},
        focus() {},
        appendChild() {},
        parentNode: { insertBefore() {} },
        style: { setProperty() {} },
    });

    const context = {
        ResizeObserver: class {
            observe() {}
        },
        console,
        setTimeout(fn) {
            fn();
        },
        location: { href: 'https://edugames.uz/uz' },
        history: {},
        localStorage: {
            getItem: () => null,
            setItem() {},
            removeItem() {},
        },
        matchMedia: () => ({ matches: false, addEventListener() {} }),
        addEventListener() {},
        document: {
            cookie: '',
            referrer: '',
            title: 'edugames',
            scripts: [],
            documentElement: element(),
            head: element(),
            getElementById: () => null,
            querySelector: () => null,
            createElement: () => {
                const script = element();
                scripts.push(script);

                return script;
            },
            getElementsByTagName: () => [element()],
            addEventListener(name, fn) {
                listeners[name] = fn;
            },
        },
    };

    context.window = context;
    context.__EDUGAMES_ANALYTICS_CONFIG__ = config;

    // The sinks are installed before the partial runs, so its own `window.gtag ||` stub
    // keeps them and every mirrored call is recorded.
    // Params are copied into this realm: an object built inside the vm context carries a
    // foreign prototype and would fail a strict deep comparison that structurally matches.
    if (installSinks && config.googleMeasurementId) {
        // Only the events: `js` and `config` are issued through the same function at load
        // time, and their order is asserted on the stub instead, below.
        context.gtag = (action, name, params) => {
            if (action === 'event') {
                goals.google.push([action, name, { ...params }]);
            }
        };
    }

    if (installSinks && config.yandexMetrikaId) {
        context.ym = (id, action, goal) => {
            if (action === 'reachGoal') {
                goals.yandex.push(goal);
            }
        };
    }

    vm.createContext(context);
    vm.runInContext(consentScript(), context);

    return { goals, context, scripts };
}

// Without the sinks the partial installs its own `gtag` stub and `dataLayer`, which is
// the shape a browser loads: the order of the commands is then observable.
function commandsOf(context) {
    // Rebuilt in this realm: an array created inside the vm carries a foreign prototype
    // and fails a strict comparison that structurally matches.
    return Array.from(context.dataLayer || [], (entry) => Array.from(entry));
}

const bothRails = {
    enabled: true,
    googleMeasurementId: 'G-TESTID00',
    yandexMetrikaId: '106769904',
    goals: [],
};

describe('analytics goal mirror', () => {
    it('sends a mapped goal to GA4 and to Metrika', () => {
        const { goals, context } = run({ ...bothRails });

        context.edugamesGoal('register_complete');
        context.edugamesGoal('game_start');
        context.edugamesGoal('game_finish');

        assert.deepEqual(goals.yandex, ['register_complete', 'game_start', 'game_finish']);
        assert.deepEqual(goals.google, [
            ['event', 'sign_up', {}],
            ['event', 'game_start', {}],
            ['event', 'game_finish', {}],
        ]);
    });

    it('withholds the purchase goal from GA4 because it carries no transaction id', () => {
        const { goals, context } = run({ ...bothRails });

        context.edugamesGoal('checkout_paid');

        assert.deepEqual(goals.yandex, ['checkout_paid']);
        assert.deepEqual(goals.google, []);
    });

    it('flushes a server-queued goal to GA4 when no Metrika id is configured', () => {
        const { goals } = run({
            enabled: true,
            googleMeasurementId: 'G-TESTID00',
            yandexMetrikaId: '',
            goals: ['register_complete'],
        });

        assert.deepEqual(goals.google, [['event', 'sign_up', {}]]);
    });

    it('still reaches Metrika when no measurement id is configured, and never throws', () => {
        const { goals, context } = run({
            enabled: true,
            googleMeasurementId: '',
            yandexMetrikaId: '106769904',
            goals: [],
        });

        assert.doesNotThrow(() => context.edugamesGoal('game_start'));
        assert.deepEqual(goals.yandex, ['game_start']);
        assert.deepEqual(goals.google, []);
    });

    it('carries the params it is given', () => {
        const { goals, context } = run({ ...bothRails });

        context.edugamesGoal('game_start', { game_type: 'tug_of_war' });

        assert.deepEqual(goals.google, [['event', 'game_start', { game_type: 'tug_of_war' }]]);
    });

    it('does not treat an inherited object key as a goal name', () => {
        const { goals, context } = run({ ...bothRails });

        context.edugamesGoal('constructor');
        context.edugamesGoal('toString');

        assert.deepEqual(goals.google, []);
    });

    it('queues the GA4 config command ahead of a server-queued goal', () => {
        const { context } = run({
            enabled: true,
            googleMeasurementId: 'G-TESTID00',
            yandexMetrikaId: '',
            goals: ['register_complete'],
        }, { installSinks: false });

        const commands = commandsOf(context);

        assert.deepEqual(commands.map((command) => command[0]), ['consent', 'js', 'config', 'event']);
        assert.equal(commands[2][1], 'G-TESTID00');
        assert.equal(commands[3][1], 'sign_up');
    });

    it('denies the three ad signals before the first GA4 command, and only those', () => {
        const { context, scripts } = run({
            enabled: true,
            googleMeasurementId: 'G-TESTID00',
            yandexMetrikaId: '',
            goals: [],
        }, { installSinks: false });

        const commands = commandsOf(context);

        assert.deepEqual(commands.map((command) => command[0]), ['consent', 'js', 'config']);
        assert.equal(commands[0][1], 'default');
        assert.deepEqual({ ...commands[0][2] }, {
            ad_storage: 'denied',
            ad_user_data: 'denied',
            ad_personalization: 'denied',
        });
        assert.equal('analytics_storage' in commands[0][2], false);
        assert.deepEqual({ ...commands[2][2] }, {
            allow_google_signals: false,
            allow_ad_personalization_signals: false,
        });
        assert.equal(scripts.length, 1);
    });

    it('sends nothing at all while analytics is disabled', () => {
        const { goals, context } = run({
            enabled: false,
            googleMeasurementId: 'G-TESTID00',
            yandexMetrikaId: '106769904',
            goals: ['register_complete'],
        });

        context.edugamesGoal('game_start');

        assert.deepEqual(goals.google, []);
        assert.deepEqual(goals.yandex, []);
    });
});
