import { bindFullscreenSwitch, createSettingsCard } from '../../js/lib/settings-card.js';
import { modalLayerIsOpen } from './page-ui.js';

export function initViewControls({
    controls,
    toggle,
    panel,
    fullscreenButton = null,
    fullscreenTarget = document.documentElement,
    labels = null,
    onFullscreenChange = null,
} = {}) {
    const nameFullscreenButton = () => {
        if (!labels || !fullscreenButton) return;
        const isFullscreen = Boolean(document.fullscreenElement);
        const label = isFullscreen ? labels.exit : labels.enter;
        fullscreenButton.dataset.fullscreenState = isFullscreen ? 'exit' : 'enter';
        fullscreenButton.setAttribute('aria-label', label);
        fullscreenButton.setAttribute('title', label);
    };

    bindFullscreenSwitch(fullscreenButton, {
        target: fullscreenTarget,
        onChange: () => {
            nameFullscreenButton();
            onFullscreenChange?.();
        },
    });

    return createSettingsCard({
        cluster: controls,
        toggle,
        panel,
        holdsOpen: (event) => modalLayerIsOpen() || Boolean(event.target.closest?.('.modal-overlay')),
    });
}
