import { bindFullscreenSwitch, createSettingsCard } from '../../js/lib/settings-card.js';
import { modalLayerIsOpen } from './page-ui.js';

export function initViewControls({
    controls,
    toggle,
    panel,
    fullscreenButton = null,
    fullscreenTarget = document.documentElement,
    onFullscreenChange = null,
} = {}) {
    bindFullscreenSwitch(fullscreenButton, { target: fullscreenTarget, onChange: () => onFullscreenChange?.() });

    return createSettingsCard({
        cluster: controls,
        toggle,
        panel,
        holdsOpen: (event) => modalLayerIsOpen() || Boolean(event.target.closest?.('.modal-overlay')),
    });
}
