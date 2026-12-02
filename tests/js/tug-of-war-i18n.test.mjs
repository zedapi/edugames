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
