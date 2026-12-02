import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
    normalizeThemeMode,
    resolveTheme,
    THEME_MODES,
} from '../../resources/js/layout/theme-preference.js';

describe('theme preference', () => {
    it('accepts only the supported preference modes', () => {
        assert.deepEqual(THEME_MODES, ['system', 'light', 'dark']);
        assert.equal(normalizeThemeMode('system'), 'system');
        assert.equal(normalizeThemeMode('light'), 'light');
        assert.equal(normalizeThemeMode('dark'), 'dark');
        assert.equal(normalizeThemeMode('unknown'), 'system');
        assert.equal(normalizeThemeMode(null), 'system');
    });

    it('follows the operating system only in system mode', () => {
        assert.equal(resolveTheme('system', false), 'light');
        assert.equal(resolveTheme('system', true), 'dark');
        assert.equal(resolveTheme('light', true), 'light');
        assert.equal(resolveTheme('dark', false), 'dark');
    });
});
