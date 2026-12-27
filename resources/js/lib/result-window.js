import { copyText } from './copy-link.js';
import { trapDialogFocus } from './modal-focus.js';

const PRESS_GUARD_MS = 250;
const MAIN_ACTION = '[data-result-main]:not([disabled])';
const CLUSTER = '.view-controls--card';
const SEALED = '[data-guest-gate-seal], .game-play-topbar, .free-game-shell, .sread-stage';
const CLUSTER_BUTTONS = '.view-home-btn, .view-settings-btn, .lang-toggle';
const CONFETTI_PIECES = 36;
const CONFETTI_COLORS = ['#465fff', '#38bdf8', '#fb7185', '#fcd34d', '#4ade80'];
const CONFETTI_MAX_MS = 4000;
const COPIED_MS = 2000;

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

const clusterIsOpen = () => Boolean(document.querySelector?.(`${CLUSTER} [aria-expanded="true"]`));

const clusterButtons = () => [...document.querySelectorAll(CLUSTER_BUTTONS.split(', ').map((button) => `${CLUSTER} ${button}`).join(', '))]
    .filter((button) => button.getClientRects().length > 0);

const boards = (root) => [...(document.querySelectorAll?.(SEALED) ?? [])]
    .filter((node) => ! node.contains(root) && ! node.querySelector(CLUSTER));

const isShown = (node) => ! node.hidden && getComputedStyle(node).display !== 'none';

