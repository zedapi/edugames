import { cleanCaption, commandOf, createLiveConnection, isPress, sentSoundOf } from '../lib/live-connection.js';

const TICK_MS = 500;
const DONE_EVENT = 'live-command-done';
const FOCUS_EVENT = 'live-focus';
const SITUATION = ['live-match-state', 'live-show-state', 'live-state-heading'];
const FOCUS_AFTER = { start: SITUATION, hide: SITUATION, resume: SITUATION, stop: SITUATION, put_on_air: SITUATION, take_off_air: SITUATION, save_caption: ['live-caption'] };
const FRAMES_UNTIL_DIALOG_RETURNS_FOCUS = 2;
const TOP_IS_HELD_MS = 500;
const PERSON_ACTS = ['pointerdown', 'keydown', 'wheel'];
const KIND_FIELD = /^mountedActions(\.\d+(\.data(\.source)?)?)?$/;
const GAP_BELOW_TOP_BAR = 8;

let isDialogChanging = false;
let kind;

const page = () => document.querySelector('.admin-live-page');
const bar = () => document.querySelector('[data-live-facts]');
const facts = () => ({ on: false, hidden: false, confirmed: false, channel: '', every: 10000, ...JSON.parse(bar()?.dataset.liveFacts ?? '{}') });

function lockConfirmationsAtFirst(confirm) {
    let timer;

    document.addEventListener('x-modal-opened', ({ detail }) => {
        const button = document.getElementById(detail.id)?.querySelector('[data-live-lock]');

        if (! button) return;

        window.clearTimeout(timer);
        confirm.locked = true;
        timer = window.setTimeout(() => {
            confirm.locked = false;
        }, Number(button.dataset.liveLock));
    });
}

function afterFrames(count, callback) {
    if (count === 0) callback();
    else window.requestAnimationFrame(() => afterFrames(count - 1, callback));
}

function openDialogsAtTheirTop() {
    document.addEventListener('x-modal-opened', ({ detail }) => {
        const dialog = document.getElementById(detail.id);
        if (! dialog) return;

        const opening = new AbortController();
        const { signal } = opening;
        const moveToTop = () => {
            if (signal.aborted) return;
            dialog.querySelectorAll('.fi-modal-window-ctn, .fi-modal-window').forEach((part) => { part.scrollTop = 0; });
        };

        PERSON_ACTS.forEach((act) => document.addEventListener(act, ({ repeat }) => repeat || opening.abort(), { capture: true, passive: true, signal }));
        dialog.addEventListener('focusin', () => {
            window.queueMicrotask(moveToTop);
            dialog.addEventListener('scroll', moveToTop, { capture: true, signal });
            window.setTimeout(() => opening.abort(), TOP_IS_HELD_MS);
        }, { once: true, signal });
    });
}

function storeWhatFieldsShow() {
    document.querySelectorAll('.admin-live-page .fi-modal-open select').forEach((field) => field.dispatchEvent(new Event('change')));
}

function lockStartUntilKindIsAnswered(confirm) {
    const questions = new Set();
    const ask = (question) => {
        questions.add(question);
        confirm.waiting = true;
    };
    const settle = (question) => {
        questions.delete(question);
        confirm.waiting = questions.size > 0;
    };

    document.addEventListener('change', ({ target }) => {
        if (target.matches('.admin-live-page .fi-modal-open input[type="radio"]')) ask('choice');
    }, true);
    document.addEventListener('x-modal-opened', () => {
        questions.clear();
        confirm.waiting = false;
    });

    return {
        sent(message, updates) {
            if (questions.has('choice') || Object.keys(updates).some((field) => KIND_FIELD.test(field))) ask(message);
            settle('choice');
        },
        settle,
    };
}

function keepFocusOfLockedButton() {
    let focused = null;
    let left = null;

    document.addEventListener('focusin', ({ target }) => { focused = target; });
    new MutationObserver((changes) => changes.forEach(({ target }) => {
        const dialog = target.closest('.fi-modal-open :is(.fi-modal-window, .fi-modal-window-ctn)[tabindex]');
        if (! dialog || ! target.matches('[data-live-lock]')) return;

        if (target.disabled && focused === target && [target, document.body].includes(document.activeElement)) {
            left = target;
            dialog.focus({ preventScroll: true });
        } else if (! target.disabled && left === target) {
            left = null;
            if (document.activeElement === dialog) target.focus({ preventScroll: true });
        }
    })).observe(document, { attributeFilter: ['disabled'], subtree: true });
}

function ignoreHeldEnterInDialogs() {
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && event.repeat && event.target.closest('.admin-live-page .fi-modal-open')) event.preventDefault();
    }, true);
}

function watchDialogs() {
    let isDialogOpen = false;

    window.addEventListener('sync-action-modals', ({ detail }) => {
        const wasDialogOpen = isDialogOpen;

        isDialogOpen = detail.newActionNestingIndex !== null;
        if (! wasDialogOpen && ! isDialogOpen) return;

        isDialogChanging = true;
        window.setTimeout(() => {
            isDialogChanging = false;
        });
    });
}

