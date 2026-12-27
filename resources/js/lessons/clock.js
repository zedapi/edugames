const TICK_MS = 250;

export const clockText = (seconds) => `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;

export function lessonClock(face) {
    let startedAt = null;

    const draw = () => {
        face.textContent = clockText(Math.floor((performance.now() - startedAt) / 1000));
    };

    return {
        start: () => {
            if (startedAt === null) {
                startedAt = performance.now();
                window.setInterval(draw, 1000);
            }
        },
    };
}

export function taskClock(root, { words, ring, say }) {
    const face = root.querySelector('[data-clock-face]');
    const left = root.querySelector('[data-clock-left]');
    const run = root.querySelector('[data-clock="run"]');
    const more = root.querySelector('[data-clock="more"]');
    const whole = Number(root.dataset.minutes) * 60000;
    let remaining = whole;
    let endsAt = 0;
    let timer = null;
    let begun = false;

    const draw = () => {
        const ended = remaining <= 0;
        face.classList.toggle('ls-end', ended);
        left.textContent = ended ? words.time_up : clockText(Math.ceil(remaining / 1000));
        run.textContent = timer !== null ? words.clock_pause : begun ? words.clock_go : words.clock_start;
    };

    const pause = () => {
        if (timer !== null) {
            window.clearInterval(timer);
            timer = null;
            remaining = Math.max(0, endsAt - performance.now());
            draw();
        }
    };

    const tick = () => {
        remaining = endsAt - performance.now();

        if (remaining > 0) {
            draw();

            return;
        }

        window.clearInterval(timer);
        timer = null;
        begun = false;
        remaining = 0;
        draw();
        ring();
        say(words.time_up);
    };

    run.addEventListener('click', () => {
        if (timer !== null) {
            pause();

            return;
        }

        remaining = remaining > 0 ? remaining : whole;
        endsAt = performance.now() + remaining;
        begun = true;
        timer = window.setInterval(tick, TICK_MS);
        draw();
    });

    more.addEventListener('click', () => {
        endsAt += 60000;
        remaining += 60000;
        draw();
    });

    root.querySelectorAll('[data-clock]').forEach((button) => {
        button.parentElement.hidden = false;
    });
    draw();

    return { pause };
}
