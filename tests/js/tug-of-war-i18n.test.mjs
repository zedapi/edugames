import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/tug-of-war/i18n.js', import.meta.url), 'utf8')
    .replace(/^import[\s\S]*?;\s*$/gm, '')
    .replace('window.i18n = new I18n();', 'globalThis.I18n = I18n;');

describe('tug-of-war language switch', () => {
    it('re-translates the result-save notice with the rest of the winner panel', () => {
        const nodes = {};
        const element = (id) => {
            nodes[id] ??= { textContent: '', setAttribute() {} };

            return nodes[id];
        };
        const context = {
            SETTINGS_STORAGE_KEY: 'tug',
            window: {
                __TUG_I18N__: {
                    uz: { resultSaveFailed: 'Natija saqlanmadi.', resultSaving: 'Saqlanmoqda…', resultEarlierFailed: 'Avvalgisi saqlanmadi.', winnerMessage: 'Tabriklaymiz' },
                    en: { resultSaveFailed: 'The result was not saved.', resultSaving: 'Saving…', resultEarlierFailed: 'An earlier one was not saved.', winnerMessage: 'Congratulations' },
                },
                __GAME_CONFIG__: { mode: 'quiz' },
            },
            document: { getElementById: element },
        };

        vm.runInNewContext(source, context);

        element('winnerSaveNoticeText').textContent = 'Natija saqlanmadi.';
        element('winnerSavePendingText').textContent = 'Saqlanmoqda…';
        const i18n = Object.create(context.I18n.prototype);
        i18n.currentLang = 'en';
        i18n.translatePage();

        assert.equal(nodes.winnerSaveNoticeText.textContent, 'The result was not saved.');
        assert.equal(nodes.winnerSavePendingText.textContent, 'Saving…');
        assert.equal(nodes.winnerSaveEarlierText.textContent, 'An earlier one was not saved.');
        assert.equal(nodes.winnerMessage.textContent, 'Congratulations');
    });
});

describe('tug-of-war page language', () => {
    function load({ config, docLang, stored, path, replaceState }) {
        const saved = new Map(stored ? [['tug', JSON.stringify({ lang: stored })]] : []);
        const visited = [];
        const addresses = [];
        const buttons = ['uz', 'ru', 'de'].map((lang) => ({
            classList: { toggle() {} },
            getAttribute: (name) => (name === 'data-lang' ? lang : null),
            setAttribute() {},
            querySelector: () => null,
            addEventListener(_, handler) {
                this.click = handler;
            },
        }));
        const attributes = { lang: docLang };
        const events = [];
        const context = {
            SETTINGS_STORAGE_KEY: 'tug',
            CustomEvent: class {},
            localStorage: { getItem: (key) => saved.get(key) ?? null, setItem: (key, value) => saved.set(key, value) },
            window: {
                __TUG_I18N__: { uz: { startBtnText: 'Boshlash' }, ru: { startBtnText: 'Начать' }, de: { startBtnText: 'Start' } },
                __GAME_CONFIG__: config,
                location: { pathname: path, search: '?utm_source=x', hash: '#board', assign: (url) => visited.push(url) },
                history: { state: { card: 'x' }, replaceState: replaceState ?? ((...args) => addresses.push(args)) },
                addEventListener() {},
            },
            document: {
                documentElement: { getAttribute: (name) => attributes[name], setAttribute: (name, value) => { attributes[name] = value; } },
                getElementById: () => null,
                querySelectorAll: () => buttons,
                addEventListener() {},
                dispatchEvent: () => events.push(addresses.length),
            },
        };

        vm.runInNewContext(source, context);

        return {
            i18n: new context.I18n(),
            visited,
            addresses,
            events,
            docLang: () => attributes.lang,
            press: (lang) => buttons.find((button) => button.getAttribute('data-lang') === lang).click(),
            storedLang: () => JSON.parse(saved.get('tug') ?? '{}').lang,
        };
    }

    const path = '/ru/games/tug-of-war/geography';
    const demo = {
        mode: 'quiz',
        demoSlug: 'geography',
        localeUrls: {
            ru: { questions: `${path}/questions`, page: path, home: '/ru' },
            de: { questions: '/de/games/tug-of-war/geography/questions', page: '/de/games/tug-of-war/geography', home: '/de' },
        },
    };

    it('shows a subject demo in the page language and keeps the stored choice', () => {
        const page = load({ config: demo, docLang: 'ru', stored: 'uz', path });

        assert.equal(page.i18n.currentLang, 'ru');
        assert.equal(page.storedLang(), 'uz');
    });

    it('opens the subject demo in the language of the pressed flag', () => {
        const page = load({ config: demo, docLang: 'ru', stored: 'uz', path });

        page.press('ru');
        assert.deepEqual(page.visited, []);

        page.press('de');
        assert.deepEqual(page.visited, []);
        assert.deepEqual(page.addresses, [[{ card: 'x' }, '', '/de/games/tug-of-war/geography?utm_source=x#board']]);
        assert.equal(page.i18n.currentLang, 'de');
        assert.equal(page.storedLang(), 'de');
    });

    it('stores nothing and keeps the address on a press of the language it already shows', () => {
        const page = load({ config: demo, docLang: 'ru', stored: 'uz', path });

        page.press('ru');

        assert.equal(page.storedLang(), 'uz');
        assert.deepEqual(page.addresses, []);
        assert.equal(page.events.length, 1);
    });

    it('stays in its language when the page has no address for the pressed one', () => {
        const page = load({ config: demo, docLang: 'ru', stored: 'ru', path });

        page.press('uz');

        assert.equal(page.i18n.currentLang, 'ru');
        assert.equal(page.storedLang(), 'ru');
        assert.deepEqual(page.addresses, []);
    });

    it('changes the address before it announces the new language', () => {
        const page = load({ config: demo, docLang: 'ru', stored: 'uz', path });

        page.press('de');

        assert.deepEqual(page.events, [0, 1]);
        assert.equal(page.docLang(), 'de');
    });

    it('switches even when the browser refuses the new address', () => {
        const page = load({
            config: demo,
            docLang: 'ru',
            stored: 'uz',
            path,
            replaceState: () => {
                throw new Error('SecurityError');
            },
        });

        assert.doesNotThrow(() => page.press('de'));

        assert.equal(page.i18n.currentLang, 'de');
        assert.equal(page.storedLang(), 'de');
        assert.equal(page.events.length, 2);
    });

    for (const [name, config] of [['the maths demo', { mode: 'math', demoSlug: 'math' }], ['a user set', { mode: 'quiz', demoSlug: null }]]) {
        it(`keeps the stored language and switches in place on ${name}`, () => {
            const page = load({ config, docLang: 'ru', stored: 'uz', path });

            assert.equal(page.i18n.currentLang, 'uz');

            page.press('de');
            assert.equal(page.i18n.currentLang, 'de');
            assert.equal(page.storedLang(), 'de');
            assert.deepEqual(page.visited, []);
            assert.deepEqual(page.addresses, []);
        });
    }
});

