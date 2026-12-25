import { trapDialogFocus } from './modal-focus.js';

const PRESS_GUARD_MS = 250;
const MAIN_ACTION = '[data-result-main]:not([disabled])';

const guestGateIsOpen = () => Boolean(document.body?.classList?.contains('guest-gate-open'));

export function createResultWindow(root, { layerAbove = null, beside = null } = {}) {
    if (! root) {
        return null;
    }

    let release = null;
    let openedAt = 0;

    const offer = root.querySelector('[data-result-offer]');
    const notice = root.querySelector('.game-result__notice');

    const fitOffer = () => {
        if (! offer || root.hidden) {
            return;
        }

        const content = root.querySelector('.game-result__window');
        const fits = () => {
            const style = getComputedStyle(root);

            return content.offsetHeight <= root.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom);
        };

        offer.hidden = false;
        delete offer.dataset.compact;
        delete root.dataset.offerTight;

        if (fits()) {
            return;
        }

        offer.dataset.compact = '';

        if (fits()) {
            return;
        }

        root.dataset.offerTight = '';

        if (! fits()) {
            delete root.dataset.offerTight;
            offer.hidden = true;
        }
    };

    // aria-hidden keeps the reserved space and takes the link out of the focus trap.
    const yieldToNotice = () => offer.setAttribute('aria-hidden', String(! notice.hidden));

    if (offer) {
        window.addEventListener('resize', fitOffer);

        if (notice) {
            new MutationObserver(yieldToNotice).observe(notice, { attributeFilter: ['hidden'] });
            yieldToNotice();
        }
    }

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

        fitOffer();
    };

    return {
        get isOpen() {
            return release !== null;
        },

        update,

        open(data = {}) {
            update(data);
            root.hidden = false;
            fitOffer();

            if (release !== null) {
                return;
            }

            openedAt = performance.now();
            release = trapDialogFocus(root, {
                initialFocus: MAIN_ACTION,
                onEscape: () => {},
                paused: () => guestGateIsOpen() || Boolean(layerAbove?.()),
                beside,
            });
        },

        close({ restoreFocus = false } = {}) {
            root.hidden = true;
            release?.(restoreFocus);
            release = null;
        },
    };
}
