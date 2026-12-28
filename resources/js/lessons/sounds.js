const STORAGE_KEY = 'edugames:lesson-sound';

const stored = () => {
    try {
        return localStorage.getItem(STORAGE_KEY);
    } catch {
        return null;
    }
};

const store = (value) => {
    try {
        localStorage.setItem(STORAGE_KEY, value);
    } catch {
        return;
    }
};

export function lessonSounds(sources, button, words) {
    let muted = stored() === 'off';
    let players = null;
    let context = null;

    const draw = () => {
        button.setAttribute('aria-pressed', String(!muted));
        button.title = muted ? words.sound_off : words.sound_on;
        button.classList.toggle('is-muted', muted);
    };

    const prepare = () => {
        players ??= Object.fromEntries(Object.entries(sources).map(([name, source]) => {
            const player = new Audio(source);
            player.preload = 'auto';

            return [name, player];
        }));
    };

    draw();

    return {
        prepare,
        play: (name) => {
            if (muted) {
                return;
            }

            prepare();
            players[name].currentTime = 0;
            players[name].play().catch(() => {});
        },
        ring: () => {
            const Context = window.AudioContext;

            if (muted || !Context) {
                return;
            }

            context ??= new Context();
            const tone = context.createOscillator();
            const volume = context.createGain();
            tone.frequency.value = 880;
            volume.gain.setValueAtTime(0.25, context.currentTime);
            volume.gain.exponentialRampToValueAtTime(0.001, context.currentTime + 0.7);
            tone.connect(volume).connect(context.destination);
            tone.start();
            tone.stop(context.currentTime + 0.7);
        },
        toggle: () => {
            muted = !muted;

            if (muted && players) {
                Object.values(players).forEach((player) => player.pause());
            }

            draw();
            store(muted ? 'off' : 'on');
        },
    };
}
