import { trapDialogFocus } from './modal-focus.js';

const PRESS_GUARD_MS = 250;
const MAIN_ACTION = '[data-result-main]:not([disabled])';

const guestGateIsOpen = () => Boolean(document.body?.classList?.contains('guest-gate-open'));

export function ignoreEarlyPresses(root, sinceOpened, guardMs = PRESS_GUARD_MS) {
    const swallow = (event) => {
        event.preventDefault();
        event.stopImmediatePropagation();
    };

    root.addEventListener('click', (event) => {
        if (sinceOpened() < guardMs) {
            swallow(event);
        }
    }, true);

    root.addEventListener('keydown', (event) => {
        if (event.repeat && sinceOpened() !== Infinity && (event.key === 'Enter' || event.key === ' ')) {
            swallow(event);
        }
    }, true);
}

export function createResultWindow(root, { layerAbove = null, beside = null, pressGuardMs = PRESS_GUARD_MS } = {}) {
    if (! root) {
        return null;
    }

    let release = null;
    let openedAt = 0;

    const offer = root.querySelector('[data-result-offer]');
    const notice = root.querySelector('.game-result__notice');

    let noticeStood = false;

    const holdFocus = (change) => {
        const held = offer.contains(document.activeElement);

        change();

        if (held && (offer.hidden || offer.getAttribute('aria-hidden') === 'true')) {
            root.focus({ preventScroll: true });
        }
    };

    const fitOffer = () => {
        if (! offer || root.hidden) {
            return;
        }

        const content = root.querySelector('.game-result__window');
        const fits = () => {
            const style = getComputedStyle(root);

            const title = offer.querySelector('strong');
            const cramped = title !== null && offer.parentElement.clientWidth <= 260
                && title.offsetHeight > 2.5 * parseFloat(getComputedStyle(title).lineHeight);

            return ! cramped && content.offsetHeight <= root.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom)
                && (! notice || notice.hidden || content.offsetTop >= notice.offsetTop + notice.offsetHeight);
        };

        offer.hidden = false;
        delete offer.dataset.compact;
        delete root.dataset.offerTight;

        if (offer.getClientRects().length === 0) {
            offer.hidden = true;

            return;
        }

        if (fits()) {
            return;
        }

        offer.dataset.compact = '';

        if (fits()) {
            return;
        }

        noticeStood ||= Boolean(notice) && ! notice.hidden;

        if (! noticeStood) {
            root.dataset.offerTight = '';
        }

        if (! fits()) {
            delete root.dataset.offerTight;
            offer.hidden = true;
        }
    };

    // aria-hidden keeps the reserved space and takes the link out of the focus trap.
    const yieldToNotice = () => holdFocus(() => {
        offer.setAttribute('aria-hidden', String(! notice.hidden));
        fitOffer();
    });
    const refit = () => holdFocus(fitOffer);

    if (offer) {
        window.addEventListener('resize', refit);

        if (notice) {
            new MutationObserver(yieldToNotice).observe(notice, { attributeFilter: ['hidden', 'data-state'] });
            yieldToNotice();
        }
    }

    const write = (name, value) => {
        const node = root.querySelector(`[data-result-${name}]`);

        if (node) {
            node.textContent = String(value ?? '');
        }
    };

    ignoreEarlyPresses(root, () => (release === null ? Infinity : performance.now() - openedAt), pressGuardMs);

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
            noticeStood &&= release !== null;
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
