import { commandOf, createLiveConnection, isPress } from '../lib/live-connection.js';

const TICK_MS = 500;
const DONE_EVENT = 'live-command-done';
const REMOVES_ITS_BUTTON = ['hide', 'stop'];
const FRAMES_UNTIL_DIALOG_RETURNS_FOCUS = 4;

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

function focusState() {
    afterFrames(FRAMES_UNTIL_DIALOG_RETURNS_FOCUS, () => {
        const heading = document.getElementById('live-state-heading');

        heading?.focus({ preventScroll: true });
        heading?.scrollIntoView({ block: 'nearest' });
    });
}

document.addEventListener('alpine:init', () => {
    window.Alpine.store('liveConfirm', { locked: false });
    lockConfirmationsAtFirst(window.Alpine.store('liveConfirm'));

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

                connection.sent(request, commandOf(calls, mounted), isPress(calls));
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

            onSuccess(({ onRender }) => onRender(() => connection.refreshed()));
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

        if (REMOVES_ITS_BUTTON.includes(command)) focusState();
    });
});
