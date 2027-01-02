import { trapDialogFocus } from '../lib/modal-focus.js';
import { burst } from './burst.js';
import { calm } from './scenes/stage.js';
import { sendInSession } from './send.js';

const STORAGE_PREFIX = 'edugames:lesson-rating:';
const SETTLE_MS = 250;
const LEAVE_MS = 200;
const GLAD_FROM = 4;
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

const standOverKeyboard = (shell, send, signal) => {
    const seen = window.visualViewport;

    if (!seen) {
        return;
    }

    const fit = () => {
        const covered = seen.scale > 1 ? 0 : document.documentElement.clientHeight - seen.offsetTop - seen.height;
        shell.style.bottom = `${Math.max(0, Math.round(covered))}px`;

        if (covered > 0 && document.activeElement?.matches('textarea')) {
            send.scrollIntoView({ block: 'nearest' });
        }
    };

    seen.addEventListener('resize', fit, { signal });
    seen.addEventListener('scroll', fit, { signal });
    fit();
};

const openWindow = (shell) => new Promise((resolve) => {
    const [form, word, more, comment, send, said, done, cross] = ['form', 'word', 'more', 'comment', 'send', 'said', 'done', 'cross']
        .map((name) => shell.querySelector(`[data-rating-${name}]`));
    const stars = [...shell.querySelectorAll('[data-star]')];
    const listening = new AbortController();
    let chosen = 0;
    let sending = false;
    let settledAt = performance.now();
    let release = () => {};

    const close = () => {
        listening.abort();
        shell.classList.add('is-leaving');
        release();
        window.setTimeout(() => {
            shell.hidden = true;
            shell.classList.remove('is-leaving');
            resolve(true);
        }, calm() ? 0 : LEAVE_MS);
    };

    const say = (text) => {
        said.textContent = text;
        said.scrollIntoView({ block: 'nearest' });
    };

    const choose = (star) => {
        if (sending) {
            return;
        }

        chosen = star;
        stars.forEach((button, index) => {
            button.classList.toggle('is-on', index < chosen);
            button.setAttribute('aria-pressed', String(index + 1 === chosen));
        });
        word.textContent = stars[star - 1].dataset.word;
        more.hidden = false;
    };

    const submit = async () => {
        if (sending) {
            return;
        }

        sending = true;
        comment.readOnly = true;
        say(shell.dataset.sending);

        const answer = await sendInSession(shell.dataset.url, { stars: chosen, comment: comment.value }, { keepalive: true }).catch(() => null);

        sending = false;
        comment.readOnly = false;

        if (listening.signal.aborted) {
            return;
        }

        if (!answer?.ok) {
            say((EXPLAINED.includes(answer?.status) && answer.payload?.code && answer.payload.message) || shell.dataset.failed);

            return;
        }

        if (chosen >= GLAD_FROM) {
            burst(shell, stars[chosen - 1].getBoundingClientRect());
        }

        said.textContent = shell.dataset.thanks;
        shell.classList.add('is-thanked');
        form.inert = true;
        cross.hidden = true;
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

    standOverKeyboard(shell, send, listening.signal);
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
