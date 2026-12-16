export function initViewControls({
    controls,
    toggle,
    panel,
    fullscreenButton = null,
    fullscreenTarget = null,
    labels = {},
    onFullscreenChange = null,
} = {}) {
    let open = false;
    let hideTimer = null;

    function applyPanelState() {
        if (!controls || !panel || !toggle) {
            return;
        }

        window.clearTimeout(hideTimer);
        hideTimer = null;
        panel.hidden = false;
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        panel.setAttribute('aria-hidden', open ? 'false' : 'true');

        if (open) {
            window.requestAnimationFrame(() => {
                window.requestAnimationFrame(() => {
                    if (!open) return;
                    controls.classList.add('is-open');
                    controls.classList.remove('is-collapsed');
                });
            });
            return;
        }

        controls.classList.remove('is-open');
        controls.classList.add('is-collapsed');
        hideTimer = window.setTimeout(() => {
            if (!open) panel.hidden = true;
        }, 300);
    }

    function setOpen(next) {
        open = !!next;
        applyPanelState();
    }

    function updateFullscreenIcon() {
        if (!fullscreenButton) return;
        const isFs = !!document.fullscreenElement;
        fullscreenButton.setAttribute('data-fullscreen-state', isFs ? 'exit' : 'enter');
        const label = isFs ? (labels.exit || 'Exit full screen') : (labels.enter || 'Full screen');
        fullscreenButton.setAttribute('aria-label', label);
        fullscreenButton.setAttribute('title', label);
    }

    async function toggleFullscreen() {
        const target = fullscreenTarget || document.documentElement;
        try {
            if (!document.fullscreenElement) {
                if (target.requestFullscreen) await target.requestFullscreen();
            } else {
                await document.exitFullscreen();
            }
        } catch (e) { /* ignore */ }
    }

    toggle?.addEventListener('click', () => setOpen(!open));
    fullscreenButton?.addEventListener('click', toggleFullscreen);
    document.addEventListener('fullscreenchange', () => {
        updateFullscreenIcon();
        if (typeof onFullscreenChange === 'function') onFullscreenChange();
    });
    const modalIsOpen = () => Boolean(document.querySelector('.modal-overlay.is-open'));
    document.addEventListener('click', (event) => {
        if (modalIsOpen() || (event.target instanceof Element && event.target.closest('.modal-overlay'))) {
            return;
        }
        if (open && controls && !controls.contains(event.target)) {
            setOpen(false);
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && open && !event.defaultPrevented && !modalIsOpen()) {
            setOpen(false);
            toggle?.focus();
        }
    });

    return { setOpen, isOpen: () => open, updateFullscreenIcon };
}