function afterDialogReturnsFocus(callback) {
    const { nextTick } = window.Alpine;

    nextTick(() => nextTick(() => afterFrames(FRAMES_UNTIL_DIALOG_RETURNS_FOCUS, () => nextTick(callback))));
}

function whenFocusIsFree(callback) {
    window.queueMicrotask(() => (isDialogChanging ? afterDialogReturnsFocus(callback) : callback()));
}

function freeCommandsOfTopBar(target) {
    const command = [...document.querySelectorAll('.admin-live-bar button')].find((button) => button.offsetParent);
    if (! command) return;

    const freeFrom = document.querySelector('.fi-topbar').getBoundingClientRect().bottom + GAP_BELOW_TOP_BAR;
    const hidden = freeFrom - command.getBoundingClientRect().top;
    const { top, bottom } = target.getBoundingClientRect();

    if (hidden > 0) window.scrollBy(0, bottom + hidden <= window.innerHeight ? -hidden : top - freeFrom);
}

function focusFirstOf(ids) {
    whenFocusIsFree(() => {
        const target = ids.map((id) => document.getElementById(id)).find((element) => element?.offsetParent);

        target?.focus({ preventScroll: true });
        if (! target || target.matches('input')) return;

        const { top } = target.getBoundingClientRect();
        const { scrollMarginTop } = window.getComputedStyle(target);
        const isInView = ids === SITUATION ? target.parentElement.getBoundingClientRect().bottom <= window.innerHeight : top <= window.innerHeight / 2;

        if (top < parseFloat(scrollMarginTop) || ! isInView) target.scrollIntoView({ block: 'start' });
        if (ids === SITUATION) freeCommandsOfTopBar(target);
    });
}

document.addEventListener('alpine:init', () => {
    window.Alpine.store('liveConfirm', { locked: false, waiting: false });
    lockConfirmationsAtFirst(window.Alpine.store('liveConfirm'));
    kind = lockStartUntilKindIsAnswered(window.Alpine.store('liveConfirm'));
    openDialogsAtTheirTop();
    keepFocusOfLockedButton();
    ignoreHeldEnterInDialogs();
    watchDialogs();

    window.Alpine.store('liveConnection', {
        problem: null,
        unsent: [],
        undone: [],
        dismiss() {},
        reload: () => window.location.reload(),
    });
});

document.addEventListener('livewire:init', () => {
    let finish = () => {};

    const start = () => {
        const view = window.Alpine.store('liveConnection');
        const connection = createLiveConnection({ view, facts, refreshEvery: () => facts().every });
        const isPage = (message) => message.component.el === page();

        view.dismiss = () => connection.dismiss();
        finish = (command) => connection.done(command);

        window.Livewire.interceptRequest(({ request, onSend, onError, onFailure, onSuccess }) => {
            const message = [...request.messages].find(isPage);

            onSend(() => {
                const mounted = message?.component.ephemeral?.mountedActions?.at(-1)?.name ?? null;

                const calls = [...(message?.actions ?? [])];

                connection.sent(request, commandOf(calls, mounted), isPress(calls), cleanCaption(message?.component.ephemeral?.caption), sentSoundOf(calls));
            });
            onError(({ response, preventDefault }) => {
                preventDefault();
                connection.failed(request, response.status);
            });
            onFailure(() => connection.failed(request));
            onSuccess(() => connection.succeeded(request));
        });

        window.Livewire.interceptMessage(({ message, onSend, onSuccess, onSkipped, onFinish }) => {
            if (! isPage(message)) return;

            let isAnswered = false;

            onSend(({ payload }) => kind.sent(message, payload.updates));
            onFinish(() => isAnswered || kind.settle(message));
            onSuccess(({ onRender }) => {
                const wasInMatch = document.activeElement?.closest('.admin-live-found');

                isAnswered = true;
                onRender(() => {
                    connection.refreshed();
                    window.Alpine.nextTick(() => {
                        storeWhatFieldsShow();
                        kind.settle(message);
                    });
                    if (wasInMatch && document.activeElement === document.body) focusFirstOf(['live-match-notice', 'live-found-heading', 'live-match-state']);
                });
            });
            onSkipped(() => connection.refreshed());
        });

        window.addEventListener('offline', () => connection.disconnected());
        document.addEventListener('visibilitychange', () => connection.seen());
        window.setInterval(() => connection.tick(! document.hidden), TICK_MS);

        if (! navigator.onLine) connection.disconnected();
    };

    document.addEventListener('livewire:initialized', start, { once: true });

    window.Livewire.on(DONE_EVENT, ({ command }) => {
        finish(command);

        if (FOCUS_AFTER[command]) focusFirstOf(FOCUS_AFTER[command]);
    });

    window.Livewire.on(FOCUS_EVENT, ({ ids }) => focusFirstOf(ids));
});
