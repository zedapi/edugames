const NAMES = ['intro', 'mover', 'puntos', 'fallo'];
const APART_MS = 90;

export function createSounds(base) {
    const played = new Map();
    let tracks = null;
    let on = true;

    return {
        get on() {
            return on;
        },

        set(next) {
            on = next;
            if (! on) tracks?.forEach((track) => track.pause());
        },

        load() {
            tracks ??= new Map(NAMES.map((name) => {
                const track = new Audio(`${base}/${name}.mp3`);

                track.preload = 'auto';
                track.volume = 0.5;

                return [name, track];
            }));
        },

        play(name) {
            const track = tracks?.get(name);
            const now = performance.now();

            if (! on || ! track || now - (played.get(name) ?? -APART_MS) < APART_MS) return;

            played.set(name, now);
            track.currentTime = 0;
            void track.play()?.catch(() => {});
        },
    };
}
