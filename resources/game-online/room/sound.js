export const SETTINGS_KEY = "edugames:game-online:view-settings";

const EFFECTS = {
    join: ["join.mp3", 0.7],
    right: ["puntos.mp3", 0.65],
    wrong: ["fallo.mp3", 0.65],
    win: ["winner.mp3", 0.72],
    lose: ["game_over.mp3", 0.72],
    start: ["intro.mp3", 0.6],
};
const SILENT_SCREENS = ["closed", "replaced", "session_ended", "updating"];
const DEFAULT_MUSIC = 50;
const DEFAULT_EFFECTS = 100;

function percent(value, fallback) {
    const number = Number(value);
    return Number.isFinite(number) ? Math.min(100, Math.max(0, number)) : fallback;
}

function defaultStorage() {
    try {
        return globalThis.localStorage;
    } catch (_) {
        return null;
    }
}

export function musicPlays({ status, screen }, onAir = false) {
    return !SILENT_SCREENS.includes(screen) && (status === "active" || (onAir && status === "paused"));
}

export function createSound({
    baseUrl,
    tracks = [],
    storage = defaultStorage(),
    createAudio = (src) => new Audio(src),
    page = globalThis.document,
}) {
    const base = String(baseUrl || "").replace(/\/+$/, "");
    const clips = new Map();
    const listeners = new Set();
    const settings = load();
    let music = null;
    let playing = false;
    let unlocked = false;
    let blocked = false;
    let told = false;

    function stored() {
        try {
            const value = JSON.parse(storage.getItem(SETTINGS_KEY) || "{}");
            return value && typeof value === "object" ? value : {};
        } catch (_) {
            return {};
        }
    }

    function trackId(wanted) {
        return tracks.some((track) => track.id === wanted) ? wanted : tracks[0]?.id || "";
    }

    function load() {
        const value = stored();
        const music = percent(value.volumePercent ?? DEFAULT_MUSIC, DEFAULT_MUSIC);
        const silencedByMusic = value.effectsPercent === undefined && music <= 0;
        return {
            music,
            effects: percent(value.effectsPercent ?? DEFAULT_EFFECTS, DEFAULT_EFFECTS),
            muted: !!value.isMuted && !silencedByMusic,
            track: trackId(String(value.selectedMusicTrackId || "")),
        };
    }

    function save(patch) {
        try {
            storage.setItem(SETTINGS_KEY, JSON.stringify({ ...stored(), ...patch }));
        } catch (_) {
            return false;
        }
        return true;
    }

    const state = () => ({
        ...settings,
        level: settings.muted ? 0 : settings.music,
        tracks,
        blocked,
    });

    function tell() {
        listeners.forEach((listener) => listener(state()));
    }

    function start(clip) {
        const refused = (error) => {
            if (!unlocked || told || error?.name === "AbortError") {
                return;
            }
            told = true;
            blocked = true;
            tell();
        };
        try {
            clip.play()?.then(() => {
                if (blocked) {
                    blocked = false;
                    tell();
                }
            }, refused);
        } catch (error) {
            refused(error);
        }
    }

    function applyMusic() {
        const source = tracks.find((track) => track.id === settings.track)?.src;
        const audible =
            unlocked && playing && !page?.hidden && !settings.muted && settings.music > 0 && !!source;
        if (!audible) {
            music?.pause();
            return;
        }
        if (!music) {
            music = createAudio(source);
            music.preload = "none";
            music.loop = true;
        } else if (music.src !== source && !music.src?.endsWith(source)) {
            music.src = source;
        }
        music.volume = settings.music / 100;
        start(music);
    }

    function play(kind) {
        const effect = EFFECTS[kind];
        if (!effect || settings.muted || settings.effects <= 0 || (kind === "start" && !unlocked)) {
            return;
        }
        const [file, level] = effect;
        let clip = clips.get(kind);
        if (!clip) {
            clip = createAudio(`${base}/${file}`);
            clip.preload = "none";
            clips.set(kind, clip);
        }
        clip.volume = (level * settings.effects) / 100;
        clip.pause();
        clip.currentTime = 0;
        start(clip);
    }

    function set({ effects, music: volume, muted, track } = {}) {
        if (effects !== undefined) {
            settings.effects = percent(effects, settings.effects);
        }
        if (volume !== undefined) {
            settings.music = percent(volume, settings.music);
            if (settings.music > 0) {
                settings.muted = false;
            }
        }
        if (muted !== undefined) {
            settings.muted = !!muted;
        }
        if (track !== undefined) {
            settings.track = trackId(String(track));
        }
        save({
            volumePercent: settings.music,
            isMuted: settings.muted,
            selectedMusicTrackId: settings.track,
            effectsPercent: settings.effects,
        });
        if (settings.muted || settings.effects <= 0) {
            clips.forEach((clip) => clip.pause());
        }
        applyMusic();
        tell();
    }

    const visibility = () => applyMusic();
    page?.addEventListener("visibilitychange", visibility);

    return {
        play,
        set,
        state,
        unlock() {
            if (!unlocked) {
                unlocked = true;
                applyMusic();
            }
        },
        match(active) {
            if (playing !== !!active) {
                playing = !!active;
                applyMusic();
            }
        },
        onChange(listener) {
            listeners.add(listener);
            return () => listeners.delete(listener);
        },
        destroy() {
            page?.removeEventListener("visibilitychange", visibility);
            playing = false;
            music?.pause();
            clips.forEach((clip) => clip.pause());
            listeners.clear();
        },
    };
}