describe('tug-of-war language menu', () => {
    function menu({ focusIn }) {
        const classes = new Set(['open']);
        const inside = {};
        const outside = {};
        const steps = [];
        const document = { activeElement: focusIn === 'menu' ? inside : outside };
        const langMenu = {
            contains: (node) => node === inside,
            set inert(value) { steps.push(`inert ${value}`); },
        };
        const context = { SETTINGS_STORAGE_KEY: 'tug', document, window: { requestAnimationFrame() {} } };
        vm.runInNewContext(source, context);
        const i18n = Object.assign(Object.create(context.I18n.prototype), {
            langMenu,
            langSelector: { classList: { contains: (name) => classes.has(name), add: (name) => classes.add(name), remove: (name) => classes.delete(name) } },
            langToggle: { setAttribute: (name, value) => steps.push(`${name} ${value}`), focus: () => steps.push('focus') },
            syncLangMenuPlacement() {},
        });

        return { i18n, steps, isOpen: () => classes.has('open') };
    }

    it('gives the focus to the button before the menu goes out of reach', () => {
        const { i18n, steps, isOpen } = menu({ focusIn: 'menu' });

        i18n.closeLangMenu();

        assert.equal(isOpen(), false);
        assert.deepEqual(steps, ['aria-expanded false', 'focus', 'inert true']);
    });

    it('leaves the focus alone when it is elsewhere', () => {
        const { i18n, steps } = menu({ focusIn: 'game' });

        i18n.closeLangMenu();

        assert.deepEqual(steps, ['aria-expanded false', 'inert true']);
    });

    it('closes and opens again from the button', () => {
        const { i18n, steps, isOpen } = menu({ focusIn: 'menu' });

        i18n.toggleLangMenu();
        assert.equal(isOpen(), false);
        i18n.toggleLangMenu();
        assert.equal(isOpen(), true);
        assert.deepEqual(steps, ['aria-expanded false', 'focus', 'inert true', 'inert false', 'aria-expanded true']);
    });
});

describe('tug-of-war music panel', () => {
    const panel = readFileSync(new URL('../../resources/tug-of-war/audio-panel.js', import.meta.url), 'utf8');
    const detectLang = panel.match(/ {2}function detectLang\(\) \{[\s\S]*?\n {2}\}\n/)[0];

    const detect = (window) => vm.runInNewContext(`${detectLang}\ndetectLang();`, {
        window,
        TEXT: { uz: {}, ru: {} },
        readSettings: () => ({ lang: 'uz' }),
        document: { documentElement: { getAttribute: () => 'ru' } },
    });

    it('speaks the language of the board, not the stored one', () => {
        assert.equal(detect({ i18n: { currentLang: 'ru' } }), 'ru');
        assert.equal(detect({}), 'uz');
    });

    it('names a track in the language of the board, and as the page wrote it where there is no other', () => {
        const getTrackText = panel.match(/ {2}function getTrackText\(audio\) \{[\s\S]*?\n {2}\}\n/)[0];
        const track = (window) => ({ ...vm.runInNewContext(
            `${getTrackText}\ngetTrackText({ id: 'energy', label: 'Ritm', description: 'Ritmik kuy' });`,
            { window, state: { lang: 'ru' } },
        ) });
        const translated = { page: { audio: { energy: { label: 'Ритм', description: 'Ритмичная дорожка' } } } };

        assert.deepEqual(track({ __TUG_DEMO_I18N__: { ru: translated } }), { label: 'Ритм', description: 'Ритмичная дорожка' });
        assert.deepEqual(track({ __TUG_DEMO_I18N__: { ru: {} } }), { label: 'Ritm', description: 'Ritmik kuy' });
        assert.deepEqual(track({}), { label: 'Ritm', description: 'Ritmik kuy' });
    });
});
