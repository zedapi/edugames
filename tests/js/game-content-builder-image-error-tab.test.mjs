import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';
import * as errorReveal from '../../resources/js/lib/builder-error-reveal.js';

const appSource = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const builderSource = appSource.slice(
    appSource.indexOf('const normalizeBuilderType = (type) =>'),
    appSource.indexOf('\nwindow.onlineQuizSubjectForm = '),
);

function bootBuilder(questions) {
    const noop = () => {};
    const window = {
        crypto: globalThis.crypto,
        location: { origin: 'https://edugames.test' },
        setTimeout: () => 0,
        clearTimeout: noop,
        addEventListener: noop,
        dispatchEvent: noop,
        HTMLFormElement: { prototype: { submit: noop } },
    };
    const context = {
        window,
        document: { documentElement: { lang: 'en' }, visibilityState: 'visible', addEventListener: noop, querySelector: () => null },
        localStorage: { getItem: () => null, setItem: noop, removeItem: noop },
        URL,
        CustomEvent: class { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } },
        FormData: class { append() {} },
        readMigrated: () => null,
        ...errorReveal,
        revokeObjectUrl: noop,
        replaceObjectUrl: noop,
        resolveCachedImagePreviewUrl: async (url) => url,
        mediaReference: (uuid, legacy = '') => String(uuid ?? '').trim() || String(legacy ?? '').trim(),
        mediaFieldName: (base) => `${base}_uuid`,
        requestJsonWithSessionRecovery: async () => ({ response: { ok: true, status: 200 }, payload: {} }),
    };

    vm.runInNewContext(builderSource, context);

    const builder = context.window.gameContentBuilder({
        min: 1,
        max: 10,
        restoreDraft: false,
        initial: { game_key: 'tug_of_war', visibility: 'private', questions },
        labels: {},
    });
    builder.$nextTick = (callback) => callback?.();
    builder.$refs = {};
    builder.init();

    return builder;
}

const testQuestion = (prompt, extra = {}) => ({
    type: 'test',
    prompt,
    correct_option: 0,
    options: [{ text: 'A' }, { text: 'B' }],
    ...extra,
});
const yesNoQuestion = (prompt, extra = {}) => ({ type: 'yes_no', prompt, correct_bool: true, ...extra });
const gone = 'The picture for “1. True / False” is no longer available. Please upload it again.';

describe('content set builder card image error after a refused save', () => {
    it('opens the type tab of the first question whose picture was refused, so its card error is on screen', () => {
        const builder = bootBuilder([testQuestion('Q1'), testQuestion('Q2'), yesNoQuestion('S1', { imageError: gone })]);

        assert.equal(builder.activeType, 'yes_no');
        assert.equal(builder.questions[2].imageError, gone);
    });

    it('keeps the first question type open when no card carries an image error', () => {
        const builder = bootBuilder([testQuestion('Q1'), yesNoQuestion('S1')]);

        assert.equal(builder.activeType, 'test');
    });
});
