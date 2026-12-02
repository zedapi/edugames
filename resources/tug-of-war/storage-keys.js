// Single source of truth for the tug-of-war storage keys.
//
// The settings key used to be re-typed as a literal in i18n.js, script.js and
// audio-panel.js. Those three copies could drift apart, and because script.js
// and audio-panel.js only fall back to their literal when the shared settings
// store is unavailable, a drift would silently split the saved settings.
export const SETTINGS_STORAGE_KEY = "edugames:tug-of-war:settings";
export const RESULT_OUTBOX_STORAGE_KEY = "edugames:tug-of-war:result-outbox";
