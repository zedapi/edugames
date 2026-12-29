import { cleanCaption, commandOf, createLiveConnection, isPress, sentSoundOf } from '../lib/live-connection.js';

const TICK_MS = 500;
const DONE_EVENT = 'live-command-done';
const FOCUS_EVENT = 'live-focus';
const SITUATION = ['live-match-state', 'live-show-state', 'live-state-heading'];
const FOCUS_AFTER = { start: SITUATION, hide: SITUATION, resume: SITUATION, stop: SITUATION, put_on_air: SITUATION, take_off_air: SITUATION, save_caption: ['live-caption'] };
const FRAMES_UNTIL_DIALOG_RETURNS_FOCUS = 2;
const TOP_IS_HELD_MS = 500;
const PERSON_ACTS = ['pointerdown', 'keydown', 'wheel'];

let isDialogChanging = false;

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

        PERSON_ACTS.forEach((act) => document.addEventListener(act, () => opening.abort(), { capture: true, passive: true, signal }));
        dialog.addEventListener('focusin', () => {
            window.queueMicrotask(moveToTop);
            dialog.addEventListener('scroll', moveToTop, { capture: true, signal });
            window.setTimeout(() => opening.abort(), TOP_IS_HELD_MS);
        }, { once: true, signal });
    });
}

function storeWhatFieldsShow() {
    window.Alpine.nextTick(() => {
        document.querySelectorAll('.admin-live-page .fi-modal-open select').forEach((field) => field.dispatchEvent(new Event('change')));
    });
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

function focusFirstOf(ids) {
    whenFocusIsFree(() => {
        const target = ids.map((id) => document.getElementById(id)).find((element) => element?.offsetParent);

        target?.focus({ preventScroll: true });
        if (! target || target.matches('input')) return;

        const { top } = target.getBoundingClientRect();
        const { scrollMarginTop } = window.getComputedStyle(target);
        const isInView = ids === SITUATION ? target.parentElement.getBoundingClientRect().bottom <= window.innerHeight : top <= window.innerHeight / 2;

        if (top < parseFloat(scrollMarginTop) || ! isInView) target.scrollIntoView({ block: 'start' });
    });
}

document.addEventListener('alpine:init', () => {
    window.Alpine.store('liveConfirm', { locked: false });
    lockConfirmationsAtFirst(window.Alpine.store('liveConfirm'));
    openDialogsAtTheirTop();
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

        window.Livewire.interceptMessage(({ message, onSuccess, onSkipped }) => {
            if (! isPage(message)) return;

            onSuccess(({ onRender }) => {
                const wasInMatch = document.activeElement?.closest('.admin-live-found');

                onRender(() => {
                    connection.refreshed();
                    storeWhatFieldsShow();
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
