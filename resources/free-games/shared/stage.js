export const DANGER_SECONDS = 3;
export const LOW_STAGE = '(min-aspect-ratio: 3/2) and (max-height: 480px)';

export function noticeAside(aside) {
    window.edugamesCookieConsent?.place(aside ? 'away' : null);
}

export function focusIfFree(button, shell) {
    const held = document.activeElement;

    if (!held || held === document.body || held === shell || held.getClientRects().length === 0) {
        button?.focus({ preventScroll: true });
    }
}

export function createStageLine(line, { fill, time, danger = DANGER_SECONDS } = {}) {
    let shown = null;
    let part = 0;

    return {
        show(leftSeconds, totalSeconds) {
            const left = Math.max(0, leftSeconds);
            const whole = Math.ceil(left);

            if (fill) {
                const next = totalSeconds > 0 ? Math.min(1, left / totalSeconds) : 0;

                fill.dataset.flow = next > part ? 'up' : 'down';
                fill.style.width = `${next * 100}%`;
                part = next;
            }

            if (whole !== shown) {
                shown = whole;

                if (time) {
                    time.textContent = String(whole);
                }

                line?.setAttribute('data-tone', whole <= danger ? 'danger' : 'calm');
            }
        },
    };
}
