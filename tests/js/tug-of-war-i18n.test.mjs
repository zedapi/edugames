import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/tug-of-war/i18n.js', import.meta.url), 'utf8')
    .replace(/^import[\s\S]*?;\s*$/gm, '')
    .replace('window.i18n = new I18n();', 'globalThis.I18n = I18n;');

describe('tug-of-war language switch', () => {
    it('re-translates the result-save notice', () => {
        const nodes = {};
        const element = (id) => {
            nodes[id] ??= { textContent: '', setAttribute() {}, getAttribute: () => null };

            return nodes[id];
        };
        const context = {
            SETTINGS_STORAGE_KEY: 'tug',
            window: {
                __TUG_I18N__: {
                    uz: { resultSaveFailed: 'Natija saqlanmadi.', resultSaving: 'Saqlanmoqda…', resultEarlierFailed: 'Avvalgisi saqlanmadi.' },
                    en: { resultSaveFailed: 'The result was not saved.', resultSaving: 'Saving…', resultEarlierFailed: 'An earlier one was not saved.' },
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
    });
});

describe('tug-of-war page language', () => {
    function load({ config, docLang, stored, path }) {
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
                history: { state: { card: 'x' }, replaceState: (...args) => addresses.push(args), pushState: (...args) => addresses.push(args) },
                addEventListener() {},
            },
            document: {
                documentElement: { getAttribute: (name) => attributes[name], setAttribute: (name, value) => { attributes[name] = value; } },
                getElementById: () => null,
                querySelectorAll: () => buttons,
                addEventListener() {},
                dispatchEvent: () => events.push(attributes.lang),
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
    const demo = { mode: 'quiz', demoSlug: 'geography', questionLang: 'ru' };

    it('shows a subject demo in the page language and keeps the stored choice', () => {
        const page = load({ config: demo, docLang: 'ru', stored: 'uz', path });

        assert.equal(page.i18n.currentLang, 'ru');
        assert.equal(page.i18n.questionLang(), 'ru');
        assert.equal(page.storedLang(), 'uz');
    });

    it('changes only the interface of a subject demo, never its address', () => {
        const localeUrls = { de: { page: '/de/games/tug-of-war/geography' } };
        const page = load({ config: { ...demo, localeUrls }, docLang: 'ru', stored: 'uz', path });

        page.press('de');

        assert.equal(page.i18n.currentLang, 'de');
        assert.equal(page.i18n.questionLang(), 'ru');
        assert.equal(page.docLang(), 'de');
        assert.equal(page.storedLang(), 'de');
        assert.deepEqual(page.events, ['ru', 'de']);
        assert.deepEqual(page.addresses, []);
        assert.deepEqual(page.visited, []);
    });

    it('names the language of the questions, not of the page, on a language course', () => {
        const page = load({ config: { mode: 'quiz', demoSlug: 'en', questionLang: 'en' }, docLang: 'uz', path: '/uz/games/tug-of-war/en' });

        assert.equal(page.i18n.currentLang, 'uz');
        assert.equal(page.i18n.questionLang(), 'en');
    });

    it('stores and announces nothing on a press of the language it already shows', () => {
        const page = load({ config: demo, docLang: 'ru', stored: 'uz', path });

        page.press('ru');

        assert.equal(page.storedLang(), 'uz');
        assert.equal(page.events.length, 1);
    });

    for (const [name, config] of [['the maths demo', { mode: 'math', demoSlug: 'math' }], ['a user set', { mode: 'quiz', demoSlug: null }]]) {
        it(`shows ${name} in the page language, keeps the stored choice and switches in place`, () => {
            const page = load({ config, docLang: 'ru', stored: 'uz', path });

            assert.equal(page.i18n.currentLang, 'ru');
            assert.equal(page.i18n.questionLang(), '');
            assert.equal(page.storedLang(), 'uz');

            page.press('de');
            assert.equal(page.i18n.currentLang, 'de');
            assert.equal(page.storedLang(), 'de');
            assert.deepEqual(page.visited, []);
            assert.deepEqual(page.addresses, []);
        });
    }
});

describe('tug-of-war page without a supported language', () => {
    const fallback = (stored) => {
        const saved = JSON.stringify(stored ? { lang: stored } : {});
        const context = {
            SETTINGS_STORAGE_KEY: 'tug',
            localStorage: { getItem: () => saved },
            window: { __TUG_I18N__: { uz: {}, ru: {} } },
            document: { documentElement: { getAttribute: () => '' } },
        };

        vm.runInNewContext(source, context);

        return context.I18n.prototype.resolveInitialLang.call({});
    };

    it('takes the stored choice, then Uzbek', () => {
        assert.equal(fallback('ru'), 'ru');
        assert.equal(fallback(null), 'uz');
    });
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

const load = (globals) => {
    const context = { SETTINGS_STORAGE_KEY: 'tug', ...globals };
    vm.runInNewContext(source, context);

    return context;
};

describe('tug-of-war language button', () => {
    const toggleLabel = (config) => {
        const attributes = {};
        const { I18n } = load({
            window: { __TUG_I18N__: { ru: { interfaceLanguage: 'Язык интерфейса' } }, __GAME_CONFIG__: config },
            document: {},
        });
        const i18n = Object.create(I18n.prototype);
        i18n.langToggleFlag = {};
        i18n.langToggle = { setAttribute: (name, value) => { attributes[name] = value; } };
        i18n.langButtons = [{
            getAttribute: (name) => ({ 'data-lang': 'ru', 'data-short': 'RU' })[name],
            querySelector: (selector) => (selector === 'span' ? { textContent: 'Русский' } : null),
        }];
        i18n.updateToggleDisplay('ru');

        return attributes;
    };

    it('says it is the interface language on a subject demo', () => {
        const label = 'Язык интерфейса: Русский';

        assert.deepEqual(toggleLabel({ demoSlug: 'history', mode: 'quiz' }), { 'aria-label': label, title: label });
    });

    it('keeps the bare language name on the maths demo and a user set', () => {
        for (const config of [{ demoSlug: 'math', mode: 'math' }, { mode: 'quiz' }]) {
            assert.deepEqual(toggleLabel(config), { 'aria-label': 'Русский', title: 'Русский' });
        }
    });
});

describe('tug-of-war language menu placement', () => {
    const place = (top, innerHeight) => {
        const properties = {};
        const { I18n } = load({ window: { innerWidth: 740, innerHeight }, document: {} });
        const i18n = Object.create(I18n.prototype);
        i18n.langSelector = { dataset: {} };
        i18n.langToggle = { getBoundingClientRect: () => ({ left: 100, top, bottom: top + 40 }) };
        i18n.langMenu = {
            offsetWidth: 160,
            offsetHeight: 240,
            clientHeight: 238,
            scrollHeight: 270,
            style: { setProperty: (name, value) => { properties[name] = value; } },
        };
        i18n.syncLangMenuPlacement();

        return [i18n.langSelector.dataset.placement, properties['--lang-menu-space']];
    };

    it('limits the menu to the room on the side it opens to', () => {
        assert.deepEqual(place(200, 360), ['up', '180px']);
        assert.deepEqual(place(60, 360), ['down', '240px']);
        assert.deepEqual(place(10, 40), ['up', '0px']);
    });
});