export function createResultWindow(root, {
    layerAbove = clusterIsOpen,
    beside = clusterButtons,
    pressGuardMs = PRESS_GUARD_MS,
    onClose = null,
    confetti = false,
} = {}) {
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
        const contentHeight = () => Math.max(content.offsetHeight, ...[...content.children].map((part) => part.offsetTop + part.offsetHeight));
        const fits = () => {
            const style = getComputedStyle(root);

            const title = offer.querySelector('strong');
            const cramped = title !== null && offer.parentElement.clientWidth <= 260
                && title.offsetHeight > 2.5 * parseFloat(getComputedStyle(title).lineHeight);

            return ! cramped && contentHeight() <= root.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom)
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

    const find = (selector) => root.querySelector(selector);
    const actions = find('.game-result__actions');
    const copy = find('[data-result-copy]');

    let pieces = null;
    let piecesTimer = null;
    let copiedTimer = null;
    let copyLabel = '';
    let usable = [];
    let focusOwed = false;

    const actionList = () => Array.from(actions?.children ?? []);
    const isUsable = (node) => isShown(node) && ! node.disabled;

    const layoutActions = () => {
        const all = actionList();

        if (all.length === 0) {
            return;
        }

        const shown = all.filter(isShown);
        const main = shown.find((node) => node.hasAttribute('data-result-main'));
        const wide = shown.length % 2 === 1 ? (main ?? shown[0]) : null;

        all.forEach((node) => node.toggleAttribute('data-result-wide', node === wide));
    };

    const nextAction = () => {
        const all = actionList();
        const at = all.findIndex((node) => node.hasAttribute('data-result-main'));
        const ordered = [...all.slice(at + 1), ...all.slice(0, at + 1)];

        return (at !== -1 && isUsable(all[at])) ? all[at] : ordered.find(isUsable);
    };

    const keepFocus = () => {
        focusOwed = false;

        if (release === null || guestGateIsOpen() || layerAbove?.()) {
            return;
        }

        const held = document.activeElement;
        const main = actionList().find((node) => node.hasAttribute('data-result-main'));

        if (main?.getAttribute('aria-busy') === 'true') {
            focusOwed = true;

            return;
        }

        const lost = held === root || held === document.body || (held === main && ! isUsable(main));

        if (lost) {
            nextAction()?.focus({ preventScroll: true });
        }
    };

    const actionsChanged = () => {
        const before = usable;

        layoutActions();
        usable = actionList().filter(isUsable);

        if (focusOwed || usable.length !== before.length || usable.some((node) => ! before.includes(node))) {
            keepFocus();
        }
    };

    const seal = () => boards(root).forEach((node) => node.setAttribute('inert', ''));
    const unseal = () => boards(root).forEach((node) => node.removeAttribute('inert'));

    const gateChanged = () => {
        if (release === null || guestGateIsOpen()) {
            return;
        }

        seal();

        if (! root.contains(document.activeElement) && ! beside?.().includes(document.activeElement)) {
            nextAction()?.focus({ preventScroll: true });
        }
    };

    const showCopied = (copied) => {
        const label = find('[data-result-copy-text]');
        const status = find('[data-result-copy-status]');

        window.clearTimeout(copiedTimer);
        copyLabel ||= label.textContent;
        copy.classList.toggle('is-copied', copied);
        label.textContent = copied ? copy.dataset.copied : copyLabel;

        if (status) {
            status.textContent = copied ? copy.dataset.copied : '';
        }

        if (copied) {
            copiedTimer = window.setTimeout(() => showCopied(false), COPIED_MS);
        }
    };

    const clearConfetti = () => {
        if (pieces === null) {
            return;
        }

        window.clearTimeout(piecesTimer);
        pieces.remove();
        pieces = null;
    };

    const dropConfetti = (wanted) => {
        clearConfetti();

        if (! wanted || root.dataset.tone !== 'won' || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        pieces = document.createElement('div');
        pieces.className = 'game-result__confetti';
        pieces.setAttribute('aria-hidden', 'true');

        for (let index = 0; index < CONFETTI_PIECES; index += 1) {
            const piece = document.createElement('span');

            piece.style.left = `${Math.random() * 100}%`;
            piece.style.backgroundColor = CONFETTI_COLORS[index % CONFETTI_COLORS.length];
            piece.style.animationDelay = `${Math.random() * 0.6}s`;
            piece.style.animationDuration = `${1.8 + Math.random() * 1.4}s`;
            pieces.append(piece);
        }

        root.prepend(pieces);
        piecesTimer = window.setTimeout(clearConfetti, CONFETTI_MAX_MS);
    };

    const close = ({ restoreFocus = false } = {}) => {
        root.hidden = true;
        clearConfetti();

        if (release !== null && ! guestGateIsOpen()) {
            unseal();
        }

        release?.(restoreFocus);
        release = null;
    };

    const dismiss = () => {
        close({ restoreFocus: true });
        onClose?.();
    };

    const sinceOpened = () => (release === null ? Infinity : performance.now() - openedAt);

    const write = (name, value) => {
        const node = root.querySelector(`[data-result-${name}]`);

        if (node) {
            node.textContent = String(value ?? '');
        }
    };

    ignoreEarlyPresses(root, sinceOpened, pressGuardMs);

    const cluster = document.querySelector?.(CLUSTER);

    if (cluster) {
        ignoreEarlyPresses(cluster, sinceOpened, pressGuardMs);
    }

    find('[data-result-close]')?.addEventListener?.('click', dismiss);
    copy?.addEventListener?.('click', async () => {
        if (await copyText(window.location.href)) {
            showCopied(true);
        }
    });

    if (actions?.children && typeof MutationObserver === 'function') {
        new MutationObserver(actionsChanged).observe(actions, { subtree: true, attributes: true, attributeFilter: ['hidden', 'disabled', 'style', 'class', 'aria-busy'] });
    }

    if (document.body && typeof MutationObserver === 'function') {
        new MutationObserver(gateChanged).observe(document.body, { attributeFilter: ['class'] });
    }

    const writeScore = (score) => {
        const box = find('[data-result-total]');

        if (box) {
            box.hidden = score === null;
        }

        if (score !== null) {
            write('score', score);
        }
    };

    const writeFacts = (facts) => {
        for (const [key, value] of Object.entries(facts)) {
            const item = find(`[data-result-fact-item="${key}"]`);
            const node = find(`[data-result-fact="${key}"]`);

            if (item) {
                item.hidden = value === null;
            }

            if (node && value !== null) {
                node.textContent = String(value);
            }
        }

        const panel = find('[data-result-facts]');

        if (panel) {
            panel.hidden = Array.from(panel.children ?? []).every((item) => item.hidden);
        }
    };

    const writeBadge = (badge) => {
        const pill = find('[data-result-badge]');

        if (pill) {
            pill.hidden = ! badge;
            write('badge-text', badge);
        }
    };

    const update = ({ tone, eyebrow, title, message, teams, score, facts, badge } = {}) => {
        if (tone !== undefined) {
            root.dataset.tone = tone;
        }

        for (const [name, value] of Object.entries({ eyebrow, title, message })) {
            if (value !== undefined) {
                write(name, value);
            }
        }

        teams?.forEach((team, index) => {
            write(`team-${index + 1}-name`, team.name);
            write(`team-${index + 1}-score`, team.score);
        });

        if (score !== undefined) {
            writeScore(score);
        }

        if (facts !== undefined) {
            writeFacts(facts);
        }

        if (badge !== undefined) {
            writeBadge(badge);
        }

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

            if (copy && copyLabel !== '') {
                showCopied(false);
            }

            layoutActions();
            usable = actionList().filter(isUsable);
            release = trapDialogFocus(root, {
                initialFocus: MAIN_ACTION,
                onEscape: (event) => {
                    if (onClose && ! event?.repeat) {
                        dismiss();
                    }
                },
                paused: (event) => guestGateIsOpen()
                    || (event?.key === 'Escape' && event.defaultPrevented)
                    || Boolean(layerAbove?.()),
                beside,
            });

            const main = actionList().find((node) => node.hasAttribute('data-result-main'));

            if (main && ! isUsable(main) && ! guestGateIsOpen() && ! layerAbove?.()) {
                nextAction()?.focus({ preventScroll: true });
            }

            seal();
            dropConfetti(data.confetti ?? confetti);
        },

        close,
    };
}
