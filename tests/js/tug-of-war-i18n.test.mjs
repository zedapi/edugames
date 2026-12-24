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
        const context = {
            SETTINGS_STORAGE_KEY: 'tug',
            CustomEvent: class {},
            localStorage: { getItem: (key) => saved.get(key) ?? null, setItem: (key, value) => saved.set(key, value) },
            window: {
                __TUG_I18N__: { uz: { startBtnText: 'Boshlash' }, ru: { startBtnText: 'Начать' }, de: { startBtnText: 'Start' } },
                __GAME_CONFIG__: config,
                location: { pathname: path, search: '?utm_source=x', hash: '#board', assign: (url) => visited.push(url) },
                history: { state: { card: 'x' }, replaceState: (...args) => addresses.push(args) },
                addEventListener() {},
            },
            document: {
                documentElement: { getAttribute: (name) => attributes[name], setAttribute: (name, value) => { attributes[name] = value; } },
                getElementById: () => null,
                querySelectorAll: () => buttons,
                addEventListener() {},
                dispatchEvent() {},
            },
        };

        vm.runInNewContext(source, context);

        return {
            i18n: new context.I18n(),
            visited,
            addresses,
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

    for (const [name, config] of [['the maths demo', { mode: 'math', demoSlug: 'math' }], ['a user set', { mode: 'quiz', demoSlug: null }]]) {
        it(`keeps the stored language and switches in place on ${name}`, () => {
            const page = load({ config, docLang: 'ru', stored: 'uz', path });

            assert.equal(page.i18n.currentLang, 'uz');

            page.press('de');
            assert.equal(page.i18n.currentLang, 'de');
            assert.equal(page.storedLang(), 'de');
            assert.deepEqual(page.visited, []);
        });
    }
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
});
