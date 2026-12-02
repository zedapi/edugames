export const THEME_MODES = Object.freeze(['system', 'light', 'dark']);

export function normalizeThemeMode(value) {
    return THEME_MODES.includes(value) ? value : 'system';
}

export function resolveTheme(mode, prefersDark = false) {
    const normalizedMode = normalizeThemeMode(mode);

    if (normalizedMode === 'system') {
        return prefersDark ? 'dark' : 'light';
    }

    return normalizedMode;
}
