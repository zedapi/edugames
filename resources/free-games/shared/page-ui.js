export function initFreeGamePage({
    rootSelector = '[data-free-game-page]',
    modalSelector = '#modal',
    lockBody = true,
    onCloseRequest = null,
} = {}) {
    const root = typeof rootSelector === 'string' ? document.querySelector(rootSelector) : rootSelector;
    const modal = typeof modalSelector === 'string' ? document.querySelector(modalSelector) : modalSelector;
    const triggers = root ? Array.from(root.querySelectorAll('[data-panel-target]')) : [];
    const defaultPanel = root?.dataset.activePanel || 'play';
    const stackedLayoutQuery = typeof window !== 'undefined'
        ? window.matchMedia('(max-width: 1023px)')
        : null;
    let lastFocused = null;

    function getPanels() {
        if (!root) {
            return [];
        }

        return Array.from(root.querySelectorAll('[data-panel]'));
    }

    function applyPanelState(panel) {
        if (!root) {
            return;
        }

        if (stackedLayoutQuery?.matches) {
            root.dataset.activePanel = 'all';

            triggers.forEach((trigger) => {
                trigger.classList.remove('is-active');
                trigger.setAttribute('aria-selected', 'false');
                trigger.setAttribute('tabindex', '-1');
            });

            getPanels().forEach((element) => {
                element.setAttribute('aria-hidden', 'false');
            });

            return;
        }

        const next = panel === 'leaderboard' ? 'leaderboard' : 'play';
        root.dataset.activePanel = next;

        triggers.forEach((trigger) => {
            const active = trigger.dataset.panelTarget === next;
            trigger.classList.toggle('is-active', active);
            trigger.setAttribute('aria-selected', active ? 'true' : 'false');
            trigger.setAttribute('tabindex', active ? '0' : '-1');
        });

        getPanels().forEach((element) => {
            const active = element.dataset.panel === next;
            element.setAttribute('aria-hidden', active ? 'false' : 'true');
        });
    }

    function setPanel(panel) {
        if (!root) {
            return;
        }

        const next = panel === 'leaderboard' ? 'leaderboard' : 'play';
        applyPanelState(next);
    }

    function isModalOpen() {
        return Boolean(modal?.classList.contains('is-open'));
    }

    function getFocusable() {
        if (!modal) {
            return [];
        }

        return Array.from(
            modal.querySelectorAll(
                'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])',
            ),
        ).filter((element) => !element.hasAttribute('disabled') && element.getAttribute('aria-hidden') !== 'true');
    }

    function openModal() {
        if (!modal) {
            return;
        }

        lastFocused = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        modal.removeAttribute('inert');
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        if (lockBody) {
            document.body.classList.add('overflow-hidden');
        }

        queueMicrotask(() => {
            const first = modal.querySelector('[data-modal-close]') || getFocusable()[0];
            if (first instanceof HTMLElement) {
                first.focus();
            }
        });
    }

    function closeModal({ restoreFocus = true } = {}) {
        if (!modal) {
            return;
        }

        const activeElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        const activeInsideModal = activeElement && modal.contains(activeElement) ? activeElement : null;
        const focusTarget = restoreFocus && lastFocused instanceof HTMLElement ? lastFocused : null;

        if (activeInsideModal) {
            if (focusTarget && focusTarget !== activeInsideModal) {
                focusTarget.focus();
            } else {
                activeInsideModal.blur();
            }
        }

        modal.classList.remove('is-open');
        modal.setAttribute('inert', '');
        modal.setAttribute('aria-hidden', 'true');
        if (lockBody) {
            document.body.classList.remove('overflow-hidden');
        }

        if (restoreFocus && lastFocused instanceof HTMLElement) {
            lastFocused.focus();
        }
    }

    if (root) {
        setPanel(defaultPanel);

        triggers.forEach((trigger) => {
            trigger.addEventListener('click', () => {
                setPanel(trigger.dataset.panelTarget || 'play');
            });
        });

        if (stackedLayoutQuery) {
            stackedLayoutQuery.addEventListener('change', () => {
                const current = root.dataset.activePanel === 'leaderboard' ? 'leaderboard' : defaultPanel;
                applyPanelState(current);
            });
        }
    }

    if (modal) {
        modal.setAttribute('inert', '');
        modal.setAttribute('aria-hidden', 'true');

        modal.addEventListener('click', (event) => {
            if (event.target === modal || event.target.closest('[data-modal-close]')) {
                onCloseRequest?.();
            }
        });

        document.addEventListener('keydown', (event) => {
            if (!isModalOpen()) {
                return;
            }

            if (event.key === 'Escape') {
                event.preventDefault();
                onCloseRequest?.();
                return;
            }

            if (event.key !== 'Tab') {
                return;
            }

            const focusable = getFocusable();
            if (focusable.length === 0) {
                return;
            }

            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            const active = document.activeElement;

            if (event.shiftKey && active === first) {
                event.preventDefault();
                last.focus();
                return;
            }

            if (!event.shiftKey && active === last) {
                event.preventDefault();
                first.focus();
            }
        });
    }

    return {
        closeModal,
        isModalOpen,
        openModal,
        setPanel,
    };
}
