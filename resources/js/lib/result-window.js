import { trapDialogFocus } from './modal-focus.js';

const PRESS_GUARD_MS = 250;
const MAIN_ACTION = '[data-result-main]:not([disabled])';

const guestGateIsOpen = () => Boolean(document.body?.classList?.contains('guest-gate-open'));

export function createResultWindow(root, { layerAbove = null } = {}) {
    const dialog = root?.querySelector?.('[data-result-window]') ?? null;

    if (! dialog) {
        return null;
    }

    let release = null;
    let openedAt = 0;

    const write = (name, value) => {
        const node = root.querySelector(`[data-result-${name}]`);

        if (node) {
            node.textContent = String(value ?? '');
        }
    };

    const swallow = (event) => {
        event.preventDefault();
        event.stopImmediatePropagation();
    };

    root.addEventListener('click', (event) => {
        if (release !== null && performance.now() - openedAt < PRESS_GUARD_MS) {
            swallow(event);
        }
    }, true);

    root.addEventListener('keydown', (event) => {
        if (event.repeat && (event.key === 'Enter' || event.key === ' ')) {
            swallow(event);
        }
    }, true);

    const update = ({ tone, eyebrow, title, message, teams } = {}) => {
        if (tone !== undefined) {
            root.dataset.tone = tone;
        }

        for (const [name, value] of Object.entries({ eyebrow, title, message })) {
            if (value !== undefined) {
                write(name, value);
            }
        }

        teams?.forEach(({ name, score }, index) => {
            write(`team-${index + 1}-name`, name);
            write(`team-${index + 1}-score`, score);
        });
    };

    return {
        get isOpen() {
            return release !== null;
        },

        update,

        open(data = {}) {
            update(data);
            root.hidden = false;

            if (release !== null) {
                return;
            }

            openedAt = performance.now();
            release = trapDialogFocus(dialog, {
                initialFocus: MAIN_ACTION,
                onEscape: () => {},
                paused: () => guestGateIsOpen() || Boolean(layerAbove?.()),
            });
        },

        close({ restoreFocus = false } = {}) {
            root.hidden = true;
            release?.(restoreFocus);
            release = null;
        },
    };
}
