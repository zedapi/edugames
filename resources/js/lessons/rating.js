import { trapDialogFocus } from '../lib/modal-focus.js';
import { sendInSession } from './send.js';

const STORAGE_PREFIX = 'edugames:lesson-rating:';
const SETTLE_MS = 250;
const EXPLAINED = [401, 403, 429];

const offered = new Set();
let current = null;

const wasOffered = (lesson) => {
    try {
        return offered.has(lesson) || window.localStorage.getItem(STORAGE_PREFIX + lesson) !== null;
    } catch {
        return offered.has(lesson);
    }
};

const rememberOffer = (lesson) => {
    offered.add(lesson);

    try {
        window.localStorage.setItem(STORAGE_PREFIX + lesson, '1');
    } catch {
        return;
    }
};

const openWindow = (shell) => new Promise((resolve) => {
    const [form, comment, send, said, done] = ['form', 'comment', 'send', 'said', 'done']
        .map((name) => shell.querySelector(`[data-rating-${name}]`));
    const stars = [...shell.querySelectorAll('[data-star]')];
    const listening = new AbortController();
    let chosen = 0;
    let sending = false;
    let settledAt = performance.now();
    let release = () => {};

    const close = () => {
        listening.abort();
        shell.hidden = true;
        release();
        resolve(true);
    };

    const choose = (star) => {
        chosen = star;
        stars.forEach((button, index) => {
            button.classList.toggle('is-on', index < chosen);
            button.setAttribute('aria-pressed', String(index + 1 === chosen));
        });
        send.disabled = false;
    };

    const submit = async () => {
        if (sending) {
            return;
        }

        sending = true;
        said.textContent = shell.dataset.sending;

        const answer = await sendInSession(shell.dataset.url, { stars: chosen, comment: comment.value }).catch(() => null);

        sending = false;

        if (!answer?.ok) {
            said.textContent = (EXPLAINED.includes(answer?.status) && answer.payload?.code && answer.payload.message) || shell.dataset.failed;

            return;
        }

        said.textContent = shell.dataset.thanks;
        form.hidden = true;
        done.hidden = false;
        settledAt = performance.now();
        done.focus({ preventScroll: true });
    };

    shell.addEventListener('keydown', (event) => {
        event.stopPropagation();

        if (event.repeat && [' ', 'Enter'].includes(event.key) && event.target.closest('button')) {
            event.preventDefault();
        }
    }, { signal: listening.signal });

    shell.addEventListener('click', (event) => {
        event.stopPropagation();

        const button = event.target.closest('button');

        if (!button || performance.now() - settledAt < SETTLE_MS) {
            return;
        }

        if (button.dataset.star) {
            choose(Number(button.dataset.star));
        } else if (button === send) {
            void submit();
        } else {
            close();
        }
    }, { signal: listening.signal });

    if (document.fullscreenElement && !document.fullscreenElement.contains(shell)) {
        document.fullscreenElement.append(shell);
    }

    shell.hidden = false;
    release = trapDialogFocus(shell, { onEscape: close, initialFocus: '[data-star="1"]' });
});

export function offerRating(root) {
    if (current) {
        return current;
    }

    const shell = root?.matches?.('[data-lesson-rating]') ? root : root?.querySelector?.('[data-lesson-rating]');

    if (!shell || wasOffered(shell.dataset.lessonRating)) {
        return Promise.resolve(false);
    }

    rememberOffer(shell.dataset.lessonRating);
    current = openWindow(shell).finally(() => {
        current = null;
    });

    return current;
}
