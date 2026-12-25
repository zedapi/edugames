import { createResultWindow } from '../../js/lib/result-window.js';

const OPEN_RESULT = '.game-result:not([hidden])';

export const modalLayerIsOpen = () => Boolean(document.querySelector('.modal-overlay.is-open'));

export function initFreeGameResult(root, card) {
    const result = createResultWindow(root, { layerAbove: () => modalLayerIsOpen() || card.isOpen });

    if (!result) {
        return null;
    }

    return {
        get isOpen() {
            return result.isOpen;
        },
        update: result.update,
        close: result.close,
        open(data) {
            card.setOpen(false);
            result.open(data);
        },
    };
}

export function initFreeGamePage({
    rootSelector = '[data-free-game-page]',
    modalSelector = '#modal',
    lockBody = true,
    onCloseRequest = null,
} = {}) {
    const root = typeof rootSelector === 'string' ? document.querySelector(rootSelector) : rootSelector;
    const modal = typeof modalSelector === 'string' ? document.querySelector(modalSelector) : modalSelector;
    let lastFocused = null;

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
            const first = modal.querySelector('[data-modal-initial]') || modal.querySelector('[data-modal-close]') || getFocusable()[0];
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
            const result = document.querySelector(OPEN_RESULT);
            const target = result && !result.contains(lastFocused)
                ? result.querySelector('[data-result-main]:not([hidden])') ?? result
                : lastFocused;

            target.focus();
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
                if (event.defaultPrevented) {
                    return;
                }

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
    };
}
