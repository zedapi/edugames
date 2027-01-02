// Shared modal focus behaviour for dialogs that are not built on `uiModal()`.
// Same contract: initial focus inside the dialog, Tab trapped, Escape closes,
// body scroll locked, focus returned to the opener.

const FOCUSABLE_SELECTOR = 'a[href], button:not([disabled]), textarea:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])';

let bodyLockCount = 0;
let previousBodyOverflow = '';

export function acquireBodyScrollLock() {
    if (bodyLockCount === 0) {
        previousBodyOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
    }

    bodyLockCount += 1;
}

export function releaseBodyScrollLock() {
    bodyLockCount = Math.max(0, bodyLockCount - 1);

    if (bodyLockCount === 0) {
        document.body.style.overflow = previousBodyOverflow;
        previousBodyOverflow = '';
    }
}

function isHidden(element) {
    if (!(element instanceof HTMLElement)) {
        return true;
    }

    if (element.hidden || element.getAttribute('aria-hidden') === 'true' || element.getAttribute('type') === 'hidden') {
        return true;
    }

    return Boolean(element.closest('[hidden], [inert], [aria-hidden="true"], [style*="display: none"]'));
}

export function focusableElementsWithin(container) {
    if (!(container instanceof HTMLElement)) {
        return [];
    }

    return Array.from(container.querySelectorAll(FOCUSABLE_SELECTOR)).filter((element) => !isHidden(element));
}

/**
 * Installs a keydown trap on the document while the dialog is open. Returns a
 * release function that restores focus and the body scroll lock.
 */
export function trapDialogFocus(dialog, { onEscape = null, initialFocus = null, restoreFocus = true, paused = null, beside = null } = {}) {
    if (!(dialog instanceof HTMLElement)) {
        return () => {};
    }

    const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;

    acquireBodyScrollLock();

    const handleKeydown = (event) => {
        if (paused?.(event)) {
            return;
        }

        // A handled key goes no further: this capture-phase listener seals the window- and
        // document-level handlers under the dialog.
        if (event.key === 'Escape') {
            if (typeof onEscape === 'function') {
                event.preventDefault();
                event.stopPropagation();
                onEscape(event);
            }

            return;
        }

        if (event.key !== 'Tab') {
            return;
        }

        const focusable = focusableElementsWithin(dialog);

        if (focusable.length === 0) {
            event.preventDefault();
            event.stopPropagation();
            dialog.focus({ preventScroll: true });

            return;
        }

        const neighbours = beside?.() ?? [];
        const active = document.activeElement;

        if (neighbours.length > 0) {
            const shown = focusable.filter((element) => element.getClientRects().length > 0);
            const ring = [...shown, ...neighbours];
            const index = ring.indexOf(active);
            const step = event.shiftKey ? -1 : 1;
            const next = index === -1 ? (event.shiftKey ? Math.max(shown.length - 1, 0) : 0) : (index + step + ring.length) % ring.length;

            event.preventDefault();
            event.stopPropagation();
            ring[next].focus();

            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];

        if (event.shiftKey && (active === first || !dialog.contains(active))) {
            event.preventDefault();
            event.stopPropagation();
            last.focus();

            return;
        }

        if (!event.shiftKey && (active === last || !dialog.contains(active))) {
            event.preventDefault();
            event.stopPropagation();
            first.focus();

            return;
        }

        event.stopPropagation();
    };

    document.addEventListener('keydown', handleKeydown, true);

    const focusable = focusableElementsWithin(dialog);
    const configured = typeof initialFocus === 'string' && initialFocus !== ''
        ? (focusable.find((element) => element.matches(initialFocus)) ?? dialog.querySelector(initialFocus))
        : null;

    if (! paused?.()) {
        (configured || focusable[0] || dialog).focus({ preventScroll: true });
    }

    return (restoreFocusOverride = restoreFocus) => {
        document.removeEventListener('keydown', handleKeydown, true);
        releaseBodyScrollLock();

        if (restoreFocusOverride && opener instanceof HTMLElement && document.contains(opener)) {
            opener.focus({ preventScroll: true });
        }
    };
}
