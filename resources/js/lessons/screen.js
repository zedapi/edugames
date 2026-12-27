const IDLE_MS = 3000;

export function keepAwake() {
    const ask = () => {
        if (document.visibilityState === 'visible') {
            navigator.wakeLock?.request('screen').catch(() => {});
        }
    };

    document.addEventListener('visibilitychange', ask);
    ask();
}

export function fullScreen(deck, button) {
    if (!document.fullscreenEnabled) {
        button.hidden = true;

        return () => {};
    }

    document.addEventListener('fullscreenchange', () => button.setAttribute('aria-pressed', String(document.fullscreenElement !== null)));

    return () => {
        if (document.fullscreenElement) {
            document.exitFullscreen();
        } else {
            deck.requestFullscreen().catch(() => {});
        }
    };
}

export function hideWhenIdle(deck, controls, mustStay) {
    let timer = 0;

    const wake = () => {
        window.clearTimeout(timer);
        deck.classList.remove('is-idle');
        timer = window.setTimeout(() => {
            if (!mustStay() && !controls.some((part) => part.querySelector(':focus-visible'))) {
                deck.classList.add('is-idle');
            }
        }, IDLE_MS);
    };

    const hidden = (part) => deck.classList.contains('is-idle') && getComputedStyle(part).opacity !== '1';
    let asleep = false;

    document.addEventListener('pointerdown', (event) => {
        asleep = controls.some((part) => part.contains(event.target) && hidden(part));
    }, { capture: true, passive: true });
    document.addEventListener('click', (event) => {
        if (asleep && event.detail > 0 && controls.some((part) => part.contains(event.target))) {
            event.preventDefault();
            event.stopPropagation();
            deck.focus({ preventScroll: true });
        }

        asleep = false;
    }, { capture: true });
    ['pointermove', 'pointerdown', 'keydown', 'focusin', 'focusout'].forEach((name) => document.addEventListener(name, wake, { passive: true }));
    wake();

    return wake;
}
