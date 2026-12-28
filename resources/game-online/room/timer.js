const DANGER_SECONDS = 10;

export function secondsLeft(at, now) {
    return at ? Math.max(0, Math.ceil((at - now) / 1000)) : 0;
}

export function clockText(seconds) {
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, "0")}`;
}

export function matchSeconds(state, now) {
    if (state.endsAt) {
        return secondsLeft(state.endsAt, Math.max(now, state.startsAt || 0));
    }
    return state.remainingSec || state.timeLimitSec;
}

export function createTicker({ clock, schedule = (callback, ms) => setTimeout(callback, ms), cancel = clearTimeout }) {
    let timer = null;

    function stop() {
        cancel(timer);
        timer = null;
    }

    return {
        stop,
        run(at, draw) {
            stop();
            const step = () => {
                draw(secondsLeft(at, clock.now()));
                const left = at - clock.now();
                timer = left > 0 ? schedule(step, left % 1000 || 1000) : null;
            };
            step();
        },
    };
}

export function createTimer({ root, clock }) {
    const box = root.querySelector("[data-clock]");
    const value = root.querySelector("[data-clock-value]");
    const endless = root.querySelector("[data-clock-endless]");
    const ticker = createTicker({ clock });

    return {
        render(state) {
            const unlimited = !state.timeLimitSec && !state.endsAt;
            const runs = !!state.endsAt && ["active"].includes(state.status) && state.connection === "online";
            const draw = () => {
                const seconds = matchSeconds(state, clock.now());
                value.textContent = clockText(seconds);
                box.dataset.tone = runs && seconds <= DANGER_SECONDS ? "danger" : "calm";
            };
            value.hidden = unlimited;
            endless.hidden = !unlimited;
            ticker.stop();
            if (unlimited) {
                box.dataset.tone = "calm";
            } else if (runs) {
                ticker.run(state.endsAt, draw);
            } else {
                draw();
            }
        },
        destroy: ticker.stop,
    };
}
