import '../css/guest-gate.css';
import '../tug-of-war/style.css';
import '../tug-of-war/audio-panel.css';
import '../tug-of-war/mathjax.js';
import '../tug-of-war/i18n.js';
import '../tug-of-war/audio-panel.js';
import { createContentProtection } from './lib/content-protection';
import { watchCsrfTokenIdleRefresh } from './lib/csrf-session';

if (window.__EDUGAMES_SECURITY__?.enabled !== false && !window.__edugamesSecurityReady) {
    window.__edugamesSecurityReady = true;
    createContentProtection({
        threshold: Number(window.__EDUGAMES_SECURITY__?.threshold) || 160,
    }).start();
}

watchCsrfTokenIdleRefresh();

import '../tug-of-war/script.js';
import './game-background/index.js';
