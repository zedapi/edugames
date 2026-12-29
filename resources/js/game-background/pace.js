const WARM_UP_MS = 1500;
const WINDOW_MS = 2000;
const SLEEP_GAP_MS = 1000;
const MAX_MEAN_DRAW_MS = 12;
const MIN_FRAME_RATE = 22;
const BAD_WINDOWS_TO_STOP = 2;
const LONG_GAPS_TO_STOP = 3;

export function createPace() {
    let warmUntil = 0;
    let elapsed = 0;
    let frames = 0;
    let drawSum = 0;
    let draws = 0;
    let bad = 0;
    let longGaps = 0;

    const openWindow = () => {
        elapsed = 0;
        frames = 0;
        drawSum = 0;
        draws = 0;
    };

    const restart = (now) => {
        warmUntil = now + WARM_UP_MS;
        bad = 0;
        openWindow();
    };

    const reset = (now) => {
        longGaps = 0;
        restart(now);
    };

    const frame = (now, gapMs, drawMs) => {
        if (gapMs > SLEEP_GAP_MS) {
            restart(now);
            longGaps += 1;
            return longGaps >= LONG_GAPS_TO_STOP;
        }
        longGaps = 0;
        if (now < warmUntil) return false;
        elapsed += gapMs;
        frames += 1;
        if (drawMs !== null) {
            drawSum += drawMs;
            draws += 1;
        }
        if (elapsed < WINDOW_MS) return false;
        const slowDraw = draws > 0 && drawSum / draws > MAX_MEAN_DRAW_MS;
        const fewFrames = (frames * 1000) / elapsed < MIN_FRAME_RATE;
        bad = slowDraw || fewFrames ? bad + 1 : 0;
        openWindow();
        return bad >= BAD_WINDOWS_TO_STOP;
    };

    return { reset, frame };
}
