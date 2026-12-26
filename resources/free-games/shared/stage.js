export const DANGER_SECONDS = 3;
export const LOW_STAGE = '(min-aspect-ratio: 3/2) and (max-height: 480px)';

export function noticeAside(aside) {
    window.edugamesCookieConsent?.place(aside ? 'away' : null);
}

export function createStageLine(line, { fill, time, danger = DANGER_SECONDS } = {}) {
    let shown = null;

    return {
        show(leftSeconds, totalSeconds) {
            const left = Math.max(0, leftSeconds);
            const whole = Math.ceil(left);

            if (fill) {
                fill.style.width = `${totalSeconds > 0 ? Math.min(100, (left / totalSeconds) * 100) : 0}%`;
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
